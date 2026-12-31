<?php
declare(strict_types=1);
namespace Omnigo;

/** Database-only outbox. The existing inventory/push workers deliver after commit. */
final class InventoryChangeEvents
{
    public function __construct(private Database $db){}
    private const WARNING_AFTER_SECONDS=1800;
    private const RESTOCK_KINDS=['online_cancel','online_return','online_cancel_return'];

    private static function needsProof(array $detail):bool
    {
        return in_array($detail['movementKind']??null,self::RESTOCK_KINDS,true);
    }

    public function record(int $company,string $key,string $product,int $actor,array $detail):void
    {
        if(!$this->db->pdo->inTransaction())throw new \LogicException('Stok bildirimi işlemle birlikte kaydedilmeli.');
        if($actor>0&&($detail['events'][0]??null)==='inventory_adjusted'){
            $user=$this->db->one('SELECT name,role FROM users WHERE id=?',[$actor]);
            if($user)$detail+=['actorName'=>$user['name'],'actorRole'=>$user['role'],'actorId'=>$actor];
        }
        $wait=self::needsProof($detail);
        $this->db->run('INSERT INTO inventory_change_events(company_id,event_key,product_key,actor_id,payload,state,created) VALUES(?,?,?,?,?,?,?)',
            [$company,$key,$product,$actor,json_encode($detail,JSON_THROW_ON_ERROR),$wait?(!empty($detail['restockExpected'])?'restock_due':'awaiting_stock'):'pending',gmdate('c')]);
        if($wait)return;
        $this->db->run('UPDATE inventory_jobs SET next_run=0 WHERE company_id=?',[$company]);
    }
    /** Emit only accepted stock movements. The caller owns deduplication and the stock transaction. */
    public function movement(int $company,string $event,string $product,int $actor,array $detail):void
    {
        if(!IntegrationImportSchema::tableAvailable($this->db,'inventory_change_events','event_key'))return;
        $save=function()use($company,$event,$product,$actor,$detail){
            $card=$this->db->one('SELECT title,sku FROM inventory_products WHERE company_id=? AND product_key=?',[$company,$product]);
            if(!$card)return;
            $this->record($company,$event,$product,$actor,['events'=>['inventory_adjusted'],'productTitle'=>$card['title'],'sku'=>$card['sku'],...$detail]);
        };
        if($this->db->pdo->inTransaction())$save();
        else $this->db->transaction($save);
    }

    /** A catalogue reading may cover multiple orders. Never assign a partial increase by guessing. */
    public function confirmRestock(array $change,string $kind,int $since,?string $delayedRevision=null):void
    {
        $company=$change['companyId'];
        $product=$change['productKey'];
        $increase=$change['afterQuantity']-$change['beforeQuantity'];
        if($increase<=0||!in_array($kind,self::RESTOCK_KINDS,true))return;
        $filter=$delayedRevision===null?'created>=?':'event_key=?';
        $value=$delayedRevision===null?gmdate('c',$since):hash('sha256','common-order:'.$delayedRevision);
        $current=StockNotificationScope::currentOutbox(FiestaParasutCards::migrationCutoff($this->db,$company));
        $rows=$this->db->all("SELECT event_key,payload FROM inventory_change_events e
            WHERE company_id=? AND product_key=? AND state IN ('awaiting_stock','restock_due','restock_warned') AND $filter AND $current".$this->db->lock(),
            [$company,$product,$value]);
        $keys=[];
        $total=0;
        foreach($rows as $row){
            $detail=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
            if(($detail['stockProvider']??null)!==$change['provider'])continue;
            if(($detail['delta']??0)<=0||($kind!=='online_cancel_return'&&($detail['movementKind']??null)!==$kind))return;
            $total+=$detail['delta'];
            $keys[]=$row['event_key'];
        }
        if($total!==$increase)return;
        $marks=implode(',',array_fill(0,count($keys),'?'));
        $this->db->run("UPDATE inventory_change_events SET state='stock_confirmed',created=?
            WHERE company_id=? AND product_key=? AND state IN ('awaiting_stock','restock_due','restock_warned') AND event_key IN ($marks)",
            [gmdate('c'),$company,$product,...$keys]);
        $this->db->run('UPDATE inventory_jobs SET next_run=0 WHERE company_id=?',[$company]);
    }

    /** A successful source readback may precede the next catalogue scan. Never use a peer or a manual request. */
    private function confirmedTransfers(int $company,string $current):void
    {
        if(!IntegrationImportSchema::tableAvailable($this->db,'marketplace_stock_requests','request_id'))return;
        $rows=$this->db->all("SELECT e.event_key,e.payload,r.request_id,r.quantity,r.source_quantity
            FROM inventory_change_events e JOIN marketplace_stock_requests r
              ON r.company_id=e.company_id AND r.product_key=e.product_key AND r.created>=e.created
            WHERE e.company_id=? AND e.state IN ('awaiting_stock','restock_due','restock_warned') AND r.state='succeeded'
              AND r.quantity>r.source_quantity AND r.request_id LIKE 'pilot:%:sync-%' AND r.updated>=? AND $current",
            [$company,gmdate('c',time()-86400)]);
        foreach($rows as $row){
            if(!preg_match('/^pilot:([a-z0-9]+):sync-([a-f0-9]{24})-[a-f0-9]{16}$/D',$row['request_id'],$match)
                ||$row['event_key']!==hash('sha256','common-order:'.$match[2]))continue;
            $detail=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
            if(!isset(MarketplaceStockJob::CHANNELS[$match[1]])||MarketplaceStockJob::CHANNELS[$match[1]]!==($detail['stockProvider']??null)
                ||(int)$row['quantity']-(int)$row['source_quantity']!==($detail['delta']??null))continue;
            $this->db->run("UPDATE inventory_change_events SET state='stock_confirmed',created=?
                WHERE company_id=? AND event_key=? AND state IN ('awaiting_stock','restock_due','restock_warned')",[gmdate('c'),$company,$row['event_key']]);
        }
    }

    public function publish(int $company,DeliveryCipher $cipher):int
    {
        return TransactionRetry::run($this->db,function()use($company,$cipher){
            $current=StockNotificationScope::currentOutbox(FiestaParasutCards::migrationCutoff($this->db,$company));
            $this->confirmedTransfers($company,$current);
            $count=0;
            $cutoff=gmdate('c',time()-self::WARNING_AFTER_SECONDS);
            $events=$this->db->all("SELECT * FROM inventory_change_events e WHERE company_id=? AND $current
                AND (state IN ('pending','stock_confirmed') OR (state='restock_due' AND created<=?))
                ORDER BY created,event_key LIMIT 30".$this->db->lock(),[$company,$cutoff]);
            foreach($events as $event){
                $actorId=(int)$event['actor_id'];
                $actor=$actorId>0?$this->db->one('SELECT name FROM users WHERE id=?',[$actorId]):null;
                $payload=json_decode($event['payload'],true,32,JSON_THROW_ON_ERROR);
                // Earlier releases may already have queued an unverified order adjustment.
                if($event['state']==='pending'&&self::needsProof($payload)){
                    $this->db->run("UPDATE inventory_change_events SET state='awaiting_stock' WHERE company_id=? AND event_key=?",[$company,$event['event_key']]);
                    continue;
                }
                // The warning is a separate notice. Leave the original movement eligible for a late confirmation.
                $delayed=$event['state']==='restock_due';
                if($delayed){
                    $payload['events']=['inventory_restock_delayed'];
                    $payload['expectedQuantity']=$payload['delta'];
                    unset($payload['delta']);
                }
                $detail=[...$payload,'section'=>'inventory','audience'=>'admin','actorName'=>$payload['actorName']??$actor['name']??($actorId?'Kullanıcı kaydı bulunamadı':'Sistem'),'movementAt'=>$event['created'],'productKey'=>$event['product_key']];
                $this->db->run('INSERT INTO audit(user_id,company_id,action,record_id,after_value,created) VALUES(?,?,?,?,?,?)',[$actor?$actorId:null,$company,'inventory.alert',0,'null',$delayed?gmdate('c'):$event['created']]);
                $audit=$this->db->insertId();
                $this->db->run('UPDATE audit SET after_value=? WHERE id=?',[$cipher->seal($company,'operation-mail:'.$audit,$detail),$audit]);
                if(StockNotificationScope::movement($payload)&&StockNotificationScope::muted($this->db,$company)){
                    // Keep late catalogue confirmation possible without re-queuing the warning.
                    $this->db->run("UPDATE inventory_change_events SET state=? WHERE company_id=? AND event_key=?",
                        [$delayed?'awaiting_stock':'cancelled',$company,$event['event_key']]);
                    continue;
                }
                unset($detail['stockOrderNumber'],$detail['actorId'],$detail['actorRole']);
                (new OperationalNotifications($this->db,$cipher))->publish($company,'operation',$audit,'portal',$detail);
                $this->db->run("UPDATE inventory_change_events SET state=? WHERE company_id=? AND event_key=?",[$delayed?'restock_warned':'sent',$company,$event['event_key']]);$count++;
            }
            return $count;
        });
    }
}

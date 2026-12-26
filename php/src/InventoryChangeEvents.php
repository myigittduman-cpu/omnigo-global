<?php
declare(strict_types=1);
namespace Omnigo;

/** Database-only outbox. The existing inventory/push workers deliver after commit. */
final class InventoryChangeEvents
{
    public function __construct(private Database $db){}
    public function record(int $company,string $key,string $product,int $actor,array $detail):void
    {
        if(!$this->db->pdo->inTransaction())throw new \LogicException('Stok bildirimi işlemle birlikte kaydedilmeli.');
        if($actor>0&&($detail['events'][0]??null)==='inventory_adjusted'){
            $user=$this->db->one('SELECT name,role FROM users WHERE id=?',[$actor]);
            if($user)$detail+=['actorName'=>$user['name'],'actorRole'=>$user['role'],'actorId'=>$actor];
        }
        $this->db->run('INSERT INTO inventory_change_events(company_id,event_key,product_key,actor_id,payload,created) VALUES(?,?,?,?,?,?)',[$company,$key,$product,$actor,json_encode($detail,JSON_THROW_ON_ERROR),gmdate('c')]);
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

    public function publish(int $company,DeliveryCipher $cipher):int
    {
        return TransactionRetry::run($this->db,function()use($company,$cipher){
            $count=0;
            foreach($this->db->all("SELECT * FROM inventory_change_events WHERE company_id=? AND state='pending' ORDER BY created,event_key LIMIT 30".$this->db->lock(),[$company]) as $event){
                $actorId=(int)$event['actor_id'];
                $actor=$actorId>0?$this->db->one('SELECT name FROM users WHERE id=?',[$actorId]):null;
                $payload=json_decode($event['payload'],true,32,JSON_THROW_ON_ERROR);
                $detail=[...$payload,'section'=>'inventory','audience'=>'admin','actorName'=>$payload['actorName']??$actor['name']??($actorId?'Kullanıcı kaydı bulunamadı':'Sistem'),'movementAt'=>$event['created'],'productKey'=>$event['product_key']];
                $this->db->run('INSERT INTO audit(user_id,company_id,action,record_id,after_value,created) VALUES(?,?,?,?,?,?)',[$actor?$actorId:null,$company,'inventory.alert',0,'null',$event['created']]);
                $audit=$this->db->insertId();
                $this->db->run('UPDATE audit SET after_value=? WHERE id=?',[$cipher->seal($company,'operation-mail:'.$audit,$detail),$audit]);
                unset($detail['stockOrderNumber'],$detail['actorId'],$detail['actorRole']);
                (new OperationalNotifications($this->db,$cipher))->publish($company,'operation',$audit,'portal',$detail);
                $this->db->run("UPDATE inventory_change_events SET state='sent' WHERE company_id=? AND event_key=?",[$company,$event['event_key']]);$count++;
            }
            return $count;
        });
    }
}

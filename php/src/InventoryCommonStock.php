<?php
declare(strict_types=1);
namespace Omnigo;

/** Reconcile marketplace movements against a verified common count, never a sum of listings. */
final class InventoryCommonStock
{
    public const TABLE = 'inventory_marketplace_stock_sync';
    public const COMMON_EDITOR = 'Stok adedini Fiyat / Stok ekranındaki Ortak stok alanından gönderin.';
    private const RECENT_ORDER_WINDOW = 7200;
    private const REVERIFY_AFTER = 86400;

    public function __construct(private Database $db) {}

    public static function install(Database $db): void
    {
        $suffix=$db->mysql()?', INDEX marketplace_sync_due(company_id,next_run)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':')';
        $db->run('CREATE TABLE IF NOT EXISTS '.self::TABLE.' (
            company_id INT NOT NULL, product_key VARCHAR(64) NOT NULL,
            revision VARCHAR(24) NOT NULL, provider VARCHAR(40) NOT NULL, movement INT NOT NULL,
            event_from BIGINT NOT NULL, observed_after BIGINT NOT NULL, next_run BIGINT NOT NULL, transfer_id VARCHAR(80) NULL,
            PRIMARY KEY (company_id,product_key)'.$suffix);
    }

    public function enabled(int $company): bool
    {
        if(FiestaParasutCards::protectedStock($this->db,$company))return false;
        if(!IntegrationImportSchema::tableAvailable($this->db,self::TABLE,'revision'))return false;
        $store=$this->db->one('SELECT name FROM companies WHERE id=?',[$company]);
        if(!$store||CustomerPermissions::usesEntegra($this->db,$company,$store['name']))return false;
        if(InventoryWorkflow::enabled($this->db,$company))return true;
        $profile=CustomerSetupSelection::profile($this->db,$company);
        return !empty($profile['workspacePolicy']['inventory']['marketplaceManagement'])
            &&MarketplaceStockJob::allowed($this->db,MarketplaceStockPilot::load(),$company);
    }

    public function oldestMovement(): int
    {
        return time()-self::REVERIFY_AFTER;
    }

    public function pending(int $company,string $key,bool $lock=false): ?array
    {
        $row=$this->db->one('SELECT * FROM '.self::TABLE.' WHERE company_id=? AND product_key=?'.($lock?$this->db->lock():''),[$company,$key]);
        return $row?$this->withDetails($company,[$row])[0]:null;
    }

    private function detailKey(int $company,string $key): string
    {
        return hash('sha256','inventory-common-stock:'.$company.':'.$key);
    }

    public function withDetails(int $company,array $rows): array
    {
        if(!$rows)return [];
        $keys=array_map(fn(array $row):string=>$this->detailKey($company,$row['product_key']),$rows);
        $in=implode(',',array_fill(0,count($keys),'?'));
        $details=array_column($this->db->all('SELECT preference_key,preference_value,version FROM application_preferences
            WHERE preference_key IN ('.$in.')',$keys),null,'preference_key');
        foreach($rows as $index=>&$row){
            $detail=$details[$keys[$index]]??null;
            if(!$detail)continue;
            $payload=json_decode($detail['preference_value'],true,16,JSON_THROW_ON_ERROR);
            if(($payload['revision']??null)===$row['revision']){
                $row['movements']=$payload['movements'];
                $row['verified_base']=$payload['base']??null;
                if(isset($payload['reference_at']))$row['reference_at']=$payload['reference_at'];
                $row['detail_version']=(int)$detail['version'];
            }
        }
        unset($row);
        return $rows;
    }

    /** A pending edit must not inherit the previous count while its readback is unresolved. */
    public function forgetReference(int $company,string $productKey): void
    {
        // Keep the version monotonic so an old read cannot overwrite a newer reference.
        $this->db->run('UPDATE application_preferences SET preference_value=?,version=version+1,updated=? WHERE preference_key=?',
            ['{}',time(),$this->detailKey($company,$productKey)]);
    }

    /** Only a fresh, unanimous catalogue read can close a revision and establish the next baseline. */
    public function confirmReference(int $company,string $productKey,int $quantity,string $revision): bool
    {
        if($quantity<0||$quantity>100000000||!$this->enabled($company))return false;
        if(!$this->db->pdo->inTransaction()){
            return $this->db->transaction(fn():bool=>$this->confirmReference($company,$productKey,$quantity,$revision));
        }
        $pending=$this->pending($company,$productKey,true);
        if($this->revision($pending)!==$revision)return false;
        $snapshots=(new InventorySourceStock($this->db))->forKeys($company,[$productKey],includeCataloguePresence:true);
        $eligible=false;
        foreach($snapshots[$productKey]??[] as $offer){
            if(!($offer['catalogPresent']??true)||($offer['saleActive']===false&&($offer['saleState']??null)!=='depleted'))continue;
            if($offer['health']!=='current'||$offer['quantity']!==$quantity)return false;
            $eligible=true;
        }
        if(!$eligible)return false;
        $now=time();
        // A delayed automatic acknowledgement confirms the count at the movement cutoff.
        // Orders placed while the transfer was in flight must still be reconciled on first sighting.
        $cutoff=$pending&&(int)$pending['next_run']!==PHP_INT_MAX&&$this->movements($pending)
            ?min($now,(int)$pending['observed_after']):$now;
        $token=bin2hex(random_bytes(12));
        if($pending){
            $this->db->run('UPDATE '.self::TABLE.' SET revision=?,provider=?,movement=0,event_from=?,observed_after=?,next_run=?
                WHERE company_id=? AND product_key=? AND revision=?',[$token,'',$now,$now,PHP_INT_MAX,$company,$productKey,$revision]);
        }else{
            $this->db->run('INSERT INTO '.self::TABLE.' (revision,provider,movement,event_from,observed_after,company_id,product_key,next_run)
                VALUES(?,?,0,?,?,?,?,?)',[$token,'',$now,$now,$company,$productKey,PHP_INT_MAX]);
        }
        $this->saveDetail($company,$productKey,$now,['revision'=>$token,'movements'=>[],'base'=>$quantity,'reference_at'=>$cutoff]);
        return true;
    }

    public function order(int $company,array $line,?array $previous,int $net): void
    {
        $delta=(int)($previous['consumed']??0)-$net;
        if($delta===0||!$this->enabled($company))return;
        $now=time();
        $placed=strtotime($line['placedAt']);
        if($placed===false)return;
        $product=$line['productKey'];
        $pending=$this->pending($company,$product,true);
        $provider=$line['provider'];
        // A seller timestamp ahead of the local clock must not hide subsequent catalogue evidence.
        $from=$previous?$now-600:min($placed,$now);
        $anchored=isset($pending['reference_at'],$pending['verified_base']);
        if($anchored&&!$previous&&$placed<$pending['reference_at'])return;
        $open=$pending&&(int)$pending['next_run']!==PHP_INT_MAX
            &&($anchored||(!$this->completed($company,$pending)&&!$this->superseded($company,$pending)));
        if(!$previous&&$placed<$now-self::RECENT_ORDER_WINDOW){
            // A delayed first sighting is eligible only inside the store's live tracking period.
            // Never turn an initial historical import or a superseded sale into a new stock edit.
            $tracking=$this->db->one('SELECT started_at FROM inventory_tracking WHERE company_id=?',[$company]);
            $started=strtotime($tracking['started_at']??'');
            if($started===false||$placed<$started||($pending&&!$open&&$placed<=(int)$pending['observed_after']))return;
            if(IntegrationImportSchema::tableAvailable($this->db,'marketplace_stock_requests','request_id')
                &&$this->db->one("SELECT 1 FROM marketplace_stock_requests WHERE company_id=? AND product_key=?
                    AND created>=? AND state<>'failed' AND request_id NOT LIKE 'pilot:%:sync-%' LIMIT 1",
                    [$company,$product,gmdate('c',$placed)]))return;
        }
        // Only a new release of previously reserved units can reuse a settled sale.
        // Do not infer a starting balance from a catalogue that may already include the refund.
        $restore=$delta>0&&$previous&&!empty($previous['consumed'])&&empty($line['undelivered'])
            &&$delta===(int)($line['cancelledDelta']??0)+(int)($line['confirmedReturnDelta']??0)
            &&(int)($line['restockRequired']??0)===(int)($line['confirmedReturnDelta']??0);
        if($restore&&!$anchored&&isset($pending['verified_base'])&&(int)$pending['movement']<0
            &&(int)$pending['next_run']!==PHP_INT_MAX&&$this->completed($company,$pending)
            &&!$this->superseded($company,$pending)){
            $settled=(int)$pending['verified_base']+(int)$pending['movement'];
            if($settled>=0){
                $pending['verified_base']=$settled;
                $pending['reference_at']=(int)$pending['observed_after'];
                $anchored=true;
                $open=false;
            }
        }
        $movements=[];
        if($open){
            $movements=$this->movements($pending);
            // Earlier releases did not identify the sources of combined movements.
            if(!$movements&&(int)$pending['movement']!==0)$movements['']=['delta'=>(int)$pending['movement'],'from'=>(int)$pending['event_from']];
        }
        $prior=$movements[$provider]??['delta'=>0,'from'=>$from];
        $movements[$provider]=['delta'=>$prior['delta']+$delta,'from'=>min($from,$prior['from'])];
        foreach(['restockRequired','cancelledDelta'] as $field){
            $count=($prior[$field]??0)+min(max(0,$delta),max(0,(int)($line[$field]??0)));
            if($count>0)$movements[$provider][$field]=$count;
        }
        // A sale and a received return may cancel out in the net balance. Keep both directions.
        $released=($prior['released']??0)+($restore?$delta:0);
        if($released>0)$movements[$provider]['released']=$released;
        $increases=($prior['increases']??max(0,$prior['delta']))+max(0,$delta);
        if($increases>0)$movements[$provider]['increases']=$increases;
        $data=[bin2hex(random_bytes(12)),count($movements)===1?$provider:'',array_sum(array_column($movements,'delta')),
            min(array_column($movements,'from')),$now];
        if($pending){
            $this->db->run('UPDATE '.self::TABLE.' SET revision=?,provider=?,movement=?,event_from=?,observed_after=?,
                next_run=0,transfer_id=NULL WHERE company_id=? AND product_key=?', [...$data,$company,$product]);
        }else{
            $this->db->run('INSERT INTO '.self::TABLE.' (revision,provider,movement,event_from,observed_after,company_id,product_key,next_run)
                VALUES(?,?,?,?,?,?,?,0)',[...$data,$company,$product]);
        }
        $detail=['revision'=>$data[0],'movements'=>$movements];
        if($anchored){
            $detail['base']=$pending['verified_base'];
            $detail['reference_at']=$pending['reference_at'];
        }
        $this->saveDetail($company,$product,$now,$detail);
        // Sales are grouped by MarketplaceChangeNotice after the listing confirms the change.
        if($delta<0)return;
        $cancel=(int)($line['cancelledDelta']??0);
        $returned=(int)($line['restockRequired']??0);
        $kind=match(true){
            $delta>0&&$cancel>0&&$returned>0=>'online_cancel_return',
            $delta>0&&$cancel>0=>'online_cancel',
            $delta>0&&$returned>0=>'online_return',
            default=>'online_correction',
        };
        (new InventoryChangeEvents($this->db))->movement($company,hash('sha256','common-order:'.$data[0]),$product,0,[
            'movementKind'=>$kind,'stockMode'=>'common','restockExpected'=>$restore,'stockProvider'=>$provider,
            'stockOrderNumber'=>(string)($line['orderNumber']??''),'delta'=>$delta,
        ]);
    }

    private function saveDetail(int $company,string $product,int $now,array $detail): void
    {
        $upsert=$this->db->mysql()?'ON DUPLICATE KEY UPDATE preference_value=VALUES(preference_value),version=version+1,updated=VALUES(updated)'
            :'ON CONFLICT(preference_key) DO UPDATE SET preference_value=excluded.preference_value,version=version+1,updated=excluded.updated';
        $value=json_encode($detail,JSON_THROW_ON_ERROR);
        $this->db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,?) '.$upsert,
            [$this->detailKey($company,$product),$value,$now]);
    }

    public function completed(int $company,array $pending): bool
    {
        if(!$pending['transfer_id'])return false;
        $row=$this->db->one('SELECT done,payload FROM '.MarketplaceListingTransfers::TABLE.' WHERE company_id=? AND request_id=?',
            [$company,$pending['transfer_id']]);
        if(!$row||!(int)$row['done'])return false;
        $states=array_column(json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR)['lines'],'state');
        return in_array('succeeded',$states,true)&&!array_diff($states,['succeeded','skipped']);
    }

    /** A later confirmed stock edit takes priority over an interrupted automatic transfer. */
    private function superseded(int $company,array $pending): bool
    {
        if((int)$pending['observed_after']>=$this->oldestMovement()
            ||!IntegrationImportSchema::tableAvailable($this->db,'marketplace_stock_requests','request_id'))return false;
        if(isset($pending['reference_at'])){
            return (bool)$this->db->one("SELECT 1 FROM marketplace_stock_requests WHERE company_id=? AND product_key=?
                AND state='succeeded' AND created>? AND request_id NOT LIKE 'pilot:%:sync-%' LIMIT 1",
                [$company,$pending['product_key'],gmdate('c',max((int)$pending['observed_after'],$pending['reference_at']))]);
        }
        return (bool)$this->db->one("SELECT 1 FROM marketplace_stock_requests WHERE company_id=? AND product_key=?
            AND state='succeeded' AND created>=? AND request_id NOT LIKE ? LIMIT 1",
            [$company,$pending['product_key'],gmdate('c',(int)$pending['observed_after']),'pilot:%:sync-'.$pending['revision'].'-%']);
    }

    /** @return array<string, array{delta:int,from:int,increases?:int,cancelledDelta?:int,restockRequired?:int}> */
    public function movements(array $pending): array
    {
        $moves=$pending['movements']??($pending['provider']===''?[]:[$pending['provider']=>['delta'=>(int)$pending['movement'],'from'=>(int)$pending['event_from']]]);
        // Repair the evidence window for existing revisions, including when a new order joins one.
        foreach($moves as $provider=>$move){
            $moves[$provider]['from']=min((int)$move['from'],(int)$pending['observed_after']);
        }
        return $moves;
    }

    /** Only newly confirmed units may be missing from the seller's current quantity. */
    private function restorable(array $move): int
    {
        $units=($move['cancelledDelta']??0)+($move['restockRequired']??0);
        if($units>0&&($move['released']??0)===$units&&($move['increases']??0)===$units)return $units;
        // Preserve the original cancellation policy for existing revisions.
        return empty($move['restockRequired'])?($move['cancelledDelta']??0):0;
    }

    public function matchesSource(array $pending,string $provider,?int $quantity,int $base): bool
    {
        $move=$this->movements($pending)[$provider]??['delta'=>0];
        $expected=$base+$move['delta'];
        if($quantity===$expected)return true;
        return isset($pending['reference_at'],$pending['verified_base'])&&$pending['verified_base']===$base
            &&($units=$this->restorable($move))>0
            &&$quantity===$expected-$units;
    }

    public function sourceQuantity(int $company,array $pending): ?int
    {
        $movements=$this->movements($pending);
        if(!$movements||isset($movements[''])||(int)$pending['next_run']===PHP_INT_MAX)return null;
        // A long outage invalidates cached movement evidence, not the pending order itself.
        $recheck=(int)$pending['observed_after']<$this->oldestMovement();
        $key=$pending['product_key'];
        if($recheck&&$this->superseded($company,$pending)){
            $this->db->run('UPDATE '.self::TABLE.' SET next_run=? WHERE company_id=? AND product_key=? AND revision=?',
                [PHP_INT_MAX,$company,$key,$pending['revision']]);
            if(isset($pending['reference_at'],$pending['detail_version']))$this->db->run(
                'UPDATE application_preferences SET preference_value=?,version=version+1,updated=? WHERE preference_key=? AND version=?',
                ['{}',time(),$this->detailKey($company,$key),$pending['detail_version']]);
            return null;
        }
        $snapshots=(new InventorySourceStock($this->db))->forKeys($company,[$key],includeCataloguePresence:true,preserveListingKeys:true);
        $sources=[];
        foreach($snapshots[$key]??[] as $id=>$offer){
            // Match the exact current listing again when reading its movement evidence.
            $offer['listingKey']=substr($id,strlen($offer['provider'])+1);
            if(isset($movements[$offer['provider']])&&($offer['catalogPresent']??true))$sources[$offer['provider']][]=$offer;
        }
        $base=isset($pending['verified_base'])?(int)$pending['verified_base']:null;
        $verified=$base!==null;
        foreach($movements as $provider=>$move){
            $offers=$sources[$provider]??[];
            if(count($offers)!==1||$offers[0]['health']!=='current'
                ||strtotime($offers[0]['observedAt'])<=(int)$pending['observed_after'])return null;
            $source=$offers[0];
            $quantity=$source['quantity'];
            if(!is_int($quantity)||$quantity<0)return null;
            $return=(int)($move['restockRequired']??0);
            $candidate=$quantity-$move['delta'];
            if($verified&&$candidate!==$base){
                if($this->matchesSource($pending,$provider,$quantity,$base)){
                    // A previously deducted sale can be restored only with a matching source trace.
                    $difference=$quantity-$base;
                    if($return>0&&$source['saleActive']!==true)return null;
                    if($difference!==0&&!$this->confirmedChange($company,$key,$source,
                        [...$move,'delta'=>$difference,'restockRequired'=>0,'increases'=>0]))return null;
                    continue;
                }
                if($quantity!==$base+(int)$pending['movement']||!$this->hasVerifiedSend($company,$pending,$provider,$quantity))return null;
                continue;
            }
            if($candidate<0||($base!==null&&$candidate!==$base))return null;
            $alreadyRestored=$return>0&&isset($pending['reference_at'])&&$source['saleActive']===true
                &&$this->restorable($move)===$move['delta']&&$move['delta']>0;
            if((($return>0&&!$alreadyRestored)||((!$verified||$recheck)&&$move['delta']!==0))
                &&!$this->confirmedChange($company,$key,$source,$move))return null;
            $base=$candidate;
        }
        $wanted=$base+(int)$pending['movement'];
        if($wanted<0||$wanted>100000000)return null;
        if(!$verified&&isset($pending['detail_version'])){
            $value=json_encode(['revision'=>$pending['revision'],'movements'=>$movements,'base'=>$base],JSON_THROW_ON_ERROR);
            $this->db->run('UPDATE application_preferences SET preference_value=?,version=version+1,updated=?
                WHERE preference_key=? AND version=?',[$value,time(),$this->detailKey($company,$key),$pending['detail_version']]);
        }
        return $wanted;
    }

    private function confirmedChange(int $company,string $key,array $source,array $move): bool
    {
        $sellerRows=InventorySourceStock::excludeCatalogOnlySql($this->db);
        $listing=$this->db->all("SELECT l.remote_id,l.evidence FROM inventory_listings l WHERE l.company_id=? AND l.product_key=? AND l.provider=?
            AND l.sku=? AND l.listing_key=? AND l.remote_id NOT LIKE 'order-sku:%' AND $sellerRows LIMIT 2",[$company,$key,$source['provider'],$source['sku'],$source['listingKey']]);
        if(count($listing)!==1)return false;
        if(!empty($move['restockRequired'])){
            $evidence=json_decode($listing[0]['evidence'],true);
            if(!in_array($evidence['saleActive']??null,[1,true],true))return false;
        }
        return $this->observedMovement($company,$source['provider'],$move,$listing[0]['remote_id'],$source['quantity']);
    }

    private function hasVerifiedSend(int $company,array $pending,string $provider,int $quantity): bool
    {
        $channel=array_search($provider,MarketplaceStockJob::CHANNELS,true);
        return $channel!==false&&(bool)$this->db->one("SELECT 1 FROM marketplace_stock_requests WHERE company_id=?
            AND product_key=? AND quantity=? AND state='succeeded' AND request_id LIKE ?",
            [$company,$pending['product_key'],$quantity,'pilot:'.$channel.':sync-'.$pending['revision'].'-%']);
    }

    private function observedMovement(int $company,string $provider,array $move,string $remote,int $quantity): bool
    {
        $payload='CASE WHEN JSON_VALID(after_value) THEN after_value END';
        $json="JSON_EXTRACT($payload,'$.listing')";
        if($this->db->mysql())$json="JSON_UNQUOTE($json)";
        $rows=$this->db->all("SELECT after_value FROM audit WHERE company_id=? AND action=? AND created>=? AND $json=?
            AND JSON_EXTRACT($payload,'$.changes.quantity') IS NOT NULL
            ORDER BY id DESC LIMIT 20",[$company,'catalog_observed:'.$provider,gmdate('c',$move['from']),$remote]);
        $wanted=$quantity-$move['delta'];
        $direction=$move['delta']<=>0;
        if($wanted<0)return false;
        $restock=(int)($move['restockRequired']??0);
        $up=$move['increases']??max(0,$move['delta']);
        $down=$up-$move['delta'];
        if($up<$restock||$down<0)return false;
        foreach($rows as $row){
            $event=json_decode($row['after_value'],true,64,JSON_THROW_ON_ERROR);
            if(($event['status']??null)==='review')continue;
            $change=$event['changes']['quantity']??null;
            if(!$change)continue;
            $before=$change['before'];
            if(!is_int($before)||$before<0||$change['after']!==$quantity)return false;
            if($restock>0){
                // Require a continuous trace of the exact increases and reductions, not just a matching final count.
                $up-=max(0,$quantity-$before);
                $down-=max(0,$before-$quantity);
                if($up<0||$down<0)return false;
                if($up===0&&$down===0)return $before===$wanted;
                $quantity=$before;
                continue;
            }
            if(($quantity<=>$before)!==$direction)return false;
            if($before===$wanted)return true;
            if(($before<=>$wanted)!==$direction)return false;
            $quantity=$before;
        }
        return false;
    }

    public function currentWrite(int $company,array $job): bool
    {
        if(!preg_match('/^pilot:[a-z0-9]+:(sync|edit)-([a-f0-9]{24})-[a-f0-9]{16}$/D',$job['request_id'],$match))return false;
        $pending=$this->pending($company,$job['product_key']);
        if($this->revision($pending)!==$match[2])return false;
        return $match[1]==='edit'||($pending&&$this->sourceQuantity($company,$pending)===(int)$job['quantity']);
    }

    public function revision(?array $pending): string
    {
        return $pending['revision']??str_repeat('0',24);
    }
}

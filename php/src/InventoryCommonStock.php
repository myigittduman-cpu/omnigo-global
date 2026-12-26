<?php
declare(strict_types=1);
namespace Omnigo;

/** Tracks marketplace movements awaiting a catalogue read, without holding a stock balance. */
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
                $row['detail_version']=(int)$detail['version'];
            }
        }
        unset($row);
        return $rows;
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
        $open=$pending&&(int)$pending['next_run']!==PHP_INT_MAX&&!$this->completed($company,$pending)
            &&!$this->superseded($company,$pending);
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
        $movements=[];
        if($open){
            $movements=$this->movements($pending);
            // Earlier releases did not identify the sources of combined movements.
            if(!$movements&&(int)$pending['movement']!==0)$movements['']=['delta'=>(int)$pending['movement'],'from'=>(int)$pending['event_from']];
        }
        $prior=$movements[$provider]??['delta'=>0,'from'=>$from];
        $movements[$provider]=['delta'=>$prior['delta']+$delta,'from'=>min($from,$prior['from'])];
        $data=[bin2hex(random_bytes(12)),count($movements)===1?$provider:'',array_sum(array_column($movements,'delta')),
            min(array_column($movements,'from')),$now];
        if($pending){
            $this->db->run('UPDATE '.self::TABLE.' SET revision=?,provider=?,movement=?,event_from=?,observed_after=?,
                next_run=0,transfer_id=NULL WHERE company_id=? AND product_key=?', [...$data,$company,$product]);
        }else{
            $this->db->run('INSERT INTO '.self::TABLE.' (revision,provider,movement,event_from,observed_after,company_id,product_key,next_run)
                VALUES(?,?,?,?,?,?,?,0)',[...$data,$company,$product]);
        }
        $upsert=$this->db->mysql()?'ON DUPLICATE KEY UPDATE preference_value=VALUES(preference_value),version=version+1,updated=VALUES(updated)'
            :'ON CONFLICT(preference_key) DO UPDATE SET preference_value=excluded.preference_value,version=version+1,updated=excluded.updated';
        $value=json_encode(['revision'=>$data[0],'movements'=>$movements],JSON_THROW_ON_ERROR);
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
        return (bool)$this->db->one("SELECT 1 FROM marketplace_stock_requests WHERE company_id=? AND product_key=?
            AND state='succeeded' AND created>=? AND request_id NOT LIKE ? LIMIT 1",
            [$company,$pending['product_key'],gmdate('c',(int)$pending['observed_after']),'pilot:%:sync-'.$pending['revision'].'-%']);
    }

    /** @return array<string, array{delta: int, from: int}> */
    public function movements(array $pending): array
    {
        $moves=$pending['movements']??($pending['provider']===''?[]:[$pending['provider']=>['delta'=>(int)$pending['movement'],'from'=>(int)$pending['event_from']]]);
        // Repair the evidence window for existing revisions, including when a new order joins one.
        foreach($moves as $provider=>$move){
            $moves[$provider]['from']=min((int)$move['from'],(int)$pending['observed_after']);
        }
        return $moves;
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
            return null;
        }
        $snapshots=(new InventorySourceStock($this->db))->forKeys($company,[$key],includeCataloguePresence:true);
        $sources=[];
        foreach($snapshots[$key]??[] as $offer){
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
            $candidate=$quantity-$move['delta'];
            if($verified&&$candidate!==$base){
                if($quantity!==$base+(int)$pending['movement']||!$this->hasVerifiedSend($company,$pending,$provider,$quantity))return null;
                continue;
            }
            if($candidate<0||($base!==null&&$candidate!==$base))return null;
            if((!$verified||$recheck)&&$move['delta']!==0){
                $sellerRows=InventorySourceStock::excludeCatalogOnlySql($this->db);
                $listing=$this->db->all("SELECT l.remote_id FROM inventory_listings l WHERE l.company_id=? AND l.product_key=? AND l.provider=?
                    AND l.sku=? AND l.remote_id NOT LIKE 'order-sku:%' AND $sellerRows LIMIT 2",[$company,$key,$provider,$source['sku']]);
                if(count($listing)!==1||!$this->observedMovement($company,$provider,$move,$listing[0]['remote_id'],$quantity))return null;
            }
            $base=$candidate;
        }
        $wanted=$base+(int)$pending['movement'];
        if($wanted<0)return null;
        if(!$verified&&isset($pending['detail_version'])){
            $value=json_encode(['revision'=>$pending['revision'],'movements'=>$movements,'base'=>$base],JSON_THROW_ON_ERROR);
            $this->db->run('UPDATE application_preferences SET preference_value=?,version=version+1,updated=?
                WHERE preference_key=? AND version=?',[$value,time(),$this->detailKey($company,$key),$pending['detail_version']]);
        }
        return $wanted;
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
        foreach($rows as $row){
            $event=json_decode($row['after_value'],true,64,JSON_THROW_ON_ERROR);
            if(($event['status']??null)==='review')continue;
            $change=$event['changes']['quantity']??null;
            if(!$change)continue;
            $before=$change['before'];
            if(!is_int($before)||$change['after']!==$quantity||($quantity<=>$before)!==$direction)return false;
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

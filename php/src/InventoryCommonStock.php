<?php
declare(strict_types=1);
namespace Omnigo;

/** Tracks marketplace movements awaiting a catalogue read, without holding a stock balance. */
final class InventoryCommonStock
{
    public const TABLE = 'inventory_marketplace_stock_sync';
    public const COMMON_EDITOR = 'Stok adedini Fiyat / Stok ekranındaki Ortak stok alanından gönderin.';
    private const NEW_ORDER_WINDOW = 7200;
    private const RETRY_WINDOW = 86400;

    public function __construct(private Database $db) {}

    public static function install(Database $db): void
    {
        $suffix=$db->mysql()?', INDEX marketplace_sync_due(company_id,next_run)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':')';
        $db->run('CREATE TABLE IF NOT EXISTS '.self::TABLE.' (
            company_id INT NOT NULL, product_key VARCHAR(64) NOT NULL,
            revision VARCHAR(24) NOT NULL, provider VARCHAR(40) NOT NULL, movement INT NOT NULL,
            event_from BIGINT NOT NULL, observed_after BIGINT NOT NULL, next_run BIGINT NOT NULL, transfer_id VARCHAR(80) NULL,
            movements TEXT NULL, verified_base INT NULL,
            PRIMARY KEY (company_id,product_key)'.$suffix);
        $columns=$db->mysql()?array_column($db->all('SHOW COLUMNS FROM '.self::TABLE),'Field'):
            array_column($db->all('PRAGMA table_info('.self::TABLE.')'),'name');
        if(!in_array('movements',$columns,true))$db->run('ALTER TABLE '.self::TABLE.' ADD COLUMN movements TEXT NULL');
        if(!in_array('verified_base',$columns,true))$db->run('ALTER TABLE '.self::TABLE.' ADD COLUMN verified_base INT NULL');
    }

    public function enabled(int $company): bool
    {
        if(!IntegrationImportSchema::tableAvailable($this->db,self::TABLE,'revision'))return false;
        if(InventoryWorkflow::enabled($this->db,$company))return true;
        $profile=CustomerSetupSelection::profile($this->db,$company);
        return !empty($profile['workspacePolicy']['inventory']['marketplaceManagement'])
            &&MarketplaceStockJob::allowed($this->db,MarketplaceStockPilot::load(),$company);
    }

    public function oldestMovement(): int
    {
        return time()-self::RETRY_WINDOW;
    }

    public function pending(int $company,string $key,bool $lock=false): ?array
    {
        return $this->db->one('SELECT * FROM '.self::TABLE.' WHERE company_id=? AND product_key=?'.($lock?$this->db->lock():''),
            [$company,$key]);
    }

    public function order(int $company,array $line,?array $previous,int $net): void
    {
        $delta=(int)($previous['consumed']??0)-$net;
        if($delta===0||!$this->enabled($company))return;
        $now=time();
        if(!$previous&&strtotime($line['placedAt'])<$now-self::NEW_ORDER_WINDOW)return;
        $product=$line['productKey'];
        $pending=$this->pending($company,$product,true);
        $provider=$line['provider'];
        $from=$previous?$now-600:(int)strtotime($line['placedAt']);
        $movements=[];
        if($pending&&(int)$pending['observed_after']>=$this->oldestMovement()&&(int)$pending['next_run']!==PHP_INT_MAX
            &&!$this->completed($company,$pending)){
            $movements=$this->movements($pending);
            // Earlier releases did not identify the sources of combined movements.
            if(!$movements&&(int)$pending['movement']!==0)$movements['']=['delta'=>(int)$pending['movement'],'from'=>(int)$pending['event_from']];
        }
        $prior=$movements[$provider]??['delta'=>0,'from'=>$from];
        $movements[$provider]=['delta'=>$prior['delta']+$delta,'from'=>min($from,$prior['from'])];
        $data=[bin2hex(random_bytes(12)),count($movements)===1?$provider:'',array_sum(array_column($movements,'delta')),
            min(array_column($movements,'from')),$now,json_encode($movements,JSON_THROW_ON_ERROR)];
        if($pending){
            $this->db->run('UPDATE '.self::TABLE.' SET revision=?,provider=?,movement=?,event_from=?,observed_after=?,movements=?,
                next_run=0,transfer_id=NULL,verified_base=NULL WHERE company_id=? AND product_key=?', [...$data,$company,$product]);
        }else{
            $this->db->run('INSERT INTO '.self::TABLE.' (revision,provider,movement,event_from,observed_after,movements,company_id,product_key,next_run)
                VALUES(?,?,?,?,?,?,?,?,0)',[...$data,$company,$product]);
        }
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

    /** @return array<string, array{delta: int, from: int}> */
    public function movements(array $pending): array
    {
        if(isset($pending['movements']))return json_decode($pending['movements'],true,16,JSON_THROW_ON_ERROR);
        return $pending['provider']===''?[]:[$pending['provider']=>['delta'=>(int)$pending['movement'],'from'=>(int)$pending['event_from']]];
    }

    public function sourceQuantity(int $company,array $pending): ?int
    {
        $movements=$this->movements($pending);
        if(!$movements||isset($movements[''])||(int)$pending['observed_after']<$this->oldestMovement()
            ||(int)$pending['next_run']===PHP_INT_MAX)return null;
        $key=$pending['product_key'];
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
            if(!$verified&&$move['delta']!==0){
                $listing=$this->db->all("SELECT remote_id FROM inventory_listings WHERE company_id=? AND product_key=? AND provider=?
                    AND sku=? AND remote_id NOT LIKE 'order-sku:%' LIMIT 2",[$company,$key,$provider,$source['sku']]);
                if(count($listing)!==1||!$this->observedMovement($company,$provider,$move,$listing[0]['remote_id'],$quantity))return null;
            }
            $base=$candidate;
        }
        $wanted=$base+(int)$pending['movement'];
        if($wanted<0)return null;
        if(!$verified)$this->db->run('UPDATE '.self::TABLE.' SET verified_base=? WHERE company_id=? AND product_key=? AND revision=? AND verified_base IS NULL',
            [$base,$company,$key,$pending['revision']]);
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
        $json="JSON_EXTRACT(CASE WHEN JSON_VALID(after_value) THEN after_value END,'$.listing')";
        if($this->db->mysql())$json="JSON_UNQUOTE($json)";
        $rows=$this->db->all("SELECT after_value FROM audit WHERE company_id=? AND action=? AND created>=? AND $json=?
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

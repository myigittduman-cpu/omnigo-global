<?php
declare(strict_types=1);
namespace Omnigo;

/** Tracks marketplace movements awaiting a catalogue read, without holding a stock balance. */
final class InventoryCommonStock
{
    public const TABLE = 'inventory_marketplace_stock_sync';
    public const COMMON_EDITOR = 'Stok adedini Fiyat / Stok ekranındaki Ortak stok alanından gönderin.';
    private const WINDOW = 7200;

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
        $store=$this->db->one('SELECT * FROM companies WHERE id=?',[$company]);
        return ($store['name']??null)==='FIESTA ANKASTRE'
            && IntegrationImportSchema::tableAvailable($this->db,self::TABLE,'revision')
            && (new UpcomingPayoutStore($this->db))->fiesta()===$company;
    }

    public function oldestMovement(): int
    {
        return time()-self::WINDOW;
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
        if(!$previous&&strtotime($line['placedAt'])<$this->oldestMovement())return;
        $product=$line['productKey'];
        $pending=$this->pending($company,$product,true);
        $provider=$line['provider'];
        $from=$previous?$now-600:(int)strtotime($line['placedAt']);
        if($pending&&(int)$pending['observed_after']>=$this->oldestMovement()&&(int)$pending['next_run']!==PHP_INT_MAX){
            if(!$this->completed($company,$pending)){
                $provider=$pending['provider']===$provider?$provider:'';
                $delta+=(int)$pending['movement'];
                $from=min($from,(int)$pending['event_from']);
            }
        }
        $revision=bin2hex(random_bytes(12));
        if($pending){
            $this->db->run('UPDATE '.self::TABLE.' SET revision=?,provider=?,movement=?,event_from=?,observed_after=?,next_run=0,transfer_id=NULL
                WHERE company_id=? AND product_key=?',[$revision,$provider,$delta,$from,$now,$company,$product]);
        }else{
            $this->db->run('INSERT INTO '.self::TABLE.' (company_id,product_key,revision,provider,movement,event_from,observed_after,next_run)
                VALUES(?,?,?,?,?,?,?,0)',[$company,$product,$revision,$provider,$delta,$from,$now]);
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

    public function sourceQuantity(int $company,array $pending): ?int
    {
        if($pending['provider']===''||!(int)$pending['movement']||(int)$pending['observed_after']<$this->oldestMovement()
            ||(int)$pending['next_run']===PHP_INT_MAX)return null;
        $snapshots=(new InventorySourceStock($this->db))->forKeys($company,[$pending['product_key']],includeCataloguePresence:true);
        $source=array_values(array_filter($snapshots[$pending['product_key']]??[],static fn(array $offer):bool=>
            $offer['provider']===$pending['provider']&&($offer['catalogPresent']??true)
            &&$offer['health']==='current'&&strtotime($offer['observedAt'])>(int)$pending['observed_after']));
        if(count($source)!==1)return null;
        $quantity=$source[0]['quantity'];
        $listing=$this->db->all("SELECT remote_id FROM inventory_listings WHERE company_id=? AND product_key=? AND provider=?
            AND sku=? AND remote_id NOT LIKE 'order-sku:%' LIMIT 2",
            [$company,$pending['product_key'],$pending['provider'],$source[0]['sku']]);
        if(count($listing)!==1)return null;
        return $this->observedMovement($company,$pending,$listing[0]['remote_id'],$quantity)?$quantity:null;
    }

    private function observedMovement(int $company,array $pending,string $remote,int $quantity): bool
    {
        $json="JSON_EXTRACT(CASE WHEN JSON_VALID(after_value) THEN after_value END,'$.listing')";
        if($this->db->mysql())$json="JSON_UNQUOTE($json)";
        $rows=$this->db->all("SELECT after_value FROM audit WHERE company_id=? AND action=? AND created>=? AND $json=?
            ORDER BY id DESC LIMIT 20",[$company,'catalog_observed:'.$pending['provider'],gmdate('c',(int)$pending['event_from']),$remote]);
        $wanted=$quantity-(int)$pending['movement'];
        $direction=(int)$pending['movement']<=>0;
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

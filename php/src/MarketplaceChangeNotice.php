<?php
declare(strict_types=1);
namespace Omnigo;

/** Internal stock notifications reference the exact catalogue audit, never a price or raw seller payload. */
final class MarketplaceChangeNotice
{
    public const EVENT='marketplace_product_changed';

    public function __construct(private Database $db){}

    public static function message(array $detail):string
    {
        $change=$detail['marketplaceChange']??[];
        $fields=$change['fields']??[];
        $summary=match($change['status']??''){
            'added'=>'Yeni ilan',
            'removed'=>'İlan katalogda görünmüyor',
            'review'=>'Eşleşme incelenmeli',
            'resolved'=>'Eşleşme doğrulandı',
            default=>'Güncellendi',
        };
        if($fields&&!in_array($change['status'],['added','removed'],true))$summary.=' · '.implode(', ',$fields);
        return ActivityNotification::clean($change['provider']??'').' · '.ActivityNotification::clean($change['sku']??'').' · '.$summary;
    }

    public function publish(int $company,int $auditId,array $entry,?string $listingKey=null):void
    {
        try{
            $provider=$entry['provider'];
            $code=array_search($provider,InventoryCatalogPage::LABELS,true);
            if($auditId<1||$code===false||!MarketplaceVisibility::visible($code)||!DirectMarketplaceTransfers::readsCatalog($code)
                ||$entry['listing']===''||str_starts_with($entry['listing'],'order-sku:'))return;
            $status=$entry['status'];
            if($status==='added'&&!$this->hasBaseline($company,$code))return;
            if($status==='changed'){
                // First enrichment is not a correction, and a temporary unknown observation is not a change.
                $entry['changes']=array_filter($entry['changes'],static function(array $pair,string $key):bool{
                    if($key==='imageCandidates')return is_array($pair['before'])&&is_array($pair['after']);
                    if(in_array($pair['before'],[null,'',[]],true)||$pair['after']===null)return false;
                    return $key!=='title'||!str_starts_with((string)$pair['before'],'Stok kodu:');
                },ARRAY_FILTER_USE_BOTH);
                if(!$entry['changes'])return;
            }
            $item=InventoryMarketplaceChangeView::item(['after_value'=>json_encode($entry,JSON_THROW_ON_ERROR),'created'=>gmdate('c')],$provider,true);
            if(!$item||$item['sku']===''||!IntegrationImportSchema::tableAvailable($this->db,'order_notifications','id'))return;
            $key=$this->linkedCard($company,$provider,$listingKey??hash('sha256',$entry['listing']),$entry['listing']);
            if($key===null)return;
            $change=['companyId'=>$company,'auditId'=>$auditId,'provider'=>$provider,'productKey'=>$key,
                'sku'=>$item['sku'],'title'=>$item['title'],'status'=>$status,'fields'=>array_column($item['changes'],'field')];
            $summary=['events'=>[self::EVENT],'section'=>'inventory','audience'=>'admin','productTitle'=>$item['title'],'marketplaceChange'=>$change];
            $publish=fn()=>(new OperationalNotifications($this->db))->publish($company,'operation',$auditId,$code,$summary);
            if($this->db->pdo->inTransaction())$publish();
            else $this->db->transaction($publish);
        }catch(\Throwable){
            // The seller's confirmed update must survive an unavailable notification subsystem.
            error_log('Could not record marketplace product notification for audit '.$auditId.'.');
        }
    }

    /** A newly seen listing is new only relative to a previous scan of the same seller connection. */
    private function hasBaseline(int $company,string $code):bool
    {
        if(isset(DirectMarketplaceTransfers::LABELS[$code])){
            return MarketplaceStockJob::directCatalogRead($this->db,$company,$code,time())['lastVerifiedStart']!==null;
        }
        $row=$this->db->one('SELECT p.started_at,p.completed_at,c.updated FROM inventory_catalog_verified_passes p
            JOIN records c ON c.company_id=p.company_id AND c.kind=?
            WHERE p.company_id=? AND p.provider=? ORDER BY c.updated DESC LIMIT 1',['integration_'.$code,$company,$code]);
        $connected=strtotime($row['updated']??'');
        return $connected!==false&&$connected<(int)$row['started_at']&&(int)$row['completed_at']>=(int)$row['started_at']
            &&(int)$row['completed_at']<=time();
    }

    private function linkedCard(int $company,string $provider,string $listingKey,string $remote):?string
    {
        $primary='COALESCE('.InventoryStockCard::productKeySql($this->db,'b').','.InventoryStockCard::productKeySql($this->db,'l').')';
        $row=$this->db->one("SELECT p.product_key,l.evidence FROM inventory_listings l
            LEFT JOIN inventory_links b ON b.company_id=l.company_id AND b.provider=l.provider
                AND b.source_product=l.product_key AND b.state='active'
            JOIN inventory_products p ON p.company_id=l.company_id AND p.product_key=$primary AND TRIM(p.sku)<>''
            WHERE l.company_id=? AND l.provider=? AND l.listing_key=? AND l.remote_id=?
                AND NOT EXISTS (SELECT 1 FROM inventory_removed_products r WHERE r.company_id=p.company_id AND r.product_key=p.product_key)",
            [$company,$provider,$listingKey,$remote]);
        if(!$row||!preg_match('/^[a-f0-9]{64}$/D',$row['product_key']))return null;
        $evidence=json_decode($row['evidence'],true,64);
        return ($evidence['identityVerified']??null)===true&&empty($evidence['catalogRemoved'])&&empty($evidence['deleted'])?$row['product_key']:null;
    }
}

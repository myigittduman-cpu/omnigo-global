<?php
declare(strict_types=1);
namespace Omnigo;

/** A recent offer can be shown during a partial scan. Absence needs a verified full pass. */
final class InventoryStatusCoverage
{
    public function __construct(private Database $db,private ?DirectMarketplaceStore $directStore=null){}

    public function channels(int $company,int $now):array
    {
        $result=[];
        $jobs=array_column($this->db->all('SELECT provider,last_success,error FROM inventory_catalog_jobs WHERE company_id=?',[$company]),null,'provider');
        $passes=array_column($this->db->all('SELECT provider,started_at,completed_at FROM inventory_catalog_verified_passes WHERE company_id=?',[$company]),null,'provider');
        $progress=array_column($this->db->all('SELECT provider,state FROM inventory_catalog_progress WHERE company_id=?',[$company]),'state','provider');
        $records=array_column($this->db->all("SELECT kind,updated FROM records WHERE company_id=? AND (kind LIKE 'integration_%' OR kind LIKE 'catalog_fault_%')",[$company]),'updated','kind');
        $stores=array_filter((new CustomerMarketplaces($this->db))->listing($company),self::visible(...));
        $proofs=(new IntegrationImportCatalogSummary($this->db))->sources($company,array_column($stores,'provider'),$now);
        foreach($stores as $store){
            $provider=$store['provider'];
            $job=$jobs[$provider]??[];
            $checked=strtotime($job['last_success']??'');
            $connected=strtotime($records['integration_'.$provider]??'');
            $start=InventoryMarketplaceFilter::verifiedPassStart($this->db,$company,$provider);
            $proof=$proofs[$provider]??[];
            $ready=$connected!==false&&$checked!==false&&$checked>=$connected&&$checked>=$now-1800&&$checked<=$now+300
                &&empty($job['error'])&&!isset($records['catalog_fault_'.$provider]);
            $pass=$passes[$provider]??[];
            $complete=$ready&&$start!==null&&$start>=$connected&&$start>=$now-7200&&$start<=$checked
                &&$start===(int)($pass['started_at']??0)&&$checked===(int)($pass['completed_at']??0);
            if(($provider==='trendyol'||isset($progress[$provider]))&&
                (($proof['state']??null)!=='verified'||$proof['startedAt']!==$start))$complete=false;
            $since=max($connected?:0,$now-1800,$start??0);
            $result[$store['name']]=self::channel($provider,$store['name'],$ready,$complete,$checked,$since);
            if($provider==='pazarama'&&($proof['state']??null)==='verified'){
                $result[$store['name']]['saleProofStart']=$proof['startedAt'];
            }
        }
        $direct=new DirectMarketplaceConnections($this->db,$this->directStore);
        // Skip the separate storefront before loading its settings.
        foreach(DirectMarketplaceConnections::PROVIDERS as $provider=>$definition){
            if(!self::visible(['provider'=>$provider,...$direct->status($company,$provider)]))continue;
            $proof=MarketplaceStockJob::directCatalogRead($this->db,$company,$provider,$now);
            $checked=strtotime($jobs[$provider]['last_success']??'');
            $result[$definition['name']]=self::channel($provider,$definition['name'],$proof['state']==='verified',$proof['complete'],$checked,$proof['cutoffAt']??$now);
        }
        return $result;
    }

    private static function visible(array $store):bool
    {
        return $store['selected']&&$store['configured']&&!$store['hidden']
            &&$store['provider']!=='shopify'&&MarketplaceVisibility::visible($store['provider']);
    }

    private static function channel(string $code,string $name,bool $ready,bool $complete,int|false $checked,int $since):array
    {
        return ['name'=>$name,'code'=>$code,
            'ready'=>$ready,'complete'=>$complete,'checkedAt'=>$checked===false?null:gmdate('c',$checked),
            'since'=>$since,'activeCount'=>$ready?0:null,'totalQuantity'=>$ready?0:null];
    }
}

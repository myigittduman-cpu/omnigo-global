<?php
declare(strict_types=1);
namespace Omnigo;

/** A recent offer can be shown during a partial scan. Absence needs a verified full pass. */
final class InventoryStatusCoverage
{
    public function __construct(private Database $db,private ?DirectMarketplaceStore $directStore=null){}

    /** Visible, configured seller accounts only. Historical reads do not require a fresh scan. */
    public function connected(int $company):array
    {
        $stores=array_filter((new CustomerMarketplaces($this->db))->listing($company),self::visible(...));
        $labels=array_column($stores,'name','provider');
        $direct=new DirectMarketplaceConnections($this->db,$this->directStore);
        foreach(DirectMarketplaceConnections::PROVIDERS as $provider=>$definition){
            if(self::visible(['provider'=>$provider,...$direct->status($company,$provider)]))$labels[$provider]=$definition['name'];
        }
        return $labels;
    }

    /** Shared by read-only stock views. No change to write permissions. */
    public function homeConnected(int $company):array
    {
        $labels=$this->connected($company);
        if($this->teknosaConnected($company))$labels['teknosa']=DirectMarketplaceConnections::TEKNOSA['name'];
        return $labels;
    }

    public function teknosaConnected(int $company):bool
    {
        if((new UpcomingPayoutStore($this->db))->fiesta()!==$company)return false;
        $store=(new DirectMarketplaceConnections($this->db,$this->directStore))->status($company,'teknosa');
        return $store['selected']&&$store['configured']&&!$store['hidden'];
    }

    public function channels(int $company,int $now,?string $homeChannel=null,bool $includeTeknosa=false):array
    {
        $result=[];
        if(FiestaParasutCards::protectedStock($this->db,$company)){
            // A local identity link is not evidence of the remote sale state or quantity.
            $labels=$homeChannel!==null||$includeTeknosa?$this->homeConnected($company):$this->connected($company);
            foreach($labels as $provider=>$name){
                if($homeChannel===null||$name===$homeChannel)$result[$name]=self::channel($provider,$name,false,false,false,$now);
            }
            return $result;
        }
        $jobs=array_column($this->db->all('SELECT provider,last_success,error FROM inventory_catalog_jobs WHERE company_id=?',[$company]),null,'provider');
        $passes=array_column($this->db->all('SELECT provider,started_at,completed_at FROM inventory_catalog_verified_passes WHERE company_id=?',[$company]),null,'provider');
        $progress=array_column($this->db->all('SELECT provider,state FROM inventory_catalog_progress WHERE company_id=?',[$company]),'state','provider');
        $records=array_column($this->db->all("SELECT kind,updated FROM records WHERE company_id=? AND (kind LIKE 'integration_%' OR kind LIKE 'catalog_fault_%')",[$company]),'updated','kind');
        $labels=$homeChannel!==null||$includeTeknosa?$this->homeConnected($company):$this->connected($company);
        if($homeChannel!==null)$labels=array_intersect($labels,[$homeChannel]);
        $standard=array_intersect_key($labels,CustomerMarketplaces::PROVIDERS);
        $proofs=(new IntegrationImportCatalogSummary($this->db))->sources($company,array_keys($standard),$now);
        foreach($standard as $provider=>$name){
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
            $result[$name]=self::channel($provider,$name,$ready,$complete,$checked,$since);
            if($complete)$result[$name]['verifiedStart']=$start;
            if($provider==='pazarama'&&($proof['state']??null)==='verified'){
                $result[$name]['saleProofStart']=$proof['startedAt'];
            }
        }
        foreach(array_intersect_key($labels,DirectMarketplaceConnections::PROVIDERS+['teknosa'=>DirectMarketplaceConnections::TEKNOSA]) as $provider=>$name){
            $proof=MarketplaceStockJob::directCatalogRead($this->db,$company,$provider,$now,$homeChannel!==null);
            $checked=strtotime($jobs[$provider]['last_success']??'');
            $result[$name]=self::channel($provider,$name,$proof['state']==='verified',$proof['complete'],$checked,$proof['cutoffAt']??$now);
            if(isset($proof['activeOffers']))$result[$name]['activeOffers']=$proof['activeOffers'];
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

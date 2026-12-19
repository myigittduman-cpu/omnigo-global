<?php
declare(strict_types=1);
namespace Omnigo;

final class MarketplaceListingCoverage
{
    public function __construct(private Database $db,private ?IntegrationVault $vault=null){}

    public function unavailable(int $company,string $key,array $targets):array
    {
        $vault=$this->vault??new IntegrationVault($this->db,dirname(__DIR__).'/storage/backup.key');
        $connected=[];
        foreach(InventoryCatalogPage::SUPPORTED as $provider){
            if(!empty($vault->get($company,$provider)['enabled']))$connected[]=$provider;
        }
        $now=time();
        $summary=new IntegrationImportCatalogSummary($this->db);
        $sources=$summary->sources($company,$connected,$now);
        foreach(array_keys(MarketplaceStockJob::DIRECT_WRITES) as $provider){
            if(MarketplaceStockJob::configuration($this->db,$vault,$company,$provider)===null)continue;
            $connected[]=$provider;
            $sources[$provider]=MarketplaceStockJob::directCatalogRead($this->db,$company,$provider,$now);
        }
        $coverage=[];
        foreach($sources as $provider=>$source){
            $verified=$source['state']==='verified';
            $coverage[]=['name'=>InventoryCatalogPage::LABELS[$provider],'ready'=>$verified,
                'since'=>gmdate('c',$source['cutoffAt']??max($now-1800,$source['startedAt']??0)),
                'complete'=>$verified&&($source['complete']??true)];
        }
        $product=$this->db->one('SELECT product_key,sku,barcode FROM inventory_products WHERE company_id=? AND product_key=?',[$company,$key]);
        $presence=$product?(new InventoryMarketplaceAvailability($this->db))->forProducts($company,[$product],[],[],$coverage):[];
        $presenceByProvider=array_column($presence[$key]??[],'status','provider');
        $ready=array_column($targets,'provider');
        $result=[];
        foreach($connected as $provider){
            $label=InventoryCatalogPage::LABELS[$provider];
            if(in_array($label,$ready,true))continue;
            $state='unverified';
            $listingPresence='unverified';
            $closed=false;
            if($sources[$provider]['state']==='verified'){
                $start=gmdate('Y-m-d\TH:i:s',$sources[$provider]['cutoffAt']??max($now-1800,$sources[$provider]['startedAt']));
                $sale=$summary->saleExpression('?');
                $rows=$this->db->all("SELECT l.product_key,$sale active FROM inventory_listings l
                    WHERE l.company_id=? AND (l.product_key=? OR l.sku IN
                    (SELECT sku FROM inventory_listings WHERE company_id=? AND product_key=? AND sku<>''))
                    AND l.provider=? AND l.remote_id<>'' AND l.remote_id NOT LIKE 'order-sku:%' AND l.observed_at>=? AND l.observed_at<=?",
                    [$start,$company,$key,$company,$key,$label,$start,gmdate('Y-m-d\TH:i:s\Z',$now+300)]);
                $listingPresence=match(true){
                    in_array($key,array_column($rows,'product_key'),true)=>'present',
                    $rows!==[]||($presenceByProvider[$label]??null)==='unmatched'=>'unmatched',
                    ($sources[$provider]['complete']??true)=>'missing',
                    default=>'unverified',
                };
                $closed=$listingPresence==='present'&&!array_filter($rows,
                    static fn(array $row):bool=>$row['product_key']!==$key||$row['active']===null||(int)$row['active']!==0);
                if(in_array($listingPresence,['present','missing'],true))$state='missing';
                foreach($rows as $row){
                    if($row['active']===null||$row['product_key']!==$key){$state='unverified';break;}
                    if((int)$row['active']===1)$state='ineligible';
                }
            }
            if($provider==='idefix'&&!MarketplaceProviderWrites::idefixApproved($this->db,$company))$state='approval_required';
            $result[]=['provider'=>$label,'state'=>$state,'listingPresence'=>$listingPresence,'closed'=>$closed];
        }
        return $result;
    }
}

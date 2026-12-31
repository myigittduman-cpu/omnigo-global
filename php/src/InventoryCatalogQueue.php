<?php
declare(strict_types=1);
namespace Omnigo;

/** One page per job, bounded retries. Independent from the order import queue. */
final class InventoryCatalogQueue
{
    public function __construct(private Database $db,private IntegrationVault $vault){}
    public function tick(int $company,int $deadline):void
    {
        if(!(new InventorySettings($this->db))->marketplaceEnabled($company))return;
        if(!FiestaParasutCards::protectedStock($this->db,$company))$this->catalogues($company,$deadline);
        try{(new IntegrationImportReconciler($this->db))->check($company);}
        catch(\Throwable $noticeError){error_log('Omnigo katalog aktarım raporu: '.get_class($noticeError));}
    }

    private function catalogues(int $company,int $deadline):void
    {
        $enrollment=new InventoryCatalogEnrollment($this->db);
        foreach(InventoryCatalogPage::SUPPORTED as $provider){
            try{
                $connection=$this->vault->get($company,$provider);
                $enrollment->ensure($company,$provider,!empty($connection['enabled']));
            }catch(\Throwable $error){error_log('Omnigo '.InventoryCatalogPage::LABELS[$provider].' katalog görevi hazırlığı: '.get_class($error));}
        }
        $progress=new InventoryProgress($this->db);
        $gate=new ProviderRequestGate($this->db);
        $jobs=$this->db->all('SELECT * FROM inventory_catalog_jobs WHERE company_id=? AND next_run<=? ORDER BY next_run,provider',[$company,time()]);
        foreach($jobs as $job){
            if(time()+8>=$deadline)break;
            if(isset(DirectMarketplaceTransfers::LABELS[$job['provider']]))continue;
            $provider=$job['provider'];$progress->ensure($company,$provider);
            try{
                $gate->run($company,$provider,$deadline,false,fn()=>$this->read($company,$provider,$deadline,$progress));
            }catch(ProviderRequestDeferred){}
            catch(\Throwable $error){error_log('Omnigo katalog isteği: '.get_class($error));}
        }
        (new InventoryMetadataQueue($this->db,$this->vault))->tick($company,$deadline);
    }

    private function read(int $company,string $provider,int $deadline,InventoryProgress $progress): void
    {
        $job=$progress->claim($company,$provider);
        if(!$job)return;
        try{
            if(!in_array($provider,InventoryCatalogPage::SUPPORTED,true))throw new \DomainException('Bu pazaryerinde stok kataloğu henüz desteklenmiyor.');
            $access=$this->vault->get($company,$provider);
            if(!$access||empty($access['enabled']))throw new \DomainException('API bağlantısı bekleniyor.');
            $trendyol=null;
            if($provider==='trendyol'){
                $trendyol=new TrendyolCatalogProgress($this->db,$this->vault);
                $prepared=$trendyol->prepare($company,$job,(string)($access['revision']??''));
                if(!empty($prepared['restart']))return;
                $access['_inventoryCursor']=$prepared['cursor'];
            }
            $partition=(int)$job['partition_no'];
            $access['_inventoryPartition']=$partition;
            $pazarama=$provider==='pazarama'?new PazaramaCatalogPass($this->db,$this->vault,$company,$access):null;
            if($pazarama&&$partition===1){
                $page=$pazarama->approvedPage($job,$deadline);
            }else{
                $sellerInventoryOnly=$provider==='idefix'&&(new UpcomingPayoutStore($this->db))->pilot()===$company;
                $legacyBarcodes=$provider==='idefix'?array_column($this->db->all("SELECT remote_id FROM inventory_listings
                    WHERE company_id=? AND provider='idefix' AND sku=remote_id",[$company]),'remote_id'):[];
                $client=new InventoryCatalogClient($company,$sellerInventoryOnly);
                $raw=$client->page($provider,$access,(int)$job['page_no'],$deadline,$legacyBarcodes);
                $page=InventoryCatalogPage::normalize($provider,$raw,(int)$job['page_no'],$partition,
                    confirmedIdefixSellerSkus:$client->confirmedIdefixSellerSkus(),
                    confirmedIdefixOffers:$client->confirmedIdefixOffers());
                if($sellerInventoryOnly&&!empty($raw['_omnigoUnverifiedInventory'])){
                    // Keep the pool's pagination, but do not claim a stock listing from an unmatched row.
                    $page['sourceIds']=array_column($page['items'],'id');
                    $page['items']=array_values(array_filter($page['items'],static fn(array $item):bool=>!isset($raw['_omnigoUnverifiedInventory'][$item['id']])));
                }
            }
            if(FiestaParasutCards::protectedStock($this->db,$company))return;
            if($trendyol){if(!$trendyol->commit($company,$job,$page,(string)($access['revision']??'')))return;}
            else $progress->commit($company,$job,$page,$pazarama?->checkpoint($job,$page));
            try{
                IntegrationImportEvidence::catalogPage($this->db,$company,$job,$page,(string)($access['revision']??''));
                StoreSetupRun::catalogPage($this->db,$company,$job,(string)($access['revision']??''));
            }
            catch(\Throwable $noticeError){error_log('Omnigo katalog kanıtı: '.get_class($noticeError));}
        }catch(\Throwable $error){
            $progress->fail($company,$job,$error);
            if($error instanceof SyncFailure&&$error->httpStatus===429)throw $error;
        }
    }
}

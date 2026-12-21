<?php
declare(strict_types=1);
namespace Omnigo;

/** Sends the verified source listing quantity to compatible, already-matched peers. */
final class InventoryCommonStockDispatch
{
    public function __construct(private Database $db,private IntegrationVault $vault) {}

    public function tick(): bool
    {
        $common=new InventoryCommonStock($this->db);
        $transfers=new MarketplaceListingTransfers($this->db,$this->vault);
        if(!$transfers->installed()||!IntegrationImportSchema::tableAvailable($this->db,InventoryCommonStock::TABLE,'revision'))return false;
        $pilot=MarketplaceStockPilot::load();
        $now=time();
        $companies=array_map('intval',array_column($this->db->all('SELECT DISTINCT company_id FROM '.InventoryCommonStock::TABLE.' WHERE next_run<=?',
            [$now]),'company_id'));
        $companies=array_values(array_filter($companies,fn(int $company):bool=>
            MarketplaceStockJob::allowed($this->db,$pilot,$company)&&$common->enabled($company)));
        if(!$companies)return (new InventoryListingOpening($this->db))->dispatch($transfers,$this->actor(...));
        $ids=implode(',',array_fill(0,count($companies),'?'));
        $stock=$this->db->one('SELECT * FROM '.InventoryCommonStock::TABLE." WHERE company_id IN ($ids) AND next_run<=?
            ORDER BY next_run,company_id,product_key LIMIT 1",[...$companies,$now]);
        if(!$stock)return false;
        $company=(int)$stock['company_id'];
        $stock=$common->withDetails($company,[$stock])[0];
        $key=$stock['product_key'];
        $revision=$stock['revision'];
        $aged=(int)$stock['observed_after']<$common->oldestMovement();
        $retryDelay=$now-(int)$stock['observed_after']>7200?600:90;
        // Claim only a still-due revision. A concurrent manual edit parks it at PHP_INT_MAX.
        $claim=$this->db->run('UPDATE '.InventoryCommonStock::TABLE.' SET next_run=? WHERE company_id=? AND product_key=? AND revision=? AND next_run<=?',
            [$now+$retryDelay,$company,$key,$revision,$now]);
        if($claim->rowCount()!==1)return false;
        if($this->db->one('SELECT 1 FROM '.MarketplaceListingTransfers::TABLE.' WHERE company_id=? AND card_key=? AND done=0',[$company,$key]))
            return true;
        if($this->db->one("SELECT 1 FROM marketplace_stock_requests WHERE company_id=? AND product_key=?
            AND state IN ('queued','sending','accepted')",[$company,$key]))return true;
        $wanted=$common->sourceQuantity($company,$stock);
        if($wanted===null)return true;
        $actor=$this->actor();
        if(!$actor)return true;

        try{
            $excluded=[];
            $deferred=false;
            foreach($this->db->all("SELECT request_id,state FROM marketplace_stock_requests WHERE company_id=? AND product_key=?
                AND (state='uncertain' OR request_id LIKE ?)",[$company,$key,'pilot:%:sync-'.$revision.'-%']) as $request){
                $provider=MarketplaceStockJob::origin($request['request_id'])??'hepsiburada';
                $excluded[MarketplaceStockJob::CHANNELS[$provider]]=true;
                if($request['state']==='uncertain')$deferred=true;
            }
            $changes=[];
            $base=$wanted-(int)$stock['movement'];
            $movements=$common->movements($stock);
            foreach($transfers->editor($company,$key)['lines'] as $line){
                $provider=$line['provider'];
                if($line['closed']||$provider==='Shopify'||isset($excluded[$provider]))continue;
                if($line['state']!=='waiting'){
                    if($line['hasListing'])$deferred=true;
                    continue;
                }
                // A discrepancy in one listing must not stop the other verified peers.
                $observed=$base+($movements[$provider]['delta']??0);
                if($line['quantity']===$wanted)continue;
                if($line['quantity']!==$observed){$deferred=true;continue;}
                $changes[]=['provider'=>$provider,'quantity'=>$wanted];
            }
            if($changes)$transfers->submit($company,['cardKey'=>$key,'requestId'=>bin2hex(random_bytes(16)),
                'confirmed'=>true,'changes'=>$changes],$actor,commonRevision:$revision);
            elseif($aged&&!$deferred){
                // Do not keep evaluating settled historical revisions or include future listings in them.
                $this->db->run('UPDATE '.InventoryCommonStock::TABLE.' SET next_run=? WHERE company_id=? AND product_key=? AND revision=? AND next_run=?',
                    [PHP_INT_MAX,$company,$key,$revision,$now+$retryDelay]);
            }
        }catch(\DomainException|\InvalidArgumentException|\OutOfBoundsException $error){
            // Never log the exception message, which may contain listing data.
            error_log('Omnigo common stock deferred revision='.$revision.' reason='.get_class($error));
        }
        return true;
    }

    private function actor(): ?array
    {
        $security=new Security($this->db,[]);
        foreach($this->db->all("SELECT id,role FROM users WHERE role='admin' ORDER BY id") as $user){
            if($security->active((int)$user['id']))return $user;
        }
        return null;
    }
}

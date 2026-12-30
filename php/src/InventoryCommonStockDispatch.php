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
        if($wanted===null){
            $this->review($company,$stock);
            return true;
        }
        try{(new SaleStockFailure($this->db))->inspect($company,$stock,$wanted);}
        catch(\Throwable $error){error_log('Sale stock check: '.get_class($error));}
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
            // Only a previously confirmed shared count exhausted by verified orders can
            // override a different peer quantity. A single channel closing is not evidence.
            $soldOut=!$aged&&$wanted===0&&$base>0&&isset($stock['reference_at'])
                &&($stock['verified_base']??null)===$base
                &&(new UpcomingPayoutStore($this->db))->fiesta()===$company;
            $sources=$soldOut?$common->movements($stock):[];
            foreach($transfers->editor($company,$key,automaticStock:true)['lines'] as $line){
                $provider=$line['provider'];
                if($line['closed']||$provider==='Shopify'||isset($excluded[$provider]))continue;
                if($line['state']!=='waiting'){
                    if($line['hasListing'])$deferred=true;
                    continue;
                }
                // A discrepancy in one listing must not stop the other verified peers.
                if($line['quantity']===$wanted)continue;
                $stopPeer=$soldOut&&!isset($sources[$provider]);
                if(!$stopPeer&&!$common->matchesSource($stock,$provider,$line['quantity'],$base)){
                    if(isset($stock['reference_at'])){
                        $this->review($company,$stock);
                        return true;
                    }
                    $deferred=true;
                    continue;
                }
                $changes[]=['provider'=>$provider,'quantity'=>$wanted];
            }
            if($changes)$transfers->submit($company,['cardKey'=>$key,'requestId'=>bin2hex(random_bytes(16)),
                'confirmed'=>true,'changes'=>$changes],$actor,commonRevision:$revision);
            elseif($deferred)$this->review($company,$stock);
            elseif($common->confirmReference($company,$key,$wanted,$revision))return true;
            elseif($aged&&!isset($stock['reference_at'])){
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

    private function review(int $company,array $stock): void
    {
        $negative=isset($stock['verified_base'])&&$stock['verified_base']+(int)$stock['movement']<0;
        if(!$negative&&time()-(int)$stock['observed_after']<1800)return;
        if(!IntegrationImportSchema::tableAvailable($this->db,'inventory_change_events','event_key'))return;
        $key=$stock['product_key'];
        $event=hash('sha256','common-review:'.$company.':'.$key.':'.$stock['revision']);
        $this->db->transaction(function()use($company,$stock,$negative,$event,$key){
            $pending=(new InventoryCommonStock($this->db))->pending($company,$key,true);
            if(!$pending||$pending['revision']!==$stock['revision']||(int)$pending['next_run']===PHP_INT_MAX)return;
            if($this->db->one('SELECT 1 FROM inventory_change_events WHERE company_id=? AND event_key=?',[$company,$event]))return;
            $product=$this->db->one('SELECT sku,title FROM inventory_products WHERE company_id=? AND product_key=?',[$company,$key]);
            if(!$product)return;
            (new InventoryChangeEvents($this->db))->record($company,$event,$key,0,[
                'events'=>['inventory_review'],'negative'=>$negative,'productTitle'=>$product['sku'].' · '.$product['title']]);
        });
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

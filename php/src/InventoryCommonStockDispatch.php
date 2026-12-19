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
        $companies=array_map('intval',array_column($this->db->all('SELECT DISTINCT company_id FROM '.InventoryCommonStock::TABLE.' WHERE next_run<=? AND observed_after>=?',
            [time(),$common->oldestMovement()]),'company_id'));
        $companies=array_values(array_filter($companies,fn(int $company):bool=>
            MarketplaceStockJob::allowed($this->db,$pilot,$company)&&$common->enabled($company)));
        if(!$companies)return false;
        $ids=implode(',',array_fill(0,count($companies),'?'));
        $stock=$this->db->one('SELECT * FROM '.InventoryCommonStock::TABLE." WHERE company_id IN ($ids) AND next_run<=? AND observed_after>=?
            ORDER BY next_run,company_id,product_key LIMIT 1",[...$companies,time(),$common->oldestMovement()]);
        if(!$stock)return false;
        $company=(int)$stock['company_id'];
        $stock=$common->withDetails($company,[$stock])[0];
        $key=$stock['product_key'];
        $revision=$stock['revision'];
        $retryDelay=time()-(int)$stock['observed_after']>7200?600:90;
        $this->db->run('UPDATE '.InventoryCommonStock::TABLE.' SET next_run=? WHERE company_id=? AND product_key=? AND revision=?',
            [time()+$retryDelay,$company,$key,$revision]);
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
            foreach($this->db->all("SELECT request_id FROM marketplace_stock_requests WHERE company_id=? AND product_key=?
                AND (state='uncertain' OR request_id LIKE ?)",[$company,$key,'pilot:%:sync-'.$revision.'-%']) as $request){
                $provider=MarketplaceStockJob::origin($request['request_id'])??'hepsiburada';
                $excluded[MarketplaceStockJob::CHANNELS[$provider]]=true;
            }
            $changes=[];
            $base=$wanted-(int)$stock['movement'];
            $movements=$common->movements($stock);
            foreach($transfers->editor($company,$key)['lines'] as $line){
                $provider=$line['provider'];
                if($line['state']!=='waiting'||$line['closed']||$provider==='Shopify'||isset($excluded[$provider]))continue;
                // A discrepancy in one listing must not stop the other verified peers.
                $observed=$base+($movements[$provider]['delta']??0);
                if($line['quantity']!==$observed||$line['quantity']===$wanted)continue;
                $changes[]=['provider'=>$provider,'quantity'=>$wanted];
            }
            if($changes)$transfers->submit($company,['cardKey'=>$key,'requestId'=>bin2hex(random_bytes(16)),
                'confirmed'=>true,'changes'=>$changes],$actor,commonRevision:$revision);
        }catch(\DomainException|\InvalidArgumentException|\OutOfBoundsException){
            // A later catalogue pass or a newer marketplace event may resolve the mismatch.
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

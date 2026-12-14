<?php
declare(strict_types=1);
namespace Omnigo;

/** Sends the verified source listing quantity to compatible, already-matched peers. */
final class InventoryCommonStockDispatch
{
    public function __construct(private Database $db,private IntegrationVault $vault) {}

    public function tick(): bool
    {
        $company=(new UpcomingPayoutStore($this->db))->fiesta();
        $common=new InventoryCommonStock($this->db);
        $transfers=new MarketplaceListingTransfers($this->db,$this->vault);
        if($company===null||!$common->enabled($company)||!$transfers->installed()
            ||!MarketplaceStockJob::allowed($this->db,MarketplaceStockPilot::load(),$company))return false;
        $stock=$this->db->one('SELECT * FROM '.InventoryCommonStock::TABLE.' WHERE company_id=? AND next_run<=? AND observed_after>=?
            ORDER BY next_run,product_key LIMIT 1',[$company,time(),$common->oldestMovement()]);
        if(!$stock)return false;
        $key=$stock['product_key'];
        $revision=$stock['revision'];
        $settled=$common->completed($company,$stock);
        $this->db->run('UPDATE '.InventoryCommonStock::TABLE.' SET next_run=? WHERE company_id=? AND product_key=? AND revision=?',
            [$settled?PHP_INT_MAX:time()+90,$company,$key,$revision]);
        if($settled||$this->db->one('SELECT 1 FROM '.MarketplaceListingTransfers::TABLE.' WHERE company_id=? AND card_key=? AND done=0',[$company,$key]))
            return true;
        if($this->db->one("SELECT 1 FROM marketplace_stock_requests WHERE company_id=? AND product_key=?
            AND state IN ('queued','sending','accepted','uncertain')",[$company,$key]))return true;
        $wanted=$common->sourceQuantity($company,$stock);
        if($wanted===null)return true;
        $actor=$this->actor();
        if(!$actor)return true;

        try{
            $changes=[];
            $previous=max(0,$wanted-(int)$stock['movement']);
            foreach($transfers->editor($company,$key)['lines'] as $line){
                if($line['state']!=='waiting'||$line['closed']||$line['provider']===$stock['provider']||$line['provider']==='Shopify')continue;
                if($line['quantity']===$wanted)continue;
                // The source must account for the entire difference. An unrelated discrepancy
                // or an ambiguous target cannot be overwritten with this order's quantity.
                if($line['quantity']!==$previous)return true;
                $changes[]=['provider'=>$line['provider'],'quantity'=>$wanted];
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

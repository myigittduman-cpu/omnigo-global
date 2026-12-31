<?php
declare(strict_types=1);
namespace Omnigo;

/** Only a newly opened offer can follow an existing, verified common quantity. */
final class InventoryListingOpening
{
    public function __construct(private Database $db) {}

    public function cancel(int $company,string $provider,string $listing): void
    {
        if(!$this->db->pdo->inTransaction())throw new \LogicException('Catalogue lock required');
        if(FiestaParasutCards::protectedStock($this->db,$company))return;
        $event=hash('sha256',"opening\0".$provider."\0".$listing);
        $this->db->run("DELETE FROM inventory_change_events WHERE company_id=? AND event_key=? AND state='listing_stock'",[$company,$event]);
    }

    public function record(int $company,string $card,string $provider,string $listing,string $sku,int $quantity): void
    {
        if(!$this->db->pdo->inTransaction())throw new \LogicException('Catalogue lock required');
        if(!$this->enabled($company))return;
        $card=InventoryStockCard::primaryKey($this->db,$company,$card);
        $event=hash('sha256',"opening\0".$provider."\0".$listing);
        $this->cancel($company,$provider,$listing);
        $keys=InventoryStockCard::sourceKeys(CustomerSetupSelection::profile($this->db,$company),[$card]);
        if(!$keys)return;
        $in=implode(',',array_fill(0,count($keys),'?'));
        if(!$this->db->one("SELECT 1 FROM inventory_listings WHERE company_id=? AND product_key IN ($in)
            AND provider NOT IN (?, 'Shopify') AND remote_id NOT LIKE 'order-sku:%' AND source_quantity IS NOT NULL LIMIT 1",
            [$company,...$keys,$provider]))return;
        $token=bin2hex(random_bytes(16));
        $payload=compact('provider','listing','sku','quantity','token')+['openedAt'=>time()];
        $this->db->run("INSERT INTO inventory_change_events(company_id,event_key,product_key,actor_id,payload,state,created)
            VALUES(?,?,?,0,?,'listing_stock',?)",[$company,$event,$card,json_encode($payload,JSON_THROW_ON_ERROR),gmdate('c')]);
    }

    /** Returns null when peer evidence is stale, conflicting or missing. Zero is a valid stock. */
    private function wanted(int $company,string $card,array $opening): ?int
    {
        $keys=InventoryStockCard::sourceKeys(CustomerSetupSelection::profile($this->db,$company),[$card]);
        $sources=(new InventorySourceStock($this->db))->forKeys($company,$keys,includeCataloguePresence:true,
            includeVerifiedPazaramaSale:true,preserveListingKeys:true);
        $peers=[];$found=false;
        foreach($sources as $offers)foreach($offers as $id=>$offer){
            if(!($offer['catalogPresent']??true))continue;
            if($offer['provider']===$opening['provider']){
                if($found||$id!==$opening['provider'].':'.$opening['listing']||$offer['sku']!==$opening['sku']
                    ||$offer['quantity']!==$opening['quantity']||$offer['health']!=='current'||$offer['saleActive']!==true)return null;
                $found=true;
            }else{
                if($offer['saleActive']===null)return null;
                $peers[]=$offer;
            }
        }
        if(!$found||!$peers)return null;
        return InventorySharedStock::calculate($peers,['marketplaceOnly'=>true])['verifiedTotalQuantity'];
    }

    public function dispatch(MarketplaceListingTransfers $transfers,callable $actor): bool
    {
        $company=(new UpcomingPayoutStore($this->db))->fiesta();
        // This legacy queue derives quantities from other channels. Never claim or expire it for ERP stock.
        if(!$company||FiestaParasutCards::protectedStock($this->db,$company)
            ||!IntegrationImportSchema::tableAvailable($this->db,'inventory_change_events','event_key'))return false;
        $event=$this->db->one("SELECT * FROM inventory_change_events WHERE company_id=? AND state='listing_stock' AND created<=?
            ORDER BY created,event_key LIMIT 1",[$company,gmdate('c')]);
        if(!$event)return false;
        $card=$event['product_key'];
        $opening=json_decode($event['payload'],true,16,JSON_THROW_ON_ERROR);
        $match="company_id=? AND event_key=? AND state='listing_stock' AND payload=?";
        $params=[$company,$event['event_key'],$event['payload']];
        // Legacy events used a two-hour expiry. Keep their original age for backoff only.
        $opening['openedAt']??=(int)($opening['expires']??time())-7200;
        unset($opening['expires']);
        $delay=time()-$opening['openedAt']>=7200?600:90;
        $claim=gmdate('c',time()+$delay);
        if($this->db->run("UPDATE inventory_change_events SET created=? WHERE $match AND created=?",
            [$claim,...$params,$event['created']])->rowCount()!==1)return false;
        $match.=' AND created=?';
        $params[]=$claim;
        $defer=function(string $reason)use($opening,$match,$params):bool{
            $changed=($opening['reason']??null)!==$reason;
            $opening['reason']=$reason;
            $opening['attempts']=($opening['attempts']??0)+1;
            $opening['lastAttemptAt']=time();
            $updated=$this->db->run("UPDATE inventory_change_events SET payload=? WHERE $match",
                [json_encode($opening,JSON_THROW_ON_ERROR),...$params]);
            if($changed&&$updated->rowCount()===1)error_log('Omnigo listing stock deferred reason='.$reason);
            return true;
        };
        try{
            if($this->enabled($company)){
                $wanted=$this->wanted($company,$card,$opening);
                if($wanted===null)return $defer('unverified_stock');
                if($wanted!==$opening['quantity']){
                    $user=$actor();
                    if(!$user)return $defer('missing_actor');
                    $transfers->submit($company,['cardKey'=>$card,'requestId'=>$opening['token'],'confirmed'=>true,
                        'changes'=>[['provider'=>$opening['provider'],'quantity'=>$wanted]]],$user,
                        commonEdit:true,openingKey:$event['event_key']);
                }
            }
            if(!FiestaParasutCards::protectedStock($this->db,$company))
                $this->db->run("DELETE FROM inventory_change_events WHERE $match",$params);
        }catch(\DomainException|\InvalidArgumentException|\OutOfBoundsException $error){
            return $defer('transfer_'.get_class($error));
        }
        return true;
    }

    private function enabled(int $company): bool
    {
        return !FiestaParasutCards::protectedStock($this->db,$company)
            &&(new UpcomingPayoutStore($this->db))->fiesta()===$company
            &&(new InventoryCommonStock($this->db))->enabled($company)
            &&MarketplaceStockJob::allowed($this->db,MarketplaceStockPilot::load(),$company);
    }

    /** Check again under the transfer's company lock. Never supersede a sale or a manual write. */
    public function verify(int $company,string $card,string $key,string $token,array $changes,array $plan,?array $stock): void
    {
        $row=$this->db->one("SELECT payload,created FROM inventory_change_events WHERE company_id=? AND product_key=?
            AND event_key=? AND state='listing_stock'".$this->db->lock(),[$company,$card,$key]);
        $opening=json_decode($row['payload']??'{}',true,16,JSON_THROW_ON_ERROR);
        $provider=$opening['provider']??'';
        $targets=$plan['targets'][$provider]??[];
        if(!$this->enabled($company)||($opening['token']??null)!==$token||strtotime($row['created'])<=time()
            ||count($targets)!==1||$targets[0]['key']!==$opening['listing']||$targets[0]['sku']!==$opening['sku']
            ||$targets[0]['quantity']!==$opening['quantity']||$targets[0]['requestId']!==null
            ||($stock&&(int)$stock['next_run']!==PHP_INT_MAX&&!(new InventoryCommonStock($this->db))->completed($company,$stock))
            ||$this->db->one("SELECT 1 FROM marketplace_stock_requests WHERE company_id=? AND product_key=? AND state IN ('queued','sending','accepted','uncertain')",[$company,$card])
            ||($wanted=$this->wanted($company,$card,$opening))===null||$wanted===$opening['quantity']
            ||$changes!==[$provider=>['quantity'=>$wanted,'priceCents'=>null]])
            throw new \DomainException('Yeni ilan için ortak stok yeniden doğrulanacak.');
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

/** Gönderilen ortak sayım canlı kaynaktan dönünce aynı fark ikinci kez eklenmez. */
final class ProductStockRebase
{
    private static ?\WeakMap $installed=null;
    public function __construct(private Database $db){}
    private static function event(string $id):string{return hash('sha256','shared-stock-publication:'.$id);}
    private static function failed(array $row,array $plan):bool
    {
        if(!(int)$row['done'])return false;$states=[];
        foreach($plan['lines'] as $line)foreach($line['details']??[] as $detail)if(($detail['kind']??'')==='stock')$states[]=$detail['state'];
        return $states&&!array_diff($states,['failed']);
    }
    private function pending(int $company,string $product):array
    {
        self::$installed??=new \WeakMap();
        if(!isset(self::$installed[$this->db])){
            if(!IntegrationImportSchema::tableAvailable($this->db,MarketplaceListingTransfers::TABLE,'done'))return [];
            self::$installed[$this->db]=true;
        }
        return $this->db->all('SELECT * FROM marketplace_listing_transfers WHERE company_id=? AND card_key=? AND payload LIKE ? ORDER BY created DESC LIMIT 20',[$company,$product,'%"sharedStockAdjustment":%']);
    }
    public function requireReady(int $company,string $product,string $request):void
    {
        $id=substr(hash('sha256','product-stock:'.$request),0,36);
        foreach($this->pending($company,$product) as $row){
            $plan=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
            if($row['request_id']===$id||!isset($plan['sharedStockAdjustment'])||self::failed($row,$plan))continue;
            if(!(int)$row['done']||!$this->db->one('SELECT event_key FROM inventory_ledger WHERE company_id=? AND event_key=?',[$company,self::event($row['request_id'])]))
                throw new \DomainException('Önceki ortak stok gönderiminin canlı okuması bekleniyor. Sonucu Aktarım Sonuçları bölümünden kontrol edin.');
        }
    }
    public function prepare(int $company,string $product,array $plan,array $input):array
    {
        $count=$this->db->one('SELECT quantity_after FROM inventory_ledger WHERE company_id=? AND event_key=? AND kind IN (?,?)',[$company,hash('sha256','manual:'.$input['requestId']),'horoz_set','horoz_initialize']);
        if(!$count||(int)$count['quantity_after']!==$input['amount'])throw new \DomainException('Gönderimin ortak stok sayımı doğrulanamadı.');
        $stock=InventorySharedStock::calculate((new InventorySourceStock($this->db))->forKeys($company,[$product])[$product]??[]);
        $reference=$stock['marketplaceReference'];
        if(!$reference||empty($plan['targets'][$reference['provider']])||!is_string($input['sourceVersion']??null)||!hash_equals((string)$stock['sourceVersion'],$input['sourceVersion']))throw new \DomainException('Ortak stok kaynağı değişti veya gönderim hedefi doğrulanamadı. Güncel ürünü yeniden açın.');
        $plan['sharedStockQuantity']=$input['amount'];
        $plan['sharedStockAdjustment']=$input['amount']-$stock['marketplaceQuantity'];
        return $plan;
    }
    public function observe(int $company,string $product,string $provider,string $remote,string $sku,?int $quantity):void
    {
        if($quantity===null)return;$pending=$this->pending($company,$product);
        if(!$pending||(new InventorySettings($this->db))->preferences($company)['mode']!=='horoz')return;
        foreach($pending as $row){
            $plan=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
            if(!array_key_exists('sharedStockAdjustment',$plan)||self::failed($row,$plan))continue;
            $event=self::event($row['request_id']);
            if($this->db->one('SELECT event_key FROM inventory_ledger WHERE company_id=? AND event_key=?',[$company,$event]))continue;
            $approved=array_filter($plan['targets'][$provider]??[],static fn($target)=>$target['remoteId']===$remote&&$target['sku']===$sku);
            if(!$approved)continue;
            $reference=InventoryReferenceStock::resolve((new InventorySourceStock($this->db))->forKeys($company,[$product])[$product]??[])['reference'];
            if(!$reference||empty($plan['targets'][$reference['provider']])||(int)$reference['quantity']!==(int)$plan['sharedStockQuantity'])continue;
            $manual=$this->db->one('SELECT adjustment FROM inventory_shared_stock WHERE company_id=? AND product_key=?'.$this->db->lock(),[$company,$product]);
            $remaining=(int)($manual['adjustment']??0)-(int)$plan['sharedStockAdjustment'];
            $this->db->run('UPDATE inventory_shared_stock SET adjustment=? WHERE company_id=? AND product_key=?',[$remaining,$company,$product]);
            $this->db->run('INSERT INTO inventory_ledger(company_id,event_key,product_key,kind,delta,quantity_after,request_hash,actor_id,note,created) VALUES(?,?,?,?,?,?,?,?,?,?)',[$company,$event,$product,'horoz_publication',0,(int)$reference['quantity']+$remaining,hash('sha256',$row['request_id']),(int)$row['actor_id'],'Gönderilen ortak stok canlı kaynaktan doğrulandı.',gmdate('c')]);
        }
    }
}

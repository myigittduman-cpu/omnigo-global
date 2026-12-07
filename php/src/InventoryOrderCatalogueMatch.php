<?php
declare(strict_types=1);
namespace Omnigo;

/** Retire order-only Hepsiburada aliases after a confirmed catalogue read. */
final class InventoryOrderCatalogueMatch
{
    public const EVENT='inventory_order_card_matched';

    public function __construct(private Database $db){}

    public function reconcile(int $company,int $observedSince=0,?array $onlySkus=null,bool $preview=false):array
    {
        $match=function()use($company,$observedSince,$onlySkus,$preview):array{
            if(!$this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]))return [];
            $row=$this->db->one('SELECT payload FROM company_profiles WHERE company_id=?'.$this->db->lock(),[$company]);
            $profile=json_decode($row['payload']??'{}',true,64,JSON_THROW_ON_ERROR);
            $policy=InventoryLiveSkuIdentity::POLICY;
            $members=$profile[$policy]['orderMembers']??[];
            $primary=InventoryStockCard::primaryProductSql($this->db);
            $matches=[];
            $orders=$this->db->all("SELECT p.product_key,p.sku,p.barcode FROM inventory_products p WHERE p.company_id=?
                AND $primary AND p.sku LIKE 'ENT-HB%' AND p.quantity IS NULL
                AND EXISTS (SELECT 1 FROM inventory_pending_lines n WHERE n.company_id=p.company_id AND n.product_key=p.product_key AND n.provider='Hepsiburada')
                AND EXISTS (SELECT 1 FROM inventory_listings l WHERE l.company_id=p.company_id AND l.product_key=p.product_key AND l.provider='Hepsiburada' AND l.remote_id LIKE 'order-sku:%')
                AND NOT EXISTS (SELECT 1 FROM inventory_listings l WHERE l.company_id=p.company_id AND l.product_key=p.product_key AND (l.provider<>'Hepsiburada' OR l.remote_id NOT LIKE 'order-sku:%'))
                AND NOT EXISTS (SELECT 1 FROM inventory_removed_products r WHERE r.company_id=p.company_id AND r.product_key=p.product_key)",[$company]);
            foreach($orders as $order){
                if($onlySkus!==null&&!in_array($order['sku'],$onlySkus,true))continue;
                $barcode=substr($order['sku'],6);
                if($order['sku']!=='ENT-HB'.$barcode||!InventoryCatalog::validGtin($barcode)
                    ||($order['barcode']!==''&&$order['barcode']!==$barcode))continue;
                $locked=$this->db->one('SELECT quantity FROM inventory_products WHERE company_id=? AND product_key=?'.$this->db->lock(),[$company,$order['product_key']]);
                if(!$locked||$locked['quantity']!==null)continue;
                if($this->hasIndependentStock($company,$order['product_key']))continue;
                $target=$this->target($company,$barcode,$observedSince);
                if(!$target)continue;
                $members[$order['product_key']]=$target['product_key'];
                $matches[]=['fromKey'=>$order['product_key'],'toKey'=>$target['product_key'],
                    'fromSku'=>$order['sku'],'toSku'=>$target['sku'],'productTitle'=>$target['title'],'barcode'=>$barcode];
            }
            if($preview||!$matches)return $matches;
            $profile[$policy]['orderMembers']=$members;
            $payload=json_encode($profile,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
            if($row)$this->db->run('UPDATE company_profiles SET payload=?,version=version+1 WHERE company_id=?',[$payload,$company]);
            else $this->db->run('INSERT INTO company_profiles(company_id,payload) VALUES(?,?)',[$company,$payload]);
            $notifications=new OperationalNotifications($this->db);
            foreach($matches as $match){
                $this->db->run('INSERT INTO audit(user_id,company_id,action,record_id,after_value,created) VALUES(NULL,?,?,NULL,?,?)',
                    [$company,'Sipariş kaydı güncel Stok Kartı ile eşleştirildi',json_encode($match,JSON_THROW_ON_ERROR),gmdate('c')]);
                $notifications->publish($company,'operation',$this->db->insertId(),'Hepsiburada',
                    [...$match,'events'=>[self::EVENT],'section'=>'inventory','audience'=>'admin']);
            }
            return $matches;
        };
        return $this->db->pdo->inTransaction()?$match():TransactionRetry::run($this->db,$match);
    }

    private function hasIndependentStock(int $company,string $key):bool
    {
        foreach(['inventory_manual_products','inventory_purchase_prices','inventory_shared_stock','inventory_ledger'] as $table)
            if($this->db->one("SELECT 1 FROM $table WHERE company_id=? AND product_key=? LIMIT 1",[$company,$key]))return true;
        return (bool)$this->db->one('SELECT 1 FROM inventory_links WHERE company_id=? AND (product_key=? OR source_product=?) LIMIT 1',[$company,$key,$key])
            ||(bool)$this->db->one("SELECT 1 FROM inventory_commands WHERE company_id=? AND product_key=? AND state='pending' LIMIT 1",[$company,$key]);
    }

    public function relatedStocks(int $company,array $product):array
    {
        $barcode=$product['barcode'];
        if(!InventoryCatalog::validGtin($barcode)
            ||!$this->db->one("SELECT 1 FROM inventory_products p WHERE p.company_id=? AND p.sku=? AND p.quantity IS NULL
                AND EXISTS (SELECT 1 FROM inventory_pending_lines n WHERE n.company_id=p.company_id AND n.product_key=p.product_key AND n.provider='Hepsiburada')",
                [$company,'ENT-HB'.$barcode]))return [];
        $offers=$this->offers($company,$barcode);
        $anchor=[];$channels=[];
        foreach($offers as $offer){
            $sku=trim($offer['listing_sku']);
            $evidence=json_decode($offer['evidence'],true,32,JSON_THROW_ON_ERROR);
            if($sku===''||empty($evidence['identityVerified'])||self::offerBarcode($evidence)!==$barcode)continue;
            if($offer['provider']==='Hepsiburada')$anchor[$offer['product_key']]=true;
            elseif((int)$offer['visible_card']===1)$channels[$offer['provider']][$offer['product_key']][$sku][]=$offer['listing_key'];
        }
        if(count($anchor)!==1||!isset($anchor[$product['product_key']]))return [];
        $keys=[];$listings=[];
        foreach($channels as $provider=>$cards){
            if(count($cards)!==1)continue;
            $key=array_key_first($cards);
            if($key===$product['product_key']||count($cards[$key])!==1)continue;
            $keys[]=$key;
            foreach(reset($cards[$key]) as $listing)$listings[$provider.':'.$listing]=true;
        }
        $stocks=(new InventorySourceStock($this->db))->forKeys($company,array_values(array_unique($keys)),onlyListings:$listings);
        return array_merge(...array_values($stocks));
    }

    private static function offerBarcode(array $evidence):string
    {
        return ($evidence['barcode']??'')?:($evidence['metadataBarcode']??'');
    }

    private function offers(int $company,string $barcode):array
    {
        $primary=InventoryStockCard::primaryProductSql($this->db);
        $directBarcode="JSON_EXTRACT(l.evidence,'$.barcode')";
        $metadataBarcode="JSON_EXTRACT(l.evidence,'$.metadataBarcode')";
        if($this->db->mysql()){
            $directBarcode="JSON_UNQUOTE($directBarcode)";
            $metadataBarcode="JSON_UNQUOTE($metadataBarcode)";
        }
        $offers=$this->db->all("SELECT p.product_key,p.sku,p.title,p.barcode,l.sku listing_sku,l.provider,l.listing_key,l.evidence,l.observed_at,l.source_quantity,
                CASE WHEN $primary AND NOT EXISTS (SELECT 1 FROM inventory_removed_products r
                    WHERE r.company_id=p.company_id AND r.product_key=p.product_key) THEN 1 ELSE 0 END visible_card
            FROM inventory_listings l LEFT JOIN inventory_products p ON p.company_id=l.company_id AND p.product_key=l.product_key
            WHERE l.company_id=? AND l.remote_id NOT LIKE 'order-sku:%'
            AND (p.barcode=? OR $directBarcode=? OR $metadataBarcode=?)",
            [$company,$barcode,$barcode,$barcode]);
        $cutoffs=[];
        foreach(array_unique(array_column($offers,'provider')) as $provider){
            $code=array_search($provider,InventoryCatalogPage::LABELS,true);
            if($code!==false)$cutoffs[$provider]=InventoryMarketplaceFilter::verifiedPassStart($this->db,$company,$code);
        }
        return array_filter($offers,static fn(array $offer):bool=>
            strtotime($offer['observed_at'])>=($cutoffs[$offer['provider']]??0));
    }

    private function target(int $company,string $barcode,int $observedSince):?array
    {
        $codes=[];$verified=[];
        foreach($this->offers($company,$barcode) as $row){
            $sku=trim($row['listing_sku']);
            $evidence=json_decode($row['evidence'],true,32,JSON_THROW_ON_ERROR);
            if($sku===''||empty($evidence['identityVerified'])||str_starts_with(InventoryLiveSkuIdentity::normalize($sku),'ENT-HB'))return null;
            $codes[]=$sku;
            $sourceBarcode=self::offerBarcode($evidence);
            if($row['provider']==='Hepsiburada'&&(int)$row['visible_card']===1&&trim($row['sku'])===$sku
                &&$sourceBarcode===$barcode&&($row['barcode']===''||$row['barcode']===$barcode)
                &&strtotime($row['observed_at'])>=$observedSince&&$row['source_quantity']!==null)
                $verified[$row['product_key']]=$row;
        }
        return count(array_unique($codes))===1&&count($verified)===1?reset($verified):null;
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

/** Identity is never inferred from a title. Only one exact, tenant-local listing can match. */
final class InventoryMetadataWriter
{
    public function __construct(private Database $db){}
    public function apply(int $company,array $item):bool
    {
        $write=function()use($company,$item):bool{
            $store=$this->db->one('SELECT id,name FROM companies WHERE id=?'.$this->db->lock(),[$company]);
            return $this->applyLocked($company,$item,($store['name']??null)==='FIESTA ANKASTRE');
        };
        return $this->db->pdo->inTransaction()?$write():$this->db->transaction($write);
    }

    private function applyLocked(int $company,array $item,bool $barcodeDirectory):bool
    {
        if(trim($item['sku'])==='')return false;
        $key=InventoryLiveSkuIdentity::load($this->db,$company)->key($item['sku']);
        $listings=array_filter($this->listings($company,$key),static function(array $row)use($item):bool{
            $evidence=json_decode($row['evidence'],true,32,JSON_THROW_ON_ERROR);
            $source=$evidence['sourceCatalogId']??'';
            return InventoryLiveSkuIdentity::normalize($row['sku'])===InventoryLiveSkuIdentity::normalize($item['sku'])
                && ($source===''||$source===($item['hbSku']??''));
        });
        if(!$listings)return false;
        $product=$this->db->one('SELECT * FROM inventory_products WHERE company_id=? AND product_key=?'.$this->db->lock(),[$company,$key]);
        if(!$product)return false;
        $manual=$this->db->one('SELECT product_key FROM inventory_manual_products WHERE company_id=? AND product_key=?',[$company,$key]);
        // Catalogue details must not move a row, change quantities/prices or remap a saved identity.
        $canUpdateIdentity=!$manual&&!FiestaParasutCards::protectedStock($this->db,$company);
        if($canUpdateIdentity&&(str_starts_with($product['title'],'Stok kodu:')||$product['title']===$product['sku']))
            $this->db->run('UPDATE inventory_products SET title=?,version=version+1 WHERE company_id=? AND product_key=?',[$item['title'],$company,$key]);
        $validBarcode=InventoryCatalog::validGtin($item['barcode']);
        if($canUpdateIdentity&&$product['barcode']===''&&$validBarcode)$this->db->run('UPDATE inventory_products SET barcode=? WHERE company_id=? AND product_key=?',[$item['barcode'],$company,$key]);
        foreach($listings as $listing){
            $evidence=json_decode($listing['evidence'],true,32,JSON_THROW_ON_ERROR);
            $before=$evidence;
            $evidence['metadataTitle']=$item['title'];
            // A title-only refresh must not renew an earlier barcode observation in the directory.
            if(!$barcodeDirectory||$validBarcode||empty($evidence['metadataBarcode']))$evidence['metadataAt']=gmdate('c');
            if($validBarcode)$evidence['metadataBarcode']=$item['barcode'];
            unset($evidence['hepsiburadaPublicationFields']);
            $defaults=$barcodeDirectory?array_intersect_key((array)($item['sellerDefaults']??[]),
                array_flip(['sellerSku','brandId','vatRate','categoryId','attributes','additionalImages'])):[];
            $verified=!$barcodeDirectory||!array_key_exists('sellerDefaults',$item)||($defaults['sellerSku']??null)===$item['sku'];
            if(($evidence['sourceCatalogId']??'')!==''&&$evidence['sourceCatalogId']===($item['hbSku']??null)&&
                $validBarcode&&$verified&&(!empty($item['publication'])||$defaults))
                $evidence['hepsiburadaPublicationFields']=['catalogId'=>$item['hbSku'],'barcode'=>$item['barcode'],
                    'values'=>$item['publication']??[],...$defaults];
            $content=InventoryImageCandidates::captureGallery($evidence,$item['content']??[],$item['images']??[]);
            if($content)$evidence['metadataContent']=array_replace($evidence['metadataContent']??[],$content);
            if(array_key_exists('images',$content))$evidence['imageCandidates']=$content['images'];
            if($item['brand']!=='')$evidence['imageBrand']=$item['brand'];
            $this->db->run("UPDATE inventory_listings SET evidence=? WHERE company_id=? AND provider='Hepsiburada' AND listing_key=?",[json_encode($evidence,JSON_THROW_ON_ERROR),$company,$listing['listing_key']]);
            (new MarketplaceCatalogChanges($this->db))->metadata($company,$listing,$before,$evidence);
        }
        if(!$manual&&$product['image_url']===''&&$item['images']){
            (new InventoryImageQueue($this->db))->enqueue($company,$key);
            $this->db->run("UPDATE inventory_image_jobs SET next_run=0 WHERE company_id=? AND product_key=? AND state IN ('queued','retry')",[$company,$key]);
        }
        return true;
    }

    private function listings(int $company,string $key):array
    {
        return $this->db->all("SELECT listing_key,remote_id,sku,evidence FROM inventory_listings WHERE company_id=? AND provider='Hepsiburada' AND product_key=?",[$company,$key]);
    }
    public function pending(int $company):int
    {
        [$where,$args]=InventoryMarketplaceFilter::listingWhere($this->db,$company,'hepsiburada','all');
        return (int)$this->db->one("SELECT COUNT(*) n FROM inventory_products p
            WHERE p.company_id=? AND (p.title LIKE 'Stok kodu:%' OR p.title=p.sku)
            AND EXISTS (SELECT 1 FROM inventory_listings ml WHERE $where
                AND ml.source_quantity>0 AND JSON_EXTRACT(ml.evidence,'$.saleActive')=1)",[$company,...$args])['n'];
    }
}

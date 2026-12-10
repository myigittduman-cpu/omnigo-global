<?php
declare(strict_types=1);
namespace Omnigo;

final class ShopifyCardMatch
{
    public static function existing(Database $db,int $company,string $sku,string $barcode,?string $previous):string
    {
        $validBarcode=InventoryCatalog::validGtin($barcode);
        $rows=$db->all("SELECT product_key,sku,barcode FROM inventory_products
            WHERE company_id=? AND ((sku=? AND sku<>'') OR (barcode=? AND barcode<>''))",
            [$company,$sku,$validBarcode?$barcode:'']);
        $matches=[];
        foreach($rows as $row){
            $sameSku=$sku!=='' && strcasecmp($sku,$row['sku'])===0;
            $sameBarcode=$validBarcode && $barcode===$row['barcode'];
            if(!$sameSku && !$sameBarcode)continue;
            if($sameSku && $barcode!=='' && $row['barcode']!=='' && $barcode!==$row['barcode'])
                throw new CatalogIdentityConflict('Shopify stok kodu ile kart barkodu uyuşmuyor.');
            $matches[InventoryStockCard::primaryKey($db,$company,$row['product_key'])]=true;
        }
        if(count($matches)!==1)throw new CatalogIdentityConflict('Shopify varyantı için tek bir mevcut stok kartı doğrulanamadı.');
        $key=(string)array_key_first($matches);
        if(($previous!==null && $previous!==$key) || (new InventoryVisibility($db))->removed($company,$key))
            throw new CatalogIdentityConflict('Shopify varyantının mevcut kart bağlantısını kontrol edin.');
        return $key;
    }
}

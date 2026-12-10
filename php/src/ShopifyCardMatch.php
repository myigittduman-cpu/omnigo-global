<?php
declare(strict_types=1);
namespace Omnigo;

final class ShopifyCardMatch
{
    public static function existing(Database $db,int $company,string $sku,string $barcode,?string $previous,string $variant=''):string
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
        $binding=$db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',[hash('sha256','shopify_card:'.$company.':'.$variant)]);
        if($binding){
            $confirmed=json_decode($binding['preference_value'],true,16,JSON_THROW_ON_ERROR);
            $card=$db->one('SELECT sku,barcode FROM inventory_products WHERE company_id=? AND product_key=?',[$company,$confirmed['target']]);
            if(!$card || $sku!==$confirmed['sku'] || $barcode!==$confirmed['barcode'] || $card['sku']!==$confirmed['cardSku']
                || ($barcode!=='' && $card['barcode']!=='' && $barcode!==$card['barcode']))
                throw new CatalogIdentityConflict('Doğrulanmış Shopify varyantının kimliği değişti.');
            $matches[InventoryStockCard::primaryKey($db,$company,$confirmed['target'])]=true;
        }
        if(count($matches)!==1)throw new CatalogIdentityConflict('Shopify varyantı için tek bir mevcut stok kartı doğrulanamadı.');
        $key=(string)array_key_first($matches);
        if(($previous!==null && $previous!==$key) || (new InventoryVisibility($db))->removed($company,$key))
            throw new CatalogIdentityConflict('Shopify varyantının mevcut kart bağlantısını kontrol edin.');
        return $key;
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

/** Only one verified listing for the same barcode supplies publication defaults. */
final class HepsiburadaPublicationDefaults
{
    public static function read(Database $db,int $company,array $card):array
    {
        $rows=$db->all("SELECT sku,evidence FROM inventory_listings WHERE company_id=? AND product_key=? AND provider='Hepsiburada' AND remote_id NOT LIKE 'order-sku:%'",[$company,$card['product_key']]);
        $offers=[];
        foreach($rows as $row){
            if(InventoryLiveSkuIdentity::normalize($row['sku'])!==InventoryLiveSkuIdentity::normalize($card['sku']))continue;
            $evidence=json_decode($row['evidence'],true,32,JSON_THROW_ON_ERROR);
            $catalogId=$evidence['sourceCatalogId']??'';
            $barcode=$evidence['metadataBarcode']??$evidence['sourceBarcode']??'';
            if($catalogId!==''&&is_string($barcode)&&InventoryCatalog::validGtin($barcode))
                $offers[]=['id'=>$catalogId,'barcode'=>$barcode,'fields'=>$evidence['hepsiburadaPublicationFields']??[]];
        }
        if(count($offers)!==1)return ['values'=>[]];
        $offer=$offers[0];
        $sources=$offer['fields'];
        $sameBarcode=$offer['barcode']===$card['barcode'];
        return ['barcode'=>$offer['barcode'],'matchesCard'=>$sameBarcode,'catalogSku'=>$sameBarcode?$offer['id']:null,
            'values'=>$sameBarcode&&($sources['catalogId']??null)===$offer['id']&&($sources['barcode']??null)===$offer['barcode']
                ?($sources['values']??[]):[]];
    }
}

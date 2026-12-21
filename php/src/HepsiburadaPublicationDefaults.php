<?php
declare(strict_types=1);
namespace Omnigo;

/** Only one verified listing for the same barcode supplies publication defaults. */
final class HepsiburadaPublicationDefaults
{
    public static function read(Database $db,int $company,array $card,bool $allowPrefill=true):array
    {
        if($allowPrefill&&(int)($card['company_id']??0)===$company&&(new UpcomingPayoutStore($db))->fiesta()===$company)
            return self::sellerDefaults($db,$company,$card);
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

    /** Suggestions belong only to the current seller's own matching catalog item. Do not create a draft. */
    private static function sellerDefaults(Database $db,int $company,array $card):array
    {
        $empty=['values'=>[]];
        $sku=InventoryLiveSkuIdentity::normalize($card['sku']);
        $gtin=$card['barcode']??'';
        if($sku===''||!is_string($gtin)||!InventoryCatalog::validGtin($gtin))return $empty;
        $owner=InventoryStockCard::productKeySql($db,'l',includeOrderMatches:false);
        $linked=InventoryStockCard::productKeySql($db,'b',includeOrderMatches:false);
        $rows=$db->all("SELECT l.sku,l.evidence,l.observed_at FROM inventory_listings l
            LEFT JOIN inventory_links b ON b.company_id=l.company_id AND b.provider=l.provider
                AND b.source_product=l.product_key AND b.state='active'
            WHERE l.company_id=? AND l.provider='Hepsiburada' AND COALESCE($linked,$owner)=?
            AND l.remote_id<>'' AND l.remote_id NOT LIKE 'order-sku:%'
            AND NOT EXISTS(SELECT 1 FROM inventory_removed_products r WHERE r.company_id=l.company_id AND r.product_key=l.product_key)",
            [$company,$card['product_key']]);
        if(!$rows)return $empty;
        $start=InventoryMarketplaceFilter::verifiedPassStart($db,$company,'hepsiburada')??0;
        $connection=$db->one("SELECT updated FROM records WHERE company_id=? AND kind='integration_hepsiburada'",[$company]);
        $connected=strtotime($connection['updated']??'')?:0;
        $matches=[];
        foreach($rows as $row){
            if(InventoryLiveSkuIdentity::normalize($row['sku'])!==$sku||strtotime($row['observed_at'])<max($start,$connected))continue;
            $e=json_decode($row['evidence'],true,64);
            if(!is_array($e)||($e['identityVerified']??null)!==true||!empty($e['deleted'])||!empty($e['catalogRemoved'])
                ||!empty($e['stockHasVariants'])||!empty($e['barcodeConflict']))continue;
            $catalog=$e['sourceCatalogId']??null;
            $display=InventoryMarketplaceIdentifiers::capture($e);
            if(!is_string($catalog)||!preg_match('/^[A-Z0-9]{5,34}$/D',$catalog)||$catalog===$sku||$catalog===$gtin
                ||(!empty($e['invoiceCatalogId'])&&$e['invoiceCatalogId']!==$catalog)||($display['catalogId']??$catalog)!==$catalog
                ||InventoryLiveSkuIdentity::normalize($display['sku']??$sku)!==$sku)continue;
            $barcode=$e['metadataBarcode']??$e['sourceBarcode']??$display['barcode']??null;
            if($barcode!==$gtin||(!empty($e['metadataAt'])&&(!is_string($e['metadataAt'])||strtotime($e['metadataAt'])<$connected)))continue;
            foreach([$e['sourceBarcode']??null,$e['barcode']??null,$e['catalogBarcode']??null,$display['barcode']??null] as $code){
                if($code!==null&&$code!==''&&$code!==$gtin)continue 2;
            }
            $fields=$e['hepsiburadaPublicationFields']??[];
            // A title-only refresh can leave a previous metadata barcode in place. Require the matching MPOP record too.
            if(($fields['catalogId']??null)!==$catalog||($fields['barcode']??null)!==$gtin
                ||!is_string($fields['sellerSku']??$sku)||InventoryLiveSkuIdentity::normalize($fields['sellerSku']??$sku)!==$sku)continue;
            $matches[]=$e;
        }
        if(count($matches)>1)$matches=array_values(array_filter($matches,static fn(array $e):bool=>in_array($e['saleActive']??null,[1,true],true)));
        if(count($matches)!==1)return $empty;
        $e=$matches[0];
        $values=$e['hepsiburadaPublicationFields']['values']??[];
        $prefill=self::prefill($e);
        return ['barcode'=>$gtin,'matchesCard'=>true,'catalogSku'=>$e['sourceCatalogId'],
            'values'=>array_intersect_key((array)$values,['warranty'=>true,'weight'=>true]),
            ...($prefill?['prefill'=>$prefill]:[])];
    }

    private static function prefill(array $e):array
    {
        $content=array_replace((array)($e['sourceContent']??[]),(array)($e['metadataContent']??[]));
        $fields=$e['hepsiburadaPublicationFields']??[];
        $defaults=[];
        $brand=$fields['brandId']??(($e['brand']??'')?:($e['imageBrand']??''));
        if(is_string($brand)&&trim($brand)!==''&&mb_strlen($brand)<=120&&preg_match('/\p{L}/u',$brand))
            $defaults['brandId']=InventoryListingContent::plainText($brand,120);
        $category=$content['categoryId']??null;
        if((is_string($category)||is_int($category))&&preg_match('/^[1-9][0-9]{0,9}$/D',(string)$category)){
            $defaults['categoryId']=(string)$category;
            $categoryName=$content['category']??null;
            if(is_string($categoryName)&&trim($categoryName)!=='')$defaults['categoryName']=InventoryListingContent::plainText($categoryName,250);
            if(($fields['categoryId']??null)===$defaults['categoryId']&&!empty($fields['attributes']))
                $defaults['attributes']=$fields['attributes'];
        }
        $description=$content['description']??null;
        if(is_string($description)){
            $text=InventoryListingContent::plainText($description,8000);
            if($text!=='')$defaults['description']=$text;
        }
        $images=[];
        $gallery=(array)($content['images']??$e['imageCandidates']??[]);
        if(count($gallery)===5)$gallery=array_merge($gallery,(array)($fields['additionalImages']??[]));
        foreach($gallery as $url){
            if(!InventoryImageCandidates::valid($url))continue;
            try{TrendyolListingPayload::images([$url]);}catch(\InvalidArgumentException){continue;}
            $images[$url]=true;
            if(count($images)===8)break;
        }
        if($images)$defaults['images']=array_keys($images);
        if(in_array($fields['vatRate']??null,[0,1,10,20],true))$defaults['vatRate']=$fields['vatRate'];
        return $defaults;
    }
}

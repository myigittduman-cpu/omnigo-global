<?php
declare(strict_types=1);
namespace Omnigo;

/** Display-only seller and catalogue codes. Never infer them from the shared product card. */
final class InventoryMarketplaceIdentifiers
{
    private static function code(mixed $value):?string
    {
        if(is_int($value))$value=(string)$value;
        if(!is_string($value)||trim($value)===''||mb_strlen($value)>180
            ||preg_match('/[<>\x00-\x08\x0A-\x1F\x7F\x{202A}-\x{202E}\x{2066}-\x{2069}]/u',$value)!==0)return null;
        return $value;
    }

    /** Mirakl catalogue references are separate from the shop SKU and offer ID. */
    public static function mirakl(array $row):array
    {
        $codes=[];
        $refs=$row['product_references']??null;
        if(is_array($refs))foreach($refs as $ref){
            if(!is_array($ref)||!is_string($ref['reference_type']??null))continue;
            $field=match(strtoupper($ref['reference_type'])){
                'EAN','EAN13'=>'ean','GTIN'=>'gtin','UPC'=>'barcode',default=>null,
            };
            $value=self::code($ref['reference']??null);
            if($field!==null&&$value!==null)$codes[$field][$value]=$value;
        }
        $result=['catalogId'=>self::code($row['product_sku']??null)];
        foreach($codes as $field=>$values)if(count($values)===1)$result[$field]=reset($values);
        return array_filter($result,static fn($v)=>$v!==null);
    }

    /** Only allow listed scalar fields into the observation. No remote payloads or matching aliases. */
    public static function capture(array $listing):array
    {
        $values=$listing['displayIdentifiers']??[];
        if(!is_array($values))return [];
        $result=[];
        foreach(['sku','barcode','ean','gtin','catalogId'] as $key){
            $value=self::code($values[$key]??null);
            if($value!==null)$result[$key]=$value;
        }
        return $result;
    }

    /** Preserve unusual seller values without widening the business rules for matching. */
    public static function observation(array $listing,string $sku,string $sourceBarcode):array
    {
        $display=self::capture($listing);
        foreach(['sku'=>$sku,'barcode'=>$sourceBarcode] as $field=>$normalized){
            if(isset($display[$field]))continue;
            $value=self::code($listing[$field]??null);
            if($value!==null&&$value!==$normalized)$display[$field]=$value;
        }
        return $display;
    }

    public static function listing(array $row,array $evidence,bool $includeTeknosa=false):?array
    {
        $provider=$row['provider'];
        if(!in_array($provider,InventoryCatalogPage::LABELS,true)||$provider==='Shopify'||(!MarketplaceVisibility::visible($provider)&&!($includeTeknosa&&$provider==='Teknosa'))
            ||$row['remote_id']===''||str_starts_with($row['remote_id'],'order-sku:')
            ||!empty($evidence['deleted'])||!empty($evidence['catalogRemoved']))return null;
        $display=self::capture($evidence);
        $sku=self::code($evidence['observedSellerSku']??null)??$display['sku']??self::code(
            !empty($evidence['sellerSkuCaptured'])?$row['sku']:InventoryLiveSkuIdentity::listingSku($provider,$row['remote_id'],$row['sku']));
        $catalogId=$display['catalogId']??self::code($evidence['sourceCatalogId']??null)??self::code($evidence['invoiceCatalogId']??null);
        $ean=$display['ean']??null;
        $gtin=$display['gtin']??null;
        $barcode=$display['barcode']??self::code($evidence['sourceBarcode']??null);
        if($provider==='PTT AVM'&&empty($evidence['stockHasVariants'])&&!str_contains($row['remote_id'],':')){
            // PTT can use a merchant-specific write barcode alongside a different EAN and GTIN.
            $ean??=self::code($evidence['pttEan']??null);
            $gtin??=self::code($evidence['pttGtin']??null);
            $barcode=$display['barcode']??self::code($evidence['stockBarcode']??null);
            if($barcode===null&&!array_key_exists('stockBarcode',$evidence)&&$ean===null&&$gtin===null)
                $barcode=self::code($evidence['sourceBarcode']??null)??self::code($evidence['barcode']??null);
        }else{
            $barcode??=self::code($evidence['metadataBarcode']??null)??self::code($evidence['catalogBarcode']??null)
                ??self::code($evidence['barcode']??null);
            if($provider==='Hepsiburada'&&$catalogId!==null){
                if($sku===$catalogId&&empty($evidence['sellerSkuCaptured']))$sku=null;
                if($barcode===$catalogId)$barcode=null;
            }
        }
        return compact('provider','sku','barcode','ean','gtin','catalogId');
    }

    /** Keep each separate listing, including multiple variants from one provider. */
    public static function ordered(array $snapshots):array
    {
        $groups=[];
        foreach($snapshots as $snapshot){
            if(isset($snapshot['identifiers']))$groups[$snapshot['provider']][]=$snapshot['identifiers'];
        }
        $ordered=[];
        foreach(InventoryCatalogPage::LABELS as $name){
            foreach($groups[$name]??[] as $codes)$ordered[]=$codes;
        }
        return $ordered;
    }
}

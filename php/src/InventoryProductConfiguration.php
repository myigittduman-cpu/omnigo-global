<?php
declare(strict_types=1);
namespace Omnigo;

final class InventoryProductConfiguration
{
    public static function text(mixed $value,int $limit):string
    {
        if(!is_string($value)||!mb_check_encoding($value,'UTF-8')||mb_strlen($value,'UTF-8')>$limit||preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/',$value))
            throw new \InvalidArgumentException('Ürün bilgisinin biçimini ve uzunluğunu kontrol edin.');
        return trim($value);
    }

    private static function number(mixed $value,int $max,bool $optional=false):?int
    {
        if($optional&&$value===null)return null;
        if(!is_int($value)||$value<0||$value>$max)throw new \InvalidArgumentException('Stok, fiyat veya KDV değerini kontrol edin.');
        return $value;
    }

    public static function variants(mixed $input,array $product):array
    {
        if(!is_array($input)||!array_is_list($input)||count($input)>100)throw new \InvalidArgumentException('Bir üründe en fazla 100 varyant tanımlanabilir.');
        $rows=[];$skus=[];$barcodes=[];$combinations=[];
        foreach($input as $row){
            if(!is_array($row))throw new \InvalidArgumentException('Varyant bilgilerini kontrol edin.');
            $sku=self::text($row['sku']??'',180);
            $barcode=self::text($row['barcode']??'',14);
            $name=self::text($row['name']??'',180);
            $skuKey=mb_strtolower($sku,'UTF-8');$combination=mb_strtolower($name,'UTF-8');
            if($sku===''||$name===''||$skuKey===mb_strtolower(trim($product['sku']),'UTF-8')||isset($skus[$skuKey])||isset($combinations[$combination]))
                throw new \InvalidArgumentException('Her varyant için farklı bir seçenek ve ana üründen farklı bir stok kodu girin.');
            if($barcode!==''&&(!InventoryCatalog::validGtin($barcode)||$barcode===$product['barcode']||isset($barcodes[$barcode])))
                throw new \InvalidArgumentException('Varyant barkodları geçerli ve ana üründen farklı olmalıdır.');
            $skus[$skuKey]=true;$combinations[$combination]=true;$barcodes[$barcode]=true;
            $rows[]=['name'=>$name,'sku'=>$sku,'barcode'=>$barcode,'quantity'=>self::number($row['quantity']??null,100000000),
                'priceCents'=>self::number($row['priceCents']??null,100000000000,true)];
        }
        return $rows;
    }

    public static function submissionFields(mixed $input):array
    {
        if(!is_array($input))throw new \InvalidArgumentException('İlan gönderim alanları geçersiz.');
        $values=[];
        foreach(['preparingDay','desi','warranty','weight'] as $key){
            $value=$input[$key]??null;
            if($value===null)continue;
            if((!is_int($value)&&!is_float($value))||!is_finite((float)$value)||$value<0||$value>10000)
                throw new \InvalidArgumentException('İlan gönderim alanlarını kontrol edin.');
            $values[$key]=$value;
        }
        foreach(['origin','condition'] as $key)
            if(array_key_exists($key,$input))$values[$key]=self::text($input[$key],30);
        if(array_key_exists('trendyolBarcode',$input)){
            $barcode=self::text($input['trendyolBarcode'],40);
            if($barcode!==''&&!TrendyolListingPayload::validBarcode($barcode))
                throw new \InvalidArgumentException('Trendyol ilan barkodunda yalnızca harf, rakam, nokta, tire ve alt çizgi kullanın.');
            $values['trendyolBarcode']=$barcode;
        }
        if(array_key_exists('n11Barcode',$input)){
            $barcode=self::text($input['n11Barcode'],40);
            if($barcode!==trim($input['n11Barcode'],' ')||($barcode!==''&&!N11ListingPublication::validBarcode($barcode)))
                throw new \InvalidArgumentException('n11 için geçerli bir GTIN veya harf içeren satıcı barkodu girin.');
            $values['n11Barcode']=$barcode;
        }
        if(array_key_exists('images',$input)){
            if(!is_array($input['images'])||!array_is_list($input['images'])||count($input['images'])>12)
                throw new \InvalidArgumentException('İlan görsellerini kontrol edin.');
            $values['images']=array_map(static fn($image)=>self::text($image,2048),$input['images']);
        }
        return $values;
    }

    public static function draft(mixed $input,array $channels):array
    {
        if(!is_array($input)||!in_array($input['provider']??null,array_column($channels,'id'),true))
            throw new \InvalidArgumentException('Bu mağazanın pazaryerlerinden birini seçin.');
        $draft=['provider'=>$input['provider']];
        foreach(['title'=>500,'description'=>8000,'categoryId'=>120,'brandId'=>120,'shippingTemplate'=>180] as $key=>$limit)
            $draft[$key]=self::text($input[$key]??'',$limit);
        $draft['quantity']=self::number($input['quantity']??null,100000000,true);
        $draft['priceCents']=self::number($input['priceCents']??null,100000000000,true);
        $draft['vatRate']=self::number($input['vatRate']??null,100,true);
        $attributes=$input['attributes']??[];
        if(!is_array($attributes)||!array_is_list($attributes)||count($attributes)>50)
            throw new \InvalidArgumentException('En fazla 50 ilan özelliği girilebilir.');
        $draft['attributes']=[];
        foreach($attributes as $entry){
            if(!is_array($entry))throw new \InvalidArgumentException('İlan özelliklerini kontrol edin.');
            $name=self::text($entry['name']??'',120);$value=self::text($entry['value']??'',250);
            if($name===''||$value==='')throw new \InvalidArgumentException('Her özellik için ad ve değer girin.');
            $draft['attributes'][]=['name'=>$name,'value'=>$value];
        }
        return $draft;
    }
}

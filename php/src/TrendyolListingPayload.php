<?php
declare(strict_types=1);
namespace Omnigo;

final class TrendyolListingPayload
{
    public static function validBarcode(mixed $value):bool
    {
        return is_string($value)&&preg_match('/\A[A-Za-z0-9ÇĞİÖŞÜçğıöşü._-]{1,40}\z/u',$value)===1;
    }

    public static function fromDraft(array $card,array $draft,mixed $origin,mixed $images):array
    {
        $sku=StockGatewayReceipt::code($card['sku']??null);
        if(mb_strlen($sku)>40)
            throw new \InvalidArgumentException('Trendyol için stok kodu en fazla 40 karakter olabilir.');
        $barcode=$draft['submissionFields']['trendyolBarcode']??'';
        if($barcode===''){
            $barcode=$card['barcode']??null;
            if(!is_string($barcode)||!InventoryCatalog::validGtin($barcode))
                throw new \InvalidArgumentException('Trendyol ilan barkodunu girin. Bu alan boşsa stok kartında geçerli GTIN gerekir.');
        }elseif(!self::validBarcode($barcode))
            throw new \InvalidArgumentException('Trendyol ilan barkodu en fazla 40 karakter olabilir. Harf, rakam, nokta, tire ve alt çizgi kullanın.');
        if(!is_string($origin)||!preg_match('/^[A-Z]{2}$/D',$origin))
            throw new \InvalidArgumentException('Ürün menşei için iki harfli ülke kodunu doğrulayın.');
        $imageRows=self::images($images);
        $category=self::id($draft['categoryId']??null);$brand=self::id($draft['brandId']??null);
        $title=$draft['title']??'';$description=$draft['description']??'';
        $quantity=$draft['quantity']??null;$cents=$draft['priceCents']??null;$tax=$draft['vatRate']??null;
        if(!$category||!$brand||trim($title)===''||mb_strlen($title)>100||trim($description)===''||
            !is_int($quantity)||$quantity<0||!is_int($cents)||$cents<=0||!in_array($tax,[0,1,10,20],true))
            throw new \InvalidArgumentException('Trendyol kategori ve marka kodu, başlık, açıklama, fiyat, stok ve KDV bilgilerini tamamlayın.');
        $attributes=[];
        foreach($draft['attributes']??[] as $entry){
            $id=self::id($entry['name']);$value=$entry['value'];
            if(!$id||isset($attributes[$id]))throw new \InvalidArgumentException('Her Trendyol kategori özelliği için farklı sayısal özellik kodu girin.');
            $valueIds=array_map(self::id(...),preg_split('/\s*,\s*/',trim($value)));
            $attributes[$id]=['attributeId'=>$id,...(in_array(null,$valueIds,true)?['attributeValue'=>$value]:['attributeValueIds'=>$valueIds])];
        }
        return ['barcode'=>$barcode,'productMainId'=>$sku,'stockCode'=>$sku,'title'=>$title,'description'=>$description,
            'categoryId'=>$category,'brandId'=>$brand,'quantity'=>$quantity,'listPrice'=>$cents/100,'salePrice'=>$cents/100,'vatRate'=>$tax,'origin'=>$origin,
            'images'=>$imageRows,'attributes'=>array_values($attributes)];
    }

    public static function images(mixed $images,int $maximum=8):array
    {
        if(!is_array($images)||!array_is_list($images)||count($images)<1||count($images)>$maximum)
            throw new \InvalidArgumentException('1–'.$maximum.' adet herkese açık HTTPS görsel adresi girin.');
        $rows=[];
        foreach(array_unique($images,SORT_REGULAR) as $url){
            if(!is_string($url)||strlen($url)>2048||!filter_var($url,FILTER_VALIDATE_URL)||parse_url($url,PHP_URL_SCHEME)!=='https'||
                parse_url($url,PHP_URL_USER)!==null||parse_url($url,PHP_URL_PORT)!==null||
                !preg_match('/^(?:[a-z0-9-]+\.)+[a-z]{2,}$/Di',parse_url($url,PHP_URL_HOST)??''))
                throw new \InvalidArgumentException('Herkese açık HTTPS ürün görseli gerekiyor.');
            $rows[]=['url'=>$url];
        }
        return $rows;
    }

    private static function id(mixed $value):?int
    {
        return is_string($value)&&preg_match('/^[1-9][0-9]{0,9}$/D',$value)?(int)$value:null;
    }
}

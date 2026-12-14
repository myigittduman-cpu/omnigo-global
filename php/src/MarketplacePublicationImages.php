<?php
declare(strict_types=1);
namespace Omnigo;

/** Gives a marketplace a bounded link to a chosen product photo without exposing the private gallery. */
final class MarketplacePublicationImages
{
    private const PATH='/api/listing-image';
    private const ORIGIN='https://yonetim.omnigoglobal.com';
    private const LIFETIME=1209600;

    public static function fields(Database $db,int $company,array $card,string $provider,array $fields):array
    {
        $single=$fields['image']??null;
        $images=$fields['images']??[];
        if(!is_array($images))return $fields;
        $refs=array_filter([...$images,$single],static fn($image)=>is_string($image)&&str_starts_with($image,'gallery:'));
        if(!$refs)return $fields;
        $content=self::content($db);
        $owned=array_column($content->read($company,$card['product_key'])['images'],'id');
        $expires=time()+self::LIFETIME;
        $imageUrl=static function($value)use($owned,$company,$card,$provider,$expires){
            if(!is_string($value)||!str_starts_with($value,'gallery:'))return $value;
            $id=substr($value,8);
            if(!in_array($id,$owned,true))throw new \DomainException('Seçili galeri görseli bu ürün kartında bulunamadı.');
            $query=['company'=>$company,'product'=>$card['product_key'],'image'=>$id,'provider'=>$provider,'until'=>$expires];
            return self::ORIGIN.self::PATH.'?'.http_build_query([...$query,'signature'=>self::sign($query)]);
        };
        if(array_key_exists('image',$fields))$fields['image']=$imageUrl($single);
        if(array_key_exists('images',$fields))$fields['images']=array_map($imageUrl,$images);
        return $fields;
    }

    public static function serve(Database $db,array $input,bool $body=true):never
    {
        $company=filter_var($input['company']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $until=filter_var($input['until']??null,FILTER_VALIDATE_INT);
        $product=$input['product']??null;$image=$input['image']??null;$provider=$input['provider']??null;$signature=$input['signature']??null;
        if($company===false||$until===false||$until<time()||$until>time()+self::LIFETIME||
            !is_string($product)||!preg_match('/^[a-f0-9]{64}$/D',$product)||
            !is_string($image)||!preg_match('/^[a-f0-9]{48}$/D',$image)||
            !in_array($provider,[...MarketplacePublicationQueue::PROVIDERS,...DirectListingPublication::PROVIDERS],true)||
            !is_string($signature)||!preg_match('/^[a-f0-9]{64}$/D',$signature))
            Http::fail(404,'İlan görseli bulunamadı.');
        $query=['company'=>$company,'product'=>$product,'image'=>$image,'provider'=>$provider,'until'=>$until];
        if(!hash_equals(self::sign($query),$signature))Http::fail(404,'İlan görseli bulunamadı.');
        (new InventoryVisibility($db))->requireVisible($company,$product);
        $bytes=self::content($db)->image($company,$product,$image);
        $picture=self::jpeg($bytes,$provider==='trendyol');
        header('Content-Type: image/jpeg');
        header('Content-Length: '.strlen($picture));
        header('Cache-Control: private, max-age='.max(0,min(3600,$until-time())));
        header('X-Robots-Tag: noindex, noimageindex');
        if($body)echo $picture;
        exit;
    }

    public static function jpeg(string $bytes,bool $trendyol):string
    {
        if(!function_exists('imagecreatefromstring'))throw new \RuntimeException('Sunucuda görsel işleme hazır değil.');
        $source=imagecreatefromstring($bytes);
        if(!$source)throw new \RuntimeException('İlan görseli okunamadı.');
        $sw=imagesx($source);$sh=imagesy($source);
        $width=$trendyol?1200:$sw;$height=$trendyol?1800:$sh;
        $canvas=imagecreatetruecolor($width,$height);
        imagefill($canvas,0,0,imagecolorallocate($canvas,255,255,255));
        $ratio=min($width/$sw,$height/$sh);
        $w=max(1,(int)round($sw*$ratio));$h=max(1,(int)round($sh*$ratio));
        imagecopyresampled($canvas,$source,intdiv($width-$w,2),intdiv($height-$h,2),0,0,$w,$h,$sw,$sh);
        imageresolution($canvas,96,96);
        ob_start();
        try{
            if(!imagejpeg($canvas,null,86))throw new \RuntimeException('İlan görseli hazırlanamadı.');
            $picture=(string)ob_get_contents();
        }finally{
            ob_end_clean();
            imagedestroy($source);imagedestroy($canvas);
        }
        return $picture;
    }

    private static function sign(array $query):string
    {
        $path=dirname(__DIR__).'/storage/backup.key';
        $bytes=is_file($path)?file_get_contents($path):false;
        if(!is_string($bytes)||strlen($bytes)!==32)throw new \RuntimeException('İlan görseli imzalama anahtarı hazır değil.');
        return hash_hmac('sha256',http_build_query($query),hash_hkdf('sha256',$bytes,32,'omnigo-listing-image-v1'));
    }

    private static function content(Database $db):InventoryProductContent
    {
        return new InventoryProductContent($db,new InventoryImageFile(dirname(__DIR__).'/storage/inventory-images'));
    }
}

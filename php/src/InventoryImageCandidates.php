<?php
declare(strict_types=1);
namespace Omnigo;

/** Retain only image URLs from the exact product/variant row, never descriptions. */
final class InventoryImageCandidates
{
    public const FIELDS=['imageUrls','images','imageUrl','image','productImage','product_images','product_image','resimler','resimListesi','resim'];

    public static function valid(mixed $url):bool
    {
        if(!is_string($url)||strlen($url)>2048||preg_match('/[\x00-\x20\x7f]/',$url))return false;
        $parts=parse_url($url);
        return $parts!==false&&($parts['scheme']??'')==='https'&&!isset($parts['user'])&&!isset($parts['pass'])&&(!isset($parts['port'])||$parts['port']===443)&&isset($parts['host'])&&!filter_var($parts['host'],FILTER_VALIDATE_IP)&&str_contains($parts['host'],'.');
    }
    public static function extract(array $row,?int $limit=5):array
    {
        $urls=[];
        $collect=static function(mixed $value)use(&$urls,&$collect,$limit):void{
            if($limit!==null&&count($urls)>=$limit)return;
            if(is_string($value)){if(self::valid($value))$urls[$value]=true;return;}
            if(!is_array($value))return;
            if(array_is_list($value)){
                foreach($value as $item){
                    $collect($item);
                    if($limit!==null&&count($urls)>=$limit)break;
                }
                return;
            }
            foreach(['url','imageUrl','imageURL','resimUrl','resimAdresi','originalUrl','largeUrl'] as $field)if(isset($value[$field]))$collect($value[$field]);
        };
        foreach(self::FIELDS as $field)if(isset($row[$field]))$collect($row[$field]);
        return array_keys($urls);
    }

    public static function identity(string $url):string
    {
        return substr($url,0,strcspn($url,'?#'));
    }

    /** Keep the original five display candidates and compare the rest without storing signed URLs. */
    public static function captureGallery(array &$evidence,array $content,array $candidates=[]):array
    {
        if(!isset($content['images'])&&$candidates){
            $valid=array_values(array_filter($candidates,self::valid(...)));
            if($valid)$content['images']=$valid;
        }
        if(!isset($content['images']))return $content;
        $images=$content['images'];
        if(count($images)>=5){
            $evidence['imageTail']=array_map(self::identity(...),array_slice($images,5));
            $content['images']=array_slice($images,0,5);
        }else unset($evidence['imageTail']);
        return $content;
    }
}

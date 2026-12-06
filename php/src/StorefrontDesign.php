<?php
declare(strict_types=1);
namespace Omnigo;

final class StorefrontDesign
{
    public const SECTIONS=['hero','campaigns','categories','products','looks','featured','brands','benefits','showroom','contact'];
    private const DEFAULT_SECTIONS=['hero','categories','products','benefits','contact'];
    public static function defaults(string $name):array
    {
        return ['brand'=>$name,'tagline'=>'Eviniz için özenle seçilen ürünler',
            'heroTitle'=>'Yaşam alanınıza yeni bir dokunuş','heroText'=>'Ürün koleksiyonumuzu keşfedin.',
            'theme'=>'navy','accent'=>'gold','categoryLabels'=>'Ev & Yaşam, Mutfak, Banyo','sections'=>self::DEFAULT_SECTIONS,'products'=>[],
            'images'=>['banner'=>null,'logo'=>null,'gallery'=>[]],'shop'=>StorefrontShopDesign::defaults()];
    }
    public static function validate(mixed $value,int $productLimit=100):array
    {
        if(is_object($value))$value=get_object_vars($value);
        if(!is_array($value))Http::fail(400,'Site bilgilerini kontrol edin.');
        $site=[];
        foreach(['brand'=>100,'tagline'=>180,'heroTitle'=>120,'heroText'=>500,'categoryLabels'=>200] as $name=>$limit){
            $text=$value[$name]??null;
            if(!is_string($text)||mb_strlen($text)>$limit||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/u',$text))Http::fail(400,'Site metinlerini kontrol edin.');
            $site[$name]=trim($text);
        }
        if($site['brand']===''||$site['heroTitle']==='')Http::fail(400,'Marka ve ana başlık boş bırakılamaz.');
        foreach(['theme'=>['navy','light','forest'],'accent'=>['gold','teal','coral']] as $field=>$choices){
            if(!in_array($value[$field]??null,$choices,true))Http::fail(400,'Tema seçimini kontrol edin.');
            $site[$field]=$value[$field];
        }
        $sections=$value['sections']??null;
        if(!is_array($sections)||!array_is_list($sections)||array_filter($sections,static fn($v)=>!is_string($v))||count($sections)>count(self::SECTIONS)||count($sections)!==count(array_unique($sections,SORT_REGULAR))
            ||array_diff($sections,self::SECTIONS)||!in_array('products',$sections,true))Http::fail(400,'Bölüm sırasını kontrol edin; ürünler bölümü bulunmalıdır.');
        $site['sections']=$sections;
        $products=$value['products']??null;
        if(!is_array($products)||!array_is_list($products)||count($products)>$productLimit)Http::fail(400,'En fazla '.$productLimit.' ürün seçebilirsiniz.');
        $site['products']=[];$seen=[];
        foreach($products as $item){
            if(is_object($item))$item=get_object_vars($item);
            if(!is_array($item))Http::fail(400,'Ürün seçimini kontrol edin.');
            $key=$item['key']??null;$price=$item['priceCents']??null;
            if(!is_string($key)||!preg_match('/^[a-f0-9]{64}$/D',$key)||isset($seen[$key])||!is_int($price)||$price<1||$price>999999999)
                Http::fail(400,'Seçilen ürünleri ve site satış fiyatlarını kontrol edin.');
            $image=self::imageKey($item['imageKey']??null);
            $seen[$key]=true;$site['products'][]=['key'=>$key,'priceCents'=>$price,'imageKey'=>$image];
        }
        $images=$value['images']??[];if(is_object($images))$images=get_object_vars($images);
        if(!is_array($images))Http::fail(400,'Site görsellerini kontrol edin.');
        $gallery=$images['gallery']??[];
        if(!is_array($gallery)||!array_is_list($gallery)||count($gallery)>6)Http::fail(400,'Tanıtım alanına en fazla 6 görsel ekleyebilirsiniz.');
        $site['images']=['banner'=>self::imageKey($images['banner']??null),'logo'=>self::imageKey($images['logo']??null),'gallery'=>[]];
        foreach($gallery as $key){$key=self::imageKey($key);if(!$key||in_array($key,$site['images']['gallery'],true))Http::fail(400,'Tanıtım görsellerini kontrol edin.');$site['images']['gallery'][]=$key;}
        $site['shop']=StorefrontShopDesign::validate($value['shop']??[],$site['products'],$productLimit);return $site;
    }
    private static function imageKey(mixed $value):?string
    {
        if($value===null)return null;
        if(!is_string($value)||!preg_match('/^[a-f0-9]{64}$/D',$value))Http::fail(400,'Site görselini kontrol edin.');return $value;
    }
}

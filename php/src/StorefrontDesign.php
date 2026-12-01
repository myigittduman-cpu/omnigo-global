<?php
declare(strict_types=1);
namespace Omnigo;

final class StorefrontDesign
{
    public const SECTIONS=['hero','categories','products','benefits','contact'];
    public static function defaults(string $name):array
    {
        return ['brand'=>$name,'tagline'=>'Eviniz için özenle seçilen ürünler',
            'heroTitle'=>'Yaşam alanınıza yeni bir dokunuş','heroText'=>'Ürün koleksiyonumuzu keşfedin.',
            'theme'=>'navy','accent'=>'gold','categoryLabels'=>'Ev & Yaşam, Mutfak, Banyo','sections'=>self::SECTIONS,'products'=>[]];
    }
    public static function validate(mixed $value):array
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
        if(!is_array($sections)||!array_is_list($sections)||array_filter($sections,static fn($v)=>!is_string($v))||count($sections)>5||count($sections)!==count(array_unique($sections,SORT_REGULAR))
            ||array_diff($sections,self::SECTIONS)||!in_array('products',$sections,true))Http::fail(400,'Bölüm sırasını kontrol edin; ürünler bölümü bulunmalıdır.');
        $site['sections']=$sections;
        $products=$value['products']??null;
        if(!is_array($products)||!array_is_list($products)||count($products)>100)Http::fail(400,'Pilot için en fazla 100 ürün seçebilirsiniz.');
        $site['products']=[];$seen=[];
        foreach($products as $item){
            if(is_object($item))$item=get_object_vars($item);
            if(!is_array($item))Http::fail(400,'Ürün seçimini kontrol edin.');
            $key=$item['key']??null;$price=$item['priceCents']??null;
            if(!is_string($key)||!preg_match('/^[a-f0-9]{64}$/D',$key)||isset($seen[$key])||!is_int($price)||$price<1||$price>999999999)
                Http::fail(400,'Seçilen ürünleri ve site satış fiyatlarını kontrol edin.');
            $seen[$key]=true;$site['products'][]=['key'=>$key,'priceCents'=>$price];
        }
        return $site;
    }
}

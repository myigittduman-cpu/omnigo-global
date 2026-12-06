<?php
declare(strict_types=1);
namespace Omnigo;

/** Vitrin içerikleri yalnız site taslağıdır; mağaza ve pazaryeri ayarlarından ayrıdır. */
final class StorefrontShopDesign
{
    private const PAYMENT_METHODS=['bankTransfer'=>false,'cashOnDelivery'=>false];

    public static function defaults():array
    {
        return ['layout'=>'classic','headingStyle'=>'interface','announcement'=>'','heroVideoKey'=>null,'heroButton'=>'Ürünleri keşfet',
            'categories'=>[],'brands'=>[],'campaigns'=>[],'looks'=>[],'pages'=>[],'products'=>[],
            'advantages'=>[['title'=>'Ürün bilgileri','text'=>'Modelleri ve teknik özellikleri inceleyin.'],['title'=>'Mağazayla iletişim','text'=>'Teslimat seçenekleri için bize ulaşın.']],
            'contact'=>['phone'=>'','email'=>'','address'=>'','hours'=>'','mapUrl'=>''],
            'footer'=>['legalName'=>'','serviceTitle'=>'','servicePhone'=>'','serviceUrl'=>'','registrationUrl'=>'','paymentImageKey'=>null,'newsletter'=>false,'links'=>[]],
            'seo'=>['title'=>'','description'=>'','imageKey'=>null],
            'features'=>['search'=>true,'favorites'=>true,'account'=>true,'filters'=>true]];
    }
    private static function object(mixed $value):array
    {
        if(is_object($value))$value=get_object_vars($value);
        if(!is_array($value))Http::fail(400,'Vitrin alanlarını kontrol edin.');return $value;
    }
    private static function rows(mixed $value,int $max):array
    {
        if(!is_array($value)||!array_is_list($value)||count($value)>$max)Http::fail(400,'Vitrindeki satır sayısını kontrol edin.');return array_map(self::object(...),$value);
    }
    private static function text(array $value,string $key,int $max):string
    {
        $text=$value[$key]??'';if(!is_string($text)||mb_strlen($text)>$max||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/u',$text))Http::fail(400,'Vitrin metinlerini kontrol edin.');return trim($text);
    }
    private static function choice(mixed $value,array $allowed):string
    {
        if(!is_string($value)||!in_array($value,$allowed,true))Http::fail(400,'Vitrin seçimini kontrol edin.');return $value;
    }
    private static function flag(mixed $value):bool{if(!is_bool($value))Http::fail(400,'Vitrin seçeneklerini kontrol edin.');return $value;}
    private static function id(mixed $value):string
    {
        if(!is_string($value)||!preg_match('/^[a-z][a-z0-9-]{0,39}$/D',$value))Http::fail(400,'Vitrin satırını kontrol edin.');return $value;
    }
    public static function asset(mixed $value):?string
    {
        if($value===null)return null;if(!is_string($value)||!preg_match('/^[a-f0-9]{64}$/D',$value))Http::fail(400,'Vitrin görselini kontrol edin.');return $value;
    }
    private static function assets(mixed $value,int $max=6):array
    {
        if(!is_array($value)||!array_is_list($value)||count($value)>$max)Http::fail(400,'Vitrin görsellerinin sayısını kontrol edin.');
        $result=[];foreach($value as $key){$key=self::asset($key);if(!$key||in_array($key,$result,true))Http::fail(400,'Vitrin görsellerini kontrol edin.');$result[]=$key;}return $result;
    }
    private static function url(array $value,string $key):string
    {
        $url=self::text($value,$key,500);if($url==='')return '';
        $parts=parse_url($url);if(!$parts||($parts['scheme']??'')!=='https'||empty($parts['host'])||isset($parts['user'])||isset($parts['pass'])||preg_match('/[\x00-\x20<>"\x27]/',$url))Http::fail(400,'Bağlantıyı https:// ile başlayan geçerli bir adres olarak girin.');return $url;
    }
    private static function reference(mixed $value,array $allowed):?string
    {
        if($value===null||$value==='')return null;if(!is_string($value)||!in_array($value,$allowed,true))Http::fail(400,'Vitrin bağlantısının seçimini kontrol edin.');return $value;
    }
    private static function unique(array $rows):void
    {
        $ids=array_column($rows,'id');if(count($ids)!==count(array_unique($ids)))Http::fail(400,'Vitrin satırları yinelenemez.');
    }
    public static function validate(mixed $input,array $selected,int $productLimit=100):array
    {
        $v=self::object($input??[]);$s=self::defaults();$keys=array_column($selected,'key');
        $s['layout']=self::choice($v['layout']??'classic',['classic','showcase']);$s['headingStyle']=self::choice($v['headingStyle']??'interface',['interface','editorial']);
        $s['announcement']=self::text($v,'announcement',200);$s['heroButton']=self::text($v,'heroButton',60)?:'Ürünleri keşfet';$s['heroVideoKey']=self::asset($v['heroVideoKey']??null);
        if(array_key_exists('paymentMethods',$v)){
            $methods=self::object($v['paymentMethods']);
            $s['paymentMethods']=self::PAYMENT_METHODS;
            foreach(self::PAYMENT_METHODS as $method=>$default){
                if(!array_key_exists($method,$methods))continue;
                if(!is_bool($methods[$method]))Http::fail(400,'Ödeme yöntemi ayarlarını kontrol edin.');
                $s['paymentMethods'][$method]=$methods[$method];
            }
        }
        if(isset($v['advantages'])){$s['advantages']=[];foreach(self::rows($v['advantages'],4) as $row)$s['advantages'][]=['title'=>self::text($row,'title',100),'text'=>self::text($row,'text',300)];}
        foreach(self::rows($v['categories']??[],40) as $row)$s['categories'][]=['id'=>self::id($row['id']??null),'label'=>self::text($row,'label',80),'parentId'=>$row['parentId']??null,'imageKey'=>self::asset($row['imageKey']??null)];
        self::unique($s['categories']);$roots=array_column(array_filter($s['categories'],static fn($r)=>$r['parentId']===null||$r['parentId']===''),'id');
        foreach($s['categories'] as &$row){$row['parentId']=self::reference($row['parentId'],$roots);if($row['id']===$row['parentId'])Http::fail(400,'Kategori kendi altına taşınamaz.');}unset($row);
        foreach(self::rows($v['brands']??[],20) as $row)$s['brands'][]=['id'=>self::id($row['id']??null),'name'=>self::text($row,'name',80),'description'=>self::text($row,'description',300),'logoKey'=>self::asset($row['logoKey']??null),'imageKey'=>self::asset($row['imageKey']??null)];
        self::unique($s['brands']);
        foreach(self::rows($v['pages']??[],16) as $row)$s['pages'][]=['id'=>self::id($row['id']??null),'title'=>self::text($row,'title',100),'kind'=>self::choice($row['kind']??'custom',['custom','about','showroom','contact','privacy','terms','returns','cookies','membership','consent']),'body'=>self::text($row,'body',6000),'imageKey'=>self::asset($row['imageKey']??null),'galleryKeys'=>self::assets($row['galleryKeys']??[])];
        self::unique($s['pages']);
        $catIds=array_column($s['categories'],'id');$brandIds=array_column($s['brands'],'id');$pageIds=array_column($s['pages'],'id');
        foreach(self::rows($v['products']??[],$productLimit) as $row){
            $key=self::reference($row['key']??null,$keys);if(!$key)Http::fail(400,'Vitrin ürününü seçin.');$compare=$row['compareAtCents']??null;
            if($compare!==null&&(!is_int($compare)||$compare<1||$compare>999999999))Http::fail(400,'Karşılaştırma fiyatını kontrol edin.');
            $s['products'][]=['key'=>$key,'categoryId'=>self::reference($row['categoryId']??null,$catIds),'brandId'=>self::reference($row['brandId']??null,$brandIds),'description'=>self::text($row,'description',3000),'specifications'=>self::text($row,'specifications',3000),'galleryKeys'=>self::assets($row['galleryKeys']??[]),'featured'=>self::flag($row['featured']??false),'compareAtCents'=>$compare];
        }
        $productKeys=array_column($s['products'],'key');if(count($productKeys)!==count(array_unique($productKeys)))Http::fail(400,'Vitrin ürün bilgileri yinelenemez.');
        $targets=['all'=>[], 'category'=>$catIds,'brand'=>$brandIds,'page'=>$pageIds,'product'=>$keys];
        foreach(self::rows($v['campaigns']??[],4) as $row){$kind=self::choice($row['targetKind']??'all',array_keys($targets));$target=$kind==='all'?null:self::reference($row['targetId']??null,$targets[$kind]);
            $s['campaigns'][]=['id'=>self::id($row['id']??null),'title'=>self::text($row,'title',160),'text'=>self::text($row,'text',500),'button'=>self::text($row,'button',60),'imageKey'=>self::asset($row['imageKey']??null),'targetKind'=>$kind,'targetId'=>$target];}
        self::unique($s['campaigns']);
        foreach(self::rows($v['looks']??[],6) as $row){$points=[];foreach(self::rows($row['points']??[],10) as $point){$key=self::reference($point['productKey']??null,$keys);$x=$point['x']??null;$y=$point['y']??null;
                if(!$key||!is_numeric($x)||!is_numeric($y)||(float)$x<0||(float)$x>100||(float)$y<0||(float)$y>100)Http::fail(400,'Görsel üzerindeki ürün noktalarını kontrol edin.');$points[]=['productKey'=>$key,'x'=>round((float)$x,2),'y'=>round((float)$y,2)];}
            $s['looks'][]=['id'=>self::id($row['id']??null),'title'=>self::text($row,'title',120),'caption'=>self::text($row,'caption',200),'imageKey'=>self::asset($row['imageKey']??null),'points'=>$points];}
        self::unique($s['looks']);
        $contact=self::object($v['contact']??[]);foreach(['phone'=>50,'email'=>180,'address'=>500,'hours'=>180] as $k=>$max)$s['contact'][$k]=self::text($contact,$k,$max);
        if($s['contact']['email']!==''&&!filter_var($s['contact']['email'],FILTER_VALIDATE_EMAIL))Http::fail(400,'Mağaza e-posta adresini kontrol edin.');$s['contact']['mapUrl']=self::url($contact,'mapUrl');
        $footer=self::object($v['footer']??[]);foreach(['legalName'=>200,'serviceTitle'=>100,'servicePhone'=>50] as $k=>$max)$s['footer'][$k]=self::text($footer,$k,$max);
        foreach(['serviceUrl','registrationUrl'] as $k)$s['footer'][$k]=self::url($footer,$k);$s['footer']['paymentImageKey']=self::asset($footer['paymentImageKey']??null);$s['footer']['newsletter']=self::flag($footer['newsletter']??false);
        foreach(self::rows($footer['links']??[],12) as $row)$s['footer']['links'][]=['id'=>self::id($row['id']??null),'label'=>self::text($row,'label',80),'url'=>self::url($row,'url')];self::unique($s['footer']['links']);
        $seo=self::object($v['seo']??[]);$s['seo']=['title'=>self::text($seo,'title',180),'description'=>self::text($seo,'description',320),'imageKey'=>self::asset($seo['imageKey']??null)];
        $features=self::object($v['features']??[]);foreach(array_keys($s['features']) as $k)$s['features'][$k]=self::flag($features[$k]??true);
        return $s;
    }
    public static function assetsFor(array $s,bool $includeVideo=true):array
    {
        $keys=[$includeVideo?($s['heroVideoKey']??null):null,$s['footer']['paymentImageKey']??null,$s['seo']['imageKey']??null];
        foreach(['categories','brands','campaigns','looks','pages','products'] as $group)foreach($s[$group]??[] as $r){$keys[]=$r['imageKey']??null;$keys[]=$r['logoKey']??null;array_push($keys,...($r['galleryKeys']??[]));}
        return array_values(array_unique(array_filter($keys)));
    }
}

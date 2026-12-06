<?php
declare(strict_types=1);
namespace Omnigo;

final class WebsiteModel
{
    public const CATALOG_LIMIT=250;
    public static function blank():array
    {
        $site=StorefrontDesign::defaults('');foreach(['tagline','heroTitle','heroText','categoryLabels'] as $k)$site[$k]='';
        $site['theme']='light';$site['sections']=['hero','products','contact'];$site['shop']['layout']='showcase';$site['shop']['advantages']=[];
        $site['shop']['features']=['search'=>true,'favorites'=>false,'account'=>false,'filters'=>true];
        $site['catalog']=[];$site['navigation']=[];$site['richText']=(object)[];return $site;
    }
    public static function text(mixed $v,int $max):string
    {
        if(!is_string($v)||mb_strlen($v)>$max||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/u',$v))Http::fail(400,'Site metinlerini kontrol edin.');return trim($v);
    }
    public static function validate(mixed $input):array
    {
        if(is_object($input))$input=get_object_vars($input);if(!is_array($input))Http::fail(400,'Site taslağını kontrol edin.');
        $catalog=$input['catalog']??[];if(!is_array($catalog)||!array_is_list($catalog)||count($catalog)>self::CATALOG_LIMIT)Http::fail(400,'Bir siteye en fazla '.self::CATALOG_LIMIT.' ürün ekleyebilirsiniz.');
        $items=[];$seen=[];foreach($catalog as $p){$p=(array)$p;$key=$p['key']??'';if(!is_string($key)||!preg_match('/^[a-f0-9]{64}$/D',$key)||isset($seen[$key]))Http::fail(400,'Site ürün kimliğini kontrol edin.');$seen[$key]=true;
            $price=$p['priceCents']??0;if(!is_int($price)||$price<0||$price>999999999)Http::fail(400,'Ürün fiyatını kontrol edin.');
            $items[]=['key'=>$key,'title'=>self::text($p['title']??'',180),'sku'=>self::text($p['sku']??'',80),'priceCents'=>$price,'imageKey'=>StorefrontShopDesign::asset($p['imageKey']??null),'description'=>self::text($p['description']??'',3000),'specifications'=>self::text($p['specifications']??'',3000),'categoryId'=>self::text($p['categoryId']??'',40)];
        }
        $input['products']=array_map(static fn($p)=>['key'=>$p['key'],'priceCents'=>max(1,$p['priceCents']),'imageKey'=>$p['imageKey']],$items);
        $brand=self::text($input['brand']??'',100);$title=self::text($input['heroTitle']??'',120);$input['brand']=$brand?:'Yeni site';$input['heroTitle']=$title?:'Yeni site';
        $sections=$input['sections']??[];if(!is_array($sections)||!array_is_list($sections)||array_filter($sections,static fn($s)=>!is_string($s))||count($sections)!==count(array_unique($sections))||array_diff($sections,StorefrontDesign::SECTIONS))Http::fail(400,'Site bölümlerini kontrol edin.');
        $input['sections']=array_values(array_unique([...$sections,'products']));$site=StorefrontDesign::validate($input,self::CATALOG_LIMIT);$site['sections']=$sections;$site['brand']=$brand;$site['heroTitle']=$title;$site['catalog']=$items;
        $site['shop']['layout']='showcase';$site['shop']['features']['account']=false;$site['shop']['footer']['newsletter']=false;
        foreach($items as $p)if($p['categoryId']!==''&&!in_array($p['categoryId'],array_column($site['shop']['categories'],'id'),true))Http::fail(400,'Ürünün kategorisini kontrol edin.');
        $rows=$input['navigation']??[];if(!is_array($rows)||!array_is_list($rows)||count($rows)>24)Http::fail(400,'En fazla 24 menü bağlantısı ekleyebilirsiniz.');$site['navigation']=[];
        foreach($rows as $r){$r=(array)$r;$kind=$r['kind']??'';if(!in_array($kind,['home','catalog','page','category','external'],true))Http::fail(400,'Menü hedefini seçin.');
            $target=self::text($r['target']??'',500);$label=self::text($r['label']??'',80);
            if($target!==''&&$kind==='page'&&!in_array($target,array_column($site['shop']['pages'],'id'),true))Http::fail(400,'Menü için mevcut bir sayfa seçin.');
            if($target!==''&&$kind==='category'&&!in_array($target,array_column($site['shop']['categories'],'id'),true))Http::fail(400,'Menü için mevcut bir kategori seçin.');
            if($target!==''&&$kind==='external'&&(!filter_var($target,FILTER_VALIDATE_URL)||parse_url($target,PHP_URL_SCHEME)!=='https'||parse_url($target,PHP_URL_USER)!==null))Http::fail(400,'Dış bağlantıyı https:// ile girin.');
            $site['navigation'][]=['label'=>$label,'kind'=>$kind,'target'=>$target];
        }
        $site['richText']=(object)WebsiteRichText::validate($input['richText']??[],$site);
        if (array_key_exists('checkout',$input)) $site['checkout']=WebsiteCheckout::validate($input['checkout']);
        return $site;
    }
    public static function publishable(array $site):void
    {
        WebsiteCheckout::publishable($site);
        if($site['brand']===''||$site['heroTitle']===''||!$site['sections'])Http::fail(400,'Yayımlamadan önce site adını, ana başlığı ve en az bir bölümü doldurun.');
        foreach($site['catalog'] as $p)if($p['title']==='')Http::fail(400,'Yayımlamadan önce tüm ürün adlarını doldurun.');
        foreach($site['navigation'] as $r)if($r['label']===''||(!in_array($r['kind'],['home','catalog'],true)&&$r['target']===''))Http::fail(400,'Yayımlamadan önce menü adlarını ve hedeflerini doldurun.');
        foreach($site['shop']['pages'] as $p)if($p['title']==='')Http::fail(400,'Yayımlamadan önce sayfa başlıklarını doldurun.');
        foreach($site['shop']['categories'] as $c)if($c['label']==='')Http::fail(400,'Yayımlamadan önce kategori adlarını doldurun.');
    }
    public static function references(array $site):array{return StorefrontMedia::references($site);}
}

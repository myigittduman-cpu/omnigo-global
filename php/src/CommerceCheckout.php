<?php
declare(strict_types=1);
namespace Omnigo;

/** Sunucudaki yayımlanmış katalog fiyatı kullanılır; tarayıcı toplamı kabul edilmez. */
final class CommerceCheckout
{
    public static function website(Database $db,int $company,array $input):array
    {
        if(!WebsiteAccess::available($db,$company))Http::fail(404,'Bu mağazada bağımsız site ödeme testi açık değil.');
        $project=Validation::text($input['site']??null,'Site',32);$r=(new WebsiteProjects($db))->row($company,$project);
        if($r['published_payload']===null)Http::fail(409,'Ödeme testinden önce siteyi yayımlayın.');
        $site=json_decode($r['published_payload'],true,32,JSON_THROW_ON_ERROR);$catalog=array_column($site['catalog'],null,'key');
        $cart=$input['items']??[];if(!is_array($cart)||!array_is_list($cart)||count($cart)<1||count($cart)>30)Http::fail(400,'Sepeti kontrol edin.');
        $lines=[];$seen=[];$total=0;foreach($cart as $entry){$entry=(array)$entry;$key=$entry['key']??'';if(!is_string($key)||!isset($catalog[$key])||isset($seen[$key]))Http::fail(400,'Sepet ürünlerini kontrol edin.');$seen[$key]=true;
            $q=$entry['quantity']??null;if(!is_int($q)||$q<1||$q>99)Http::fail(400,'Ürün adedini kontrol edin.');$p=$catalog[$key];if($p['priceCents']<1)Http::fail(400,'Ürün fiyatı belirlenmemiş.');
            $total+=$p['priceCents']*$q;$lines[]=['key'=>$key,'title'=>$p['title'],'unitCents'=>$p['priceCents'],'quantity'=>$q];}
        CommerceTransport::money($total);
        return ['site'=>$project,'version'=>(int)$r['published_version'],'amountCents'=>$total,'lines'=>$lines,'buyer'=>self::buyer((array)($input['buyer']??[]))];
    }
    public static function buyer(array $input):array
    {
        $out=[];foreach(['name'=>60,'surname'=>60,'email'=>100,'phone'=>20,'address'=>400,'city'=>60,'identityNumber'=>11] as $key=>$max)$out[$key]=WebsiteModel::text($input[$key]??'',$max);
        foreach(['name','surname','email','phone','address','city'] as $key)if($out[$key]==='')Http::fail(400,'Ödeme için iletişim ve adres alanlarını doldurun.');
        if(!filter_var($out['email'],FILTER_VALIDATE_EMAIL)||!preg_match('/^\+?[0-9 ()-]{7,20}$/D',$out['phone']))Http::fail(400,'E-posta veya telefonu kontrol edin.');
        return $out;
    }
    public static function ip(string $value):string
    {if(!filter_var($value,FILTER_VALIDATE_IP))Http::fail(400,'Bağlantı adresi doğrulanamadı.');return $value;}
}

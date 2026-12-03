<?php
declare(strict_types=1);
namespace Omnigo;

final class WebsiteCheckout
{
    public static function validate(mixed $value):array
    {
        if (is_object($value)) $value=get_object_vars($value);
        if (!is_array($value)||!is_bool($value['enabled']??false)) Http::fail(400,'Sipariş ayarlarını kontrol edin.');
        $iban=strtoupper(preg_replace('/\s+/u','',WebsiteModel::text($value['iban']??'',60)));
        if ($iban!==''&&!self::validIban($iban)) Http::fail(400,'Geçerli bir Türkiye IBAN’ı girin.');
        return [
            'enabled'=>$value['enabled']??false,
            'accountName'=>WebsiteModel::text($value['accountName']??'',120),
            'iban'=>$iban,
            'terms'=>WebsiteModel::text($value['terms']??'',6000),
        ];
    }

    private static function validIban(string $iban):bool
    {
        if (!preg_match('/^TR[0-9]{24}$/D',$iban)) return false;
        $digits=substr($iban,4).'2927'.substr($iban,2,2);
        $remainder=0;
        foreach (str_split($digits) as $digit) $remainder=($remainder*10+(int)$digit)%97;
        return $remainder===1;
    }

    public static function methods(array $site):array
    {
        if (($site['checkout']['enabled']??false)!==true||empty($site['checkout']['terms'])) return [];
        $methods=[];
        if (($site['shop']['paymentMethods']['bankTransfer']??false)===true
            &&!empty($site['checkout']['accountName'])&&self::validIban($site['checkout']['iban']??'')) $methods[]='bankTransfer';
        if (($site['shop']['paymentMethods']['cashOnDelivery']??false)===true) $methods[]='cashOnDelivery';
        return $methods;
    }

    public static function publishable(array $site):void
    {
        if (($site['checkout']['enabled']??false)!==true) return;
        if (!self::methods($site)||(($site['shop']['paymentMethods']['bankTransfer']??false)&&!in_array('bankTransfer',self::methods($site),true))) {
            Http::fail(400,'Sipariş koşullarını ve en az bir ödeme yöntemini tamamlayın. Havale/EFT açıksa hesap sahibi ve IBAN gereklidir.');
        }
        if (!array_filter($site['catalog'],static fn(array $product):bool=>$product['priceCents']>0)) {
            Http::fail(400,'Sipariş alabilmek için fiyatı girilmiş en az bir ürün ekleyin.');
        }
    }

    public static function buyer(mixed $input):array
    {
        $input=is_object($input)?get_object_vars($input):$input;
        if (!is_array($input)) Http::fail(400,'Teslimat bilgilerini kontrol edin.');
        $buyer=[];
        foreach (['name'=>120,'phone'=>24,'email'=>160,'city'=>80,'district'=>80,'address'=>500] as $field=>$max) {
            $buyer[$field]=WebsiteModel::text($input[$field]??'', $max);
        }
        $phone=preg_replace('/[\s().-]/','',$buyer['phone']);
        if ($buyer['name']===''||!preg_match('/^\+?[0-9]{10,15}$/D',$phone)||!filter_var($buyer['email'],FILTER_VALIDATE_EMAIL)
            ||$buyer['city']===''||$buyer['district']===''||$buyer['address']==='') {
            Http::fail(400,'Ad, telefon, e-posta ve teslimat adresini eksiksiz girin.');
        }
        $buyer['phone']=$phone;
        return $buyer;
    }
}

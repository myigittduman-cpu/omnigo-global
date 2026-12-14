<?php
declare(strict_types=1);
namespace Omnigo;

/** Defaults for the first listing. Quantities here are not inventory balances. */
final class InventoryPublicationProfile
{
    public static function normalize(mixed $input,array $channels):array
    {
        if(!is_array($input)||!is_bool($input['active']??null)||($input['productType']??null)!=='standard')
            throw new \InvalidArgumentException('Ürün durumunu ve tipini seçin.');
        $quantity=$input['quantity']??null;
        $purchase=$input['purchaseCents']??null;
        $critical=$input['criticalPriceCents']??null;
        $vat=$input['vatRate']??null;
        if(!is_int($quantity)||$quantity<0||$quantity>100000000||
            !in_array($vat,[0,1,10,20],true)||!self::money($purchase)||!self::money($critical))
            throw new \InvalidArgumentException('İlk ilan stoğunu, KDV’yi ve fiyatları kontrol edin.');
        $providers=$input['providers']??null;
        $prices=$input['prices']??null;
        if(!is_array($providers)||!array_is_list($providers)||count($providers)>11||
            count(array_unique($providers,SORT_REGULAR))!==count($providers)||!is_array($prices))
            throw new \InvalidArgumentException('Ürün için seçilen pazaryerlerini kontrol edin.');
        $allowed=array_column($channels,'id');
        foreach($providers as $provider){
            if(!is_string($provider)||!in_array($provider,$allowed,true))
                throw new \InvalidArgumentException('Bu pazaryeri mağazanın ürün akışında kullanılamıyor.');
        }
        foreach($prices as $provider=>$price){
            if(!in_array($provider,$allowed,true)||!self::money($price))
                throw new \InvalidArgumentException('Pazaryeri satış fiyatını kontrol edin.');
        }
        return ['active'=>$input['active'],'productType'=>'standard','quantity'=>$quantity,'vatRate'=>$vat,
            'currency'=>'TRY','purchaseCents'=>$purchase,'criticalPriceCents'=>$critical,'providers'=>$providers,'prices'=>$prices];
    }

    public static function requireChannel(?array $profile,string $provider,array $draft):void
    {
        if($profile===null)return;
        if(empty($profile['active'])||!in_array($provider,$profile['providers']??[],true))
            throw new \DomainException('Ürün veya bu pazaryeri için ilan aktarımı kapalı.');
        if(isset($profile['criticalPriceCents'])&&($draft['priceCents']??0)<$profile['criticalPriceCents'])
            throw new \DomainException('Satış fiyatı ürünün kritik fiyatının altında.');
        if(($profile['quantity']??null)!==($draft['quantity']??null))
            throw new \DomainException('İlk ilan stoğu Genel bölümündeki ortak adetle aynı olmalı.');
    }

    private static function money(mixed $value):bool
    {
        return $value===null||is_int($value)&&$value>=0&&$value<=100000000000;
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

/** Defaults for the first listing. Quantities here are not inventory balances. */
final class InventoryPublicationProfile
{
    private const CURRENCIES=['TRY','USD','EUR','CHF','IRR','RUB','GBP','JPY','CNY','MAD','SAR','AED','RON','BGN','CZK'];
    private const RATE_SCALE=1000000;

    public static function normalize(mixed $input,array $channels):array
    {
        if(!is_array($input)||!is_bool($input['active']??null)||($input['productType']??null)!=='standard')
            throw new \InvalidArgumentException('Ürün durumunu ve tipini seçin.');
        $quantity=$input['quantity']??null;
        $purchase=$input['purchaseCents']??null;
        $critical=$input['criticalPriceCents']??null;
        $vat=$input['vatRate']??null;
        $currency=$input['currency']??'TRY';
        $rate=$currency==='TRY'?self::RATE_SCALE:($input['rateUnits']??null);
        if(!in_array($currency,self::CURRENCIES,true)||!is_int($rate)||$rate<1||$rate>10000000000)
            throw new \InvalidArgumentException('Para birimini ve TL karşılığı için kuru kontrol edin.');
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
        $discount=$input['n11Discount']??['type'=>'none','value'=>0];
        if(!is_array($discount)||!in_array($discount['type']??null,['none','amount','percent','sale_price'],true)||
            !is_int($discount['value']??null)||$discount['value']<0||$discount['value']>100000000000||
            (($discount['type']??'')==='percent'&&($discount['value']<1||$discount['value']>=10000))||
            ($discount['type']!=='none'&&$discount['value']===0))
            throw new \InvalidArgumentException('n11 indirim türünü ve değerini kontrol edin.');
        $discount=['type'=>$discount['type'],'value'=>$discount['type']==='none'?0:$discount['value']];
        $convert=static fn(?int $amount)=>self::lira($amount,$rate);
        $rateDate=$input['rateDate']??null;
        if($rateDate!==null&&(!is_string($rateDate)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$rateDate)))
            throw new \InvalidArgumentException('Kur tarihini kontrol edin.');
        $inputPrices=['purchaseCents'=>$purchase,'criticalPriceCents'=>$critical,'prices'=>$prices,'n11Discount'=>$discount];
        $convertedDiscount=in_array($discount['type'],['amount','sale_price'],true)?['type'=>$discount['type'],'value'=>$convert($discount['value'])]:$discount;
        $marketPrices=array_map($convert,$prices);
        if(($marketPrices['n11']??null)!==null&&$convertedDiscount['type']!=='none')
            N11ListingPublication::discountedPrice($marketPrices['n11'],$convertedDiscount);
        return ['active'=>$input['active'],'productType'=>'standard','quantity'=>$quantity,'vatRate'=>$vat,
            'currency'=>$currency,'rateUnits'=>$rate,'rateDate'=>$rateDate,'purchaseCents'=>$convert($purchase),'criticalPriceCents'=>$convert($critical),
            'providers'=>$providers,'prices'=>$marketPrices,'n11Discount'=>$convertedDiscount,'priceInput'=>$inputPrices];
    }

    public static function requireChannel(?array $profile,string $provider,array $draft):void
    {
        if($profile===null)return;
        if(empty($profile['active'])||!in_array($provider,$profile['providers']??[],true))
            throw new \DomainException('Ürün veya bu pazaryeri için ilan aktarımı kapalı.');
        $price=$draft['priceCents']??0;
        if($provider==='n11'&&($profile['n11Discount']['type']??'none')!=='none')
            $price=N11ListingPublication::discountedPrice($price,$profile['n11Discount']);
        if(isset($profile['criticalPriceCents'])&&$price<$profile['criticalPriceCents'])
            throw new \DomainException('Satış fiyatı ürünün kritik fiyatının altında.');
        if(($profile['quantity']??null)!==($draft['quantity']??null))
            throw new \DomainException('İlk ilan stoğu Genel bölümündeki ortak adetle aynı olmalı.');
    }

    private static function lira(?int $amount,int $rate):?int
    {
        if($amount===null)return null;
        $whole=intdiv($amount,self::RATE_SCALE)*$rate;
        $fraction=intdiv(($amount%self::RATE_SCALE)*$rate+intdiv(self::RATE_SCALE,2),self::RATE_SCALE);
        $converted=$whole+$fraction;
        if(!self::money($converted)||($amount>0&&$converted===0))
            throw new \InvalidArgumentException('Kur çevriminden sonra oluşan TL tutarı izin verilen aralığın dışında.');
        return $converted;
    }

    private static function money(mixed $value):bool
    {
        return $value===null||is_int($value)&&$value>=0&&$value<=100000000000;
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

/** PRI01 replaces pricing only. Refuse complex schedules rather than erase prices we cannot reproduce. */
final class KoctasOfferPricing
{
    public static function csv(array $listing,int $price):string
    {
        $prices=$listing['offer']['all_prices']??null;
        if(!is_array($prices)||count($prices)!==1||$price<1)throw new \DomainException('Koçtaş çoklu fiyat düzeni bu işlemde güvenle korunamıyor.');
        $saved=$prices[0];
        foreach(['channel_code','start_date','end_date','customer_organization_ids','customer_group_ids','context'] as $field)
            if(!empty($saved[$field]))throw new \DomainException('Koçtaş özel kanal veya dönem fiyatı korunmalı; bu ilanda fiyat gönderilmedi.');
        $origin=MarketplacePrice::cents($saved['unit_origin_price']??null);
        $discount=MarketplacePrice::cents($saved['unit_discount_price']??null);
        if(!$origin)throw new \DomainException('Koçtaş temel fiyatı doğrulanamadı.');
        $tiers=$saved['volume_prices']??[];
        if(!is_array($tiers)||count($tiers)>1||($tiers&&(($tiers[0]['quantity_threshold']??null)!==1||MarketplacePrice::cents($tiers[0]['unit_origin_price']??null)!==$origin||MarketplacePrice::cents($tiers[0]['unit_discount_price']??null)!==$discount)))
            throw new \DomainException('Koçtaş kademeli fiyatları korunmalı; bu ilanda fiyat gönderilmedi.');
        $start=$saved['discount_start_date']??'';$end=$saved['discount_end_date']??'';
        foreach([$start,$end] as $date)if($date!==''&&$date!==null&&(!is_string($date)||strtotime($date)===false))throw new \DomainException('Koçtaş kampanya tarihleri doğrulanamadı.');
        $active=$discount!==null&&(!$start||strtotime($start)<=time())&&(!$end||strtotime($end)>=time());
        if($active)$discount=$price;else $origin=$price;
        if($discount!==null&&$discount>$origin)throw new \DomainException('Koçtaş kampanya fiyatı temel fiyatı aşamaz.');
        return self::rows([['offer-sku','price','discount-price','discount-start-date','discount-end-date'],
            [$listing['merchantSku'],self::money($origin),$discount===null?'':self::money($discount),$start??'',$end??'']]);
    }
    public static function rows(array $rows):string
    {
        $stream=fopen('php://temp','w+');
        try{foreach($rows as $row)fputcsv($stream,$row,';','"','',"\r\n");rewind($stream);return stream_get_contents($stream);}
        finally{fclose($stream);}
    }
    private static function money(int $cents):string{return intdiv($cents,100).'.'.str_pad((string)($cents%100),2,'0',STR_PAD_LEFT);}
}

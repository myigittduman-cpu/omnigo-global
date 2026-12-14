<?php
declare(strict_types=1);
namespace Omnigo;

/** Indicative TCMB selling rate per single currency unit. The operator chooses whether to use it. */
final class InventoryExchangeRate
{
    private const SOURCE='https://www.tcmb.gov.tr/kurlar/today.xml';

    public function read(string $currency):array
    {
        try{$xml=(new InventoryImageHttp())->get(self::SOURCE,time()+10,131072,static fn($url)=>$url===self::SOURCE);}
        catch(SyncFailure){throw new \DomainException('TCMB kuru okunamadı. Kur alanına kullanacağınız değeri girebilirsiniz.');}
        return self::parse($xml,$currency);
    }

    public static function parse(string $xml,string $currency):array
    {
        if(!preg_match('/^[A-Z]{3}$/D',$currency)||strlen($xml)>131072||preg_match('/<!DOCTYPE|<!ENTITY/i',$xml))
            throw new \InvalidArgumentException('Döviz kuru isteğini kontrol edin.');
        $doc=new \DOMDocument();
        if(!@$doc->loadXML($xml,LIBXML_NONET)||$doc->documentElement?->nodeName!=='Tarih_Date')
            throw new \DomainException('TCMB kur belgesi doğrulanamadı.');
        $timezone=new \DateTimeZone('Europe/Istanbul');
        $date=$doc->documentElement->getAttribute('Tarih');
        $published=\DateTimeImmutable::createFromFormat('!d.m.Y',$date,$timezone);
        $today=new \DateTimeImmutable('today',$timezone);
        if(!$published||$published->format('d.m.Y')!==$date||$published>$today||$published<$today->modify('-10 days'))
            throw new \DomainException('TCMB yayın tarihi doğrulanamadı. Kullanacağınız kuru girin.');
        $xpath=new \DOMXPath($doc);
        $rows=$xpath->query('/Tarih_Date/Currency[@CurrencyCode="'.$currency.'"]');
        $row=$rows->length===1?$rows->item(0):null;
        $rate=$row===null?'':$xpath->evaluate('normalize-space(ForexSelling)',$row);
        $unit=$row===null?'':$xpath->evaluate('normalize-space(Unit)',$row);
        if(!preg_match('/^\d{1,7}(?:\.\d{1,8})?$/D',$rate)||!ctype_digit($unit)||(int)$unit<1||strlen($unit)>5)
            throw new \DomainException('TCMB bu para birimi için döviz satış kuru yayımlamıyor. Kullanacağınız kuru girin.');
        $units=(int)round((float)$rate/(int)$unit*1000000);
        if($units<1||$units>10000000000)throw new \DomainException('TCMB döviz satış kuru doğrulanamadı.');
        return ['currency'=>$currency,'date'=>$published->format('Y-m-d'),'rateUnits'=>$units];
    }
}

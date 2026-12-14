<?php
declare(strict_types=1);
namespace Omnigo;

final class InventoryManualDetails
{
    public static function normalize(mixed $input):array
    {
        if(!is_array($input))throw new \InvalidArgumentException('Ürün ayrıntılarını kontrol edin.');
        $fields=['gtin'=>14,'mpn'=>180,'invoiceTitle'=>500,'subtitle'=>500,'origin'=>2,'desi'=>12,'weightKg'=>12,'widthCm'=>12,'heightCm'=>12,'depthCm'=>12,'secondarySubtitle'=>500,'secondaryShippingPrice'=>18,'expiry'=>10,'packageCount'=>4,'packageType'=>80,'rackNumber'=>80,'hsCode'=>12];
        $result=[];
        foreach($fields as $name=>$limit){
            $value=$input[$name]??'';
            if(!is_string($value)||!mb_check_encoding($value,'UTF-8')||mb_strlen($value)>$limit||preg_match('/[\x00-\x1F]/',$value))
                throw new \InvalidArgumentException('Ürün ayrıntılarını kontrol edin.');
            $value=trim($value);
            if($value==='')continue;
            if($name==='gtin'&&!InventoryCatalog::validGtin($value))throw new \InvalidArgumentException('GTIN doğrulanamadı.');
            if($name==='origin'&&!preg_match('/^[a-z]{2}$/iD',$value))throw new \InvalidArgumentException('Menşe için iki harfli ülke kodu girin.');
            if(in_array($name,['desi','weightKg','widthCm','heightCm','depthCm'],true)&&!preg_match('/^\d{1,7}(?:[.,]\d{1,3})?$/D',$value))
                throw new \InvalidArgumentException('Ölçü ve ağırlığı en fazla üç ondalık basamakla girin.');
            if($name==='expiry'){
                $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$value);
                if(!$date||$date->format('Y-m-d')!==$value)throw new \InvalidArgumentException('Son kullanma tarihini kontrol edin.');
            }
            if($name==='packageCount'&&(!ctype_digit($value)||(int)$value<1||(int)$value>1000))
                throw new \InvalidArgumentException('Kargo paket adedini kontrol edin.');
            if($name==='hsCode'&&!preg_match('/^\d{6,12}$/D',$value))
                throw new \InvalidArgumentException('GTİP 6 ile 12 arasında rakamdan oluşmalıdır.');
            if($name==='secondaryShippingPrice'&&!preg_match('/^-?\d{1,12}(?:[,.]\d{1,2})?$/D',$value))
                throw new \InvalidArgumentException('İkinci ürün kargo fiyatını kontrol edin.');
            $result[$name]=$name==='origin'?strtoupper($value):$value;
        }
        return $result;
    }
}

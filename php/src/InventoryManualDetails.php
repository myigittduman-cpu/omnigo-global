<?php
declare(strict_types=1);
namespace Omnigo;

final class InventoryManualDetails
{
    public static function normalize(mixed $input):array
    {
        if(!is_array($input))throw new \InvalidArgumentException('Ürün ayrıntılarını kontrol edin.');
        $fields=['gtin'=>14,'mpn'=>180,'invoiceTitle'=>500,'subtitle'=>500,'origin'=>2,'desi'=>12,'weightKg'=>12,'widthCm'=>12,'heightCm'=>12,'depthCm'=>12];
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
            $result[$name]=$name==='origin'?strtoupper($value):$value;
        }
        return $result;
    }
}

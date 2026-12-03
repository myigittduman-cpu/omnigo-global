<?php
declare(strict_types=1);
namespace Omnigo;

final class InventorySupplierFeed
{
    public const MAX_BYTES=2097152;

    public static function mapping(array $input):array
    {
        $mapping=[];
        foreach(['record','sku','barcode','quantity','price'] as $field){
            $value=$input[$field]??'';
            if(!is_string($value)||($value===''?in_array($field,['record','sku'],true):!preg_match('/^[A-Za-z_][A-Za-z0-9_.-]{0,59}$/D',$value)))
                throw new \InvalidArgumentException('XML alan eşleştirmesini kontrol edin.');
            $mapping[$field]=$value;
        }
        return $mapping;
    }

    public static function parse(string $source,array $input):array
    {
        $mapping=self::mapping($input);
        if($source===''||strlen($source)>self::MAX_BYTES||str_contains($source,"\0")||preg_match('/<!\s*(?:DOCTYPE|ENTITY)/i',$source))
            throw new \DomainException('XML boyutu veya belge biçimi desteklenmiyor.');
        $doc=new \DOMDocument();$previous=libxml_use_internal_errors(true);
        try{$valid=$doc->loadXML($source,LIBXML_NONET|LIBXML_COMPACT);}
        finally{libxml_clear_errors();libxml_use_internal_errors($previous);}
        if(!$valid||$doc->doctype)throw new \DomainException('XML belge biçimi geçersiz.');
        $elements=$doc->getElementsByTagNameNS('*',$mapping['record']);
        if(!$elements->length)throw new \DomainException('XML ürün etiketi bulunamadı.');
        if($elements->length>5000)throw new \DomainException('XML test örneği 5.000 satırı aşıyor.');
        $rows=[];$counts=[];$skuPresent=false;
        $mapped=array_fill_keys(array_filter(array_slice($mapping,1)),true);
        foreach($elements as $element){
            $fields=[];$conflict=false;
            foreach($element->childNodes as $child){
                if(!$child instanceof \DOMElement||!isset($mapped[$child->localName]))continue;
                $value=trim($child->textContent);
                if(isset($fields[$child->localName])&&$fields[$child->localName]!==$value)$conflict=true;
                $fields[$child->localName]??=$value;
            }
            $skuPresent=$skuPresent||isset($fields[$mapping['sku']]);
            $sku=$fields[$mapping['sku']]??'';$barcode=$fields[$mapping['barcode']]??'';
            $quantity=$fields[$mapping['quantity']]??'';$price=$fields[$mapping['price']]??'';
            $code=InventoryLiveSkuIdentity::normalize($sku);
            if($code!=='')$counts[$code]=($counts[$code]??0)+1;
            $validQuantity=$quantity===''||preg_match('/^[0-9]{1,9}$/D',$quantity);
            $validPrice=$price===''||preg_match('/^[0-9]{1,8}(?:[.,][0-9]{1,2})?$/D',$price);
            $cents=null;
            if($price!==''&&$validPrice){
                [$whole,$part]=array_pad(preg_split('/[.,]/',$price),2,'');
                $cents=(int)$whole*100+(int)str_pad($part,2,'0');
            }
            $rows[]=[
                'sku'=>mb_substr($sku,0,180,'UTF-8'),'barcode'=>mb_substr($barcode,0,32,'UTF-8'),
                'quantity'=>$quantity!==''&&$validQuantity?(int)$quantity:null,'priceCents'=>$cents,
                'code'=>$code,'state'=>$conflict||mb_strlen($sku,'UTF-8')>180||mb_strlen($barcode,'UTF-8')>32||!$validQuantity||!$validPrice?'invalid_fields':null
            ];
        }
        if(!$skuPresent)throw new \DomainException('XML stok kodu etiketi bulunamadı.');
        foreach($rows as &$row){
            if($row['code']!==''&&$counts[$row['code']]>1)$row['state']='duplicate_sku';
            unset($row['code']);
        }unset($row);
        return $rows;
    }
}

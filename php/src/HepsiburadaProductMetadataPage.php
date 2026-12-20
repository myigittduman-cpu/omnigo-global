<?php
declare(strict_types=1);
namespace Omnigo;

final class HepsiburadaProductMetadataPage
{
    public static function normalize(array $data,int $page):array
    {
        if(($data['success']??false)!==true||!is_array($data['data']??null)||!array_is_list($data['data'])||count($data['data'])>1000||(int)($data['number']??$page)!==$page)throw new \DomainException('Ürün bilgisi sayfası doğrulanamadı.');
        $items=[];
        foreach($data['data'] as $row){
            $title=self::text($row['productName']??'',500);$sku=self::text($row['merchantSku']??'',180);$hbSku=self::text($row['hbSku']??'',180);
            if($title===''||($sku===''&&$hbSku===''))continue;
            $content=InventoryListingContent::fromSource($row);
            $images=$content['images']??[];
            foreach($row['baseAttributes']??[] as $attribute)if(preg_match('/^Image[1-9][0-9]*$/D',(string)($attribute['name']??''))&&InventoryImageCandidates::valid($attribute['value']??null))$images[]=$attribute['value'];
            foreach($row['baseAttributes']??[] as $attribute){
                if(in_array($attribute['name']??null,['ProductDescription','Description','UrunAciklamasi'],true)
                    &&is_string($attribute['value']??null))$content['description']=InventoryListingContent::plainText($attribute['value'],16000);
            }
            if($images)$content['images']=array_values(array_unique($images));
            $images=array_slice($content['images']??[],0,5);
            $items[]=['sku'=>$sku,'hbSku'=>$hbSku,'title'=>$title,'barcode'=>self::text($row['barcode']??'',32),'brand'=>self::text($row['brand']??'',180),'images'=>$images,'content'=>$content,'publication'=>self::publicationFields($row)];
        }
        if(isset($data['last'])&&is_bool($data['last']))$next=!$data['last'];
        elseif(isset($data['totalPages'])&&is_numeric($data['totalPages']))$next=$page+1<(int)$data['totalPages'];
        else throw new \DomainException('Ürün bilgisi sayfalaması doğrulanamadı.');
        if($next&&!$data['data'])throw new \DomainException('Ürün bilgisi sayfası boş; kontrol yeniden denenecek.');
        return ['items'=>$items,'next'=>$next,'fingerprint'=>hash('sha256',json_encode(array_map(fn($i)=>[$i['sku'],$i['hbSku']],$items),JSON_THROW_ON_ERROR))];
    }
    private static function publicationFields(array $row):array
    {
        $observed=[];
        foreach(['baseAttributes','attributes'] as $group){
            $attributes=$row[$group]??[];
            if(!is_array($attributes))continue;
            foreach($attributes as $key=>$attribute){
                $name=is_array($attribute)?($attribute['name']??$key):$key;
                $value=is_array($attribute)?($attribute['value']??null):$attribute;
                if(in_array($name,['GarantiSuresi','kg'],true)&&is_scalar($value))$observed[$name][]=(string)$value;
            }
        }
        $options=[];
        $warranty=array_unique($observed['GarantiSuresi']??[]);
        if(count($warranty)===1&&preg_match('/^\d{1,3}$/D',reset($warranty))&&(int)reset($warranty)<=240)
            $options['warranty']=(int)reset($warranty);
        $weight=array_unique(array_map(static fn(string $value)=>str_replace(',','.',trim($value)),$observed['kg']??[]));
        if(count($weight)===1&&preg_match('/^\d{1,3}(?:\.\d{1,2})?$/D',reset($weight))&&(float)reset($weight)>0&&(float)reset($weight)<=300)
            $options['weight']=(float)reset($weight);
        return $options;
    }

    private static function text(mixed $value,int $limit):string{return is_string($value)&&mb_strlen(trim($value))<=$limit?trim($value):'';}
}

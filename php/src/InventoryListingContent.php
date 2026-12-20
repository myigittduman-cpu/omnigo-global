<?php
declare(strict_types=1);
namespace Omnigo;

/** Published listing content. Omitted fields are not evidence that the seller removed them. */
final class InventoryListingContent
{
    public static function fromSource(array $row): array
    {
        $result=[];
        foreach(['description','productDescription','product_description','longDescription','aciklama','urunAciklamasi'] as $key){
            if(!is_string($row[$key]??null))continue;
            $result['description']=self::plainText($row[$key],16000);
            break;
        }
        $category=$row['categoryName']??$row['category_name']??$row['category']['name']??null;
        $categoryId=$row['categoryId']??$row['category_id']??$row['category']['id']??null;
        if(is_string($category))$result['category']=self::plainText($category,250);
        if(is_int($categoryId)||is_string($categoryId))$result['categoryId']=self::plainText((string)$categoryId,80);
        $attributes=$row['attributes']??$row['productAttributes']??null;
        if(is_array($attributes)){
            $values=[];
            foreach(array_slice($attributes,0,100,true) as $key=>$attribute){
                $name=is_array($attribute)?($attribute['name']??$attribute['attributeName']??$attribute['attributeId']??$key):$key;
                $value=is_array($attribute)?($attribute['value']??$attribute['attributeValue']??$attribute['attributeValueId']??null):$attribute;
                if((is_string($name)||is_int($name))&&is_scalar($value)){
                    $label=self::plainText((string)$name,180);
                    if($label!=='')$values[$label]=self::plainText(is_bool($value)?($value?'Evet':'Hayır'):(string)$value,500);
                }
            }
            if($attributes===[]||$values){
                ksort($values,SORT_NATURAL);
                $result['attributes']=$values;
            }
        }
        foreach(InventoryImageCandidates::FIELDS as $key){
            if(!isset($row[$key])||(!is_array($row[$key])&&!is_string($row[$key])))continue;
            $images=InventoryImageCandidates::extract($row,limit:null);
            if($images||$row[$key]===[]||$row[$key]==='')$result['images']=$images;
            break;
        }
        return $result;
    }

    public static function plainText(string $value,int $limit): string
    {
        $value=mb_substr($value,0,$limit*5);
        $value=preg_replace('~<(script|style)\\b[^>]*>.*?</\\1\\s*>~is','',$value)??'';
        $value=preg_replace('~<br\\s*/?>|</(?:p|li|div|tr|h[1-6])\\s*>~i',"\n",$value)??'';
        return mb_substr(trim(html_entity_decode(strip_tags($value),ENT_QUOTES|ENT_HTML5,'UTF-8')),0,$limit);
    }
}

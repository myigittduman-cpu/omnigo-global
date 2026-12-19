<?php
declare(strict_types=1);
namespace Omnigo;

/** Sort complete filtered results before pagination; live source names cannot move the default order. */
final class InventorySort
{
    public static function name(string $value):string
    {
        if(!in_array($value,['stable','sku','name_asc','name_desc','category'],true))throw new \InvalidArgumentException('Ürün sıralamasını kontrol edin.');
        return $value;
    }
    public static function order(string $value,bool $positions=false):string
    {
        $stable="CASE WHEN TRIM(p.sku)='' THEN 1 ELSE 0 END,p.sku,p.product_key";
        return match(self::name($value)){
            'stable'=>$positions?'CASE WHEN o.position_no IS NULL THEN 1 ELSE 0 END,o.position_no,'.$stable:$stable,
            'name_asc'=>'p.title ASC,'.$stable,
            'name_desc'=>'p.title DESC,'.$stable,
            'category'=>'('.InventoryProductCategory::expression().'),'.$stable,
            default=>$stable
        };
    }

    public static function fileCenterPriority(Database $db,array $coverage):array
    {
        $checks=[];$params=[];
        foreach($coverage as $market){
            if(!$market['ready']||$market['name']==='Shopify')continue;
            $checks[]='(l.provider=? AND l.observed_at>=?)';
            array_push($params,$market['name'],gmdate('Y-m-d\TH:i:s',strtotime($market['since'])));
        }
        if(!$checks)return ['',[]];

        $type=$db->mysql()?"JSON_TYPE(JSON_EXTRACT(l.evidence,'$.saleActive'))":"JSON_TYPE(l.evidence,'$.saleActive')";
        $integer=$db->mysql()?'INTEGER':'integer';
        $active="CASE WHEN JSON_VALID(l.evidence) AND l.source_quantity>0 THEN
            $type='$integer' AND JSON_EXTRACT(l.evidence,'$.saleActive')=1 ELSE 0 END";
        // Rank all matches before LIMIT and keep the chosen sort within each group.
        $exists="EXISTS (SELECT 1 FROM inventory_listings l WHERE l.company_id=p.company_id AND l.product_key=p.product_key
            AND l.remote_id NOT LIKE 'order-sku:%' AND TRIM(l.sku)<>'' AND (".implode(' OR ',$checks).") AND ($active))";
        return ["$exists DESC,",$params];
    }
}

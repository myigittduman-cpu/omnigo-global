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

    public static function fileCenterAvailable(Database $db,int $company,array $coverage):array
    {
        $checks=[];$params=[];$pazarama=false;
        foreach($coverage as $market){
            if(!$market['ready']||$market['name']==='Shopify')continue;
            if($market['name']==='Pazarama'&&strtotime($market['checkedAt']??'')>=time()-1800)$pazarama=true;
            $checks[]='(l.provider=? AND l.observed_at>=?)';
            array_push($params,$market['name'],gmdate('Y-m-d\TH:i:s',strtotime($market['since'])));
        }
        if(!$checks)return ['1=0',[]];

        $type=$db->mysql()?"JSON_TYPE(JSON_EXTRACT(l.evidence,'$.saleActive'))":"JSON_TYPE(l.evidence,'$.saleActive')";
        $integer=$db->mysql()?'INTEGER':'integer';
        $sale="($type='$integer' AND JSON_EXTRACT(l.evidence,'$.saleActive')=1)";
        $sale.=$db->mysql()?" OR ($type='BOOLEAN' AND JSON_UNQUOTE(JSON_EXTRACT(l.evidence,'$.saleActive'))='true')":" OR $type='true'";
        // Mirror the verified Pazarama fallback in InventorySourceStock. Explicit closure wins.
        if($pazarama){
            $now=time();
            $proof=(new IntegrationImportCatalogSummary($db))->sources($company,['pazarama'],$now)['pazarama'];
            if($proof['state']==='verified'){
                $checked="JSON_EXTRACT(l.evidence,'$.pazaramaSaleCheckedAt')";
                $identity="JSON_EXTRACT(l.evidence,'$.identityVerified')";
                $verified=$db->mysql()?"JSON_TYPE($identity)='BOOLEAN' AND JSON_UNQUOTE($identity)='true'":"JSON_TYPE(l.evidence,'$.identityVerified')='true'";
                if($db->mysql())$checked="JSON_UNQUOTE($checked)";
                $sale.=" OR (l.provider='Pazarama' AND ($type IS NULL OR LOWER($type)='null')
                    AND $verified AND l.observed_at BETWEEN ? AND ? AND $checked BETWEEN ? AND l.observed_at)";
                array_push($params,gmdate('Y-m-d\TH:i:s',$now-1800),gmdate('c',$now+300),gmdate('Y-m-d\TH:i:s',$proof['startedAt']));
            }
        }
        // Both conditions must hold on one current seller offer, before counting and paging.
        $saleState="JSON_EXTRACT(l.evidence,'$.saleState')";
        if($db->mysql())$saleState="JSON_UNQUOTE($saleState)";
        $active="CASE WHEN JSON_VALID(l.evidence) AND l.source_quantity>0 THEN COALESCE($saleState,'')<>'depleted' AND ($sale) ELSE 0 END";
        // Build the tenant's set once instead of rescanning listings for each candidate card.
        $exists="p.product_key IN (SELECT l.product_key FROM inventory_listings l WHERE l.company_id=?
            AND l.remote_id NOT LIKE 'order-sku:%' AND ".InventorySourceStock::fileCenterOfferSql($db)."
            AND (".implode(' OR ',$checks).") AND ($active))";
        return [$exists,[$company,gmdate('Y-m-d\TH:i:s',time()+301),...$params]];
    }
}

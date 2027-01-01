<?php
declare(strict_types=1);
namespace Omnigo;

/** Match detailed Shopify returns to fully refunded sales in the same store. */
final class ShopifyReturnEvidence
{
    /** @return array<string,array{string,int}> Confirmed order IDs with source date and amount in cents. */
    public static function confirmed(Database $db,int $company):array
    {
        try{
            return self::read($db,$company);
        }catch(\Throwable $error){
            error_log('Shopify return evidence unavailable ('.get_class($error).')');
            return [];
        }
    }

    private static function read(Database $db,int $company):array
    {
        $snapshot=DirectMarketplaceHealth::requestSnapshot($db,$company,'shopify');
        if(($snapshot['returnDetails']??false)!==true||empty($snapshot['items']))return [];
        $through=strtotime($snapshot['through']??'');
        if(!$through)return [];
        $key=DirectMarketplaceSyncAdapter::stateKey($company,'shopify','orders');
        $saved=$db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',[$key]);
        $state=json_decode($saved['preference_value']??'{}',true,64,JSON_THROW_ON_ERROR);
        $version=(new DirectMarketplaceStore($db))->version($company,'shopify');
        if(!$version||($state['connectionVersion']??null)!==$version||!is_int($state['lastThrough']??null))return [];
        $claims=[];
        foreach($snapshot['items'] as $item){
            $name=$item['orderNumber']??null;
            if(is_string($name)&&$name!=='')$claims[$name][]=$item;
        }
        if(!$claims)return [];
        // Scan once per request. Duplicate display numbers cannot identify a financial order.
        $nameSql="JSON_EXTRACT(payload,'$.orderNumbers[0]')";
        if($db->mysql())$nameSql="JSON_UNQUOTE($nameSql)";
        $rows=$db->run("SELECT external_id,$nameSql AS order_name,
            CASE WHEN JSON_EXTRACT(payload,'$.shopifySale.returnCents')>0 THEN payload END AS refunded
            FROM recent_orders WHERE company_id=? AND provider='shopify'",[$company]);
        $seen=$result=[];
        foreach($rows as $row){
            $name=$row['order_name'];
            if(!isset($claims[$name]))continue;
            if(isset($seen[$name])){
                unset($result[$seen[$name]]);
                continue;
            }
            $id=$seen[$name]=$row['external_id'];
            if(empty($row['refunded']))continue;
            $order=json_decode($row['refunded'],true,64,JSON_THROW_ON_ERROR);
            $sale=$order['shopifySale']??[];
            $gross=$sale['grossCents']??null;
            $at=$order['createdAt']??'';
            $orderedAt=is_string($at)?strtotime($at):false;
            if(($order['externalId']??null)!==$id||($order['orderNumbers']??null)!==[$name]
                ||($order['shopifyTest']??null)!==false||($order['orders']??null)!==1
                ||in_array($order['state']??null,[null,'CANCELLED','CANCELED'],true)
                ||!is_int($gross)||$gross<1||($sale['returnCents']??null)!==$gross||($sale['cancelCents']??null)!==0
                ||!$orderedAt||$orderedAt>$state['lastThrough']||SalesCalendar::day($at)<SalesPolicy::START)continue;
            if(self::coversOrder($claims[$name],$order['products']??[],$orderedAt,$through))
                $result[$id]=[$at,$gross];
        }
        return $result;
    }

    /** ReturnLineItem IDs differ from order LineItem IDs. Require a unique, complete SKU match. */
    private static function coversOrder(array $claims,array $products,int $orderedAt,int $through):bool
    {
        if(!$products||count($claims)!==count($products))return false;
        $expected=$sold=$seen=[];
        foreach($products as $line){
            $sku=$line['sku']??null;
            $quantity=$line['quantity']??null;
            $id=$line['lineId']??null;
            if(!is_string($id)||$id===''||isset($sold[$id])||!is_string($sku)||trim($sku)===''
                ||isset($expected[$sku])||!is_int($quantity)||$quantity<=0)return false;
            $expected[$sku]=$quantity;
            $sold[$id]=true;
        }
        foreach($claims as $claim){
            $line=$claim['lineId']??null;
            $skus=$claim['skus']??[];
            $created=strtotime($claim['createdAt']??'');
            $updated=strtotime($claim['updatedAt']??'');
            if(($claim['kind']??null)!=='return'||($claim['status']??null)!=='CLOSED'
                ||!is_string($line)||$line===''||isset($seen[$line])||!is_string($claim['id']??null)
                ||!str_ends_with($claim['id'],':'.$line)||strlen($claim['id'])<=strlen($line)+1
                ||!$created||$created<$orderedAt||!$updated||$updated<$created||$updated>$through
                ||!is_array($skus)||count($skus)!==1||!is_string($skus[0]??null)
                ||!isset($expected[$skus[0]])||$expected[$skus[0]]!==($claim['quantity']??null))return false;
            $seen[$line]=true;
            unset($expected[$skus[0]]);
        }
        return !$expected;
    }
}

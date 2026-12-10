<?php
declare(strict_types=1);
namespace Omnigo;

final class ShopifySales
{
    public static function state(Database $db,int $company):array
    {
        $key=DirectMarketplaceSyncAdapter::stateKey($company,'shopify','orders');
        $row=$db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',[$key]);
        $state=json_decode($row['preference_value']??'{}',true,64,JSON_THROW_ON_ERROR);
        if(!isset($state['salesFrom'],$state['lastThrough']))return [];
        return ['startDate'=>gmdate('c',$state['salesFrom']),'watermark'=>gmdate('c',$state['lastThrough'])];
    }

    public static function rows(Database $db,int $company,string $start,string $end):\Generator
    {
        $date=$db->mysql()?"JSON_UNQUOTE(JSON_EXTRACT(payload,'$.createdAt'))":"JSON_EXTRACT(payload,'$.createdAt')";
        $rows=$db->run("SELECT payload FROM recent_orders WHERE company_id=? AND provider='shopify' AND SUBSTR($date,1,10) BETWEEN ? AND ?",[$company,$start,$end]);
        foreach($rows as $row){
            $order=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
            if(($order['shopifyTest']??null)!==false||!isset($order['shopifySale']))continue;
            // Receipts include shipping and discounts; keep order totals separate from product prices.
            $sale=$order['shopifySale']+array_intersect_key($order,array_flip(['externalId','createdAt','orders','state']));
            yield ['payload'=>json_encode($sale,JSON_THROW_ON_ERROR)];
        }
    }
}

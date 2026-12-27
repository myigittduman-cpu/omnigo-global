<?php
declare(strict_types=1);
namespace Omnigo;

/** Delivery only. Never change catalogue reads, stock balances or historical inbox rows. */
final class StockNotificationScope
{
    private const VIZYONA_COMPANY_ID=1;
    private const MOVEMENTS=['inventory_low','inventory_restocked','inventory_restock_delayed','inventory_adjusted','inventory_review'];
    private static ?\WeakMap $owners=null;

    public static function muted(Database $db,int $company):bool
    {
        if($company!==self::VIZYONA_COMPANY_ID)return false;
        self::$owners??=new \WeakMap();
        if(isset(self::$owners[$db]))return self::$owners[$db];
        $store=$db->one('SELECT name FROM companies WHERE id=?',[$company]);
        return self::$owners[$db]=$store!==null&&CustomerPermissions::usesEntegra($db,$company,$store['name']);
    }

    public static function movement(array $detail):bool
    {
        return isset($detail['saleStock'])||array_intersect($detail['events']??[],self::MOVEMENTS)!==[];
    }

    /** Retain independent changes (price, restriction, manual sale status) in mixed observations. */
    public static function withoutStock(array $change):array
    {
        $excluded=['Stok adedi','Stok gönderimi'];
        if(in_array($change['saleReason']??null,['zero','positive','depleted','resumed'],true)){
            $excluded[]='Satış durumu';
            unset($change['saleTransition'],$change['saleReason']);
        }
        $change['fields']=array_values(array_diff($change['fields']??[],$excluded));
        unset($change['beforeQuantity'],$change['afterQuantity'],$change['stockEvidence'],$change['saleActive']);
        return $change;
    }

    public static function skipDelivery(Database $db,array $event):bool
    {
        $company=(int)($event['company_id']??0);
        if(($event['event_type']??null)!=='operation'||!self::muted($db,$company))return false;
        $detail=json_decode($event['payload']??'{}',true,32,JSON_THROW_ON_ERROR);
        if(self::movement($detail))return true;
        $change=$detail['marketplaceChange']??[];
        return ($change['status']??null)==='changed'&& !empty($change['fields'])&&!self::withoutStock($change)['fields'];
    }
}

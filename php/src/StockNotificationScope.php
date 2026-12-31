<?php
declare(strict_types=1);
namespace Omnigo;

/** Presentation and delivery only. Never modify source events or historical inbox rows. */
final class StockNotificationScope
{
    private const VIZYONA_COMPANY_ID=1;
    private const MOVEMENTS=['inventory_low','inventory_restocked','inventory_restock_delayed','inventory_adjusted','inventory_review'];
    private static ?\WeakMap $owners=null;

    /** Inventory outboxes use ISO UTC timestamps. Filter before LIMIT, without consuming archived rows. */
    public static function currentOutbox(?int $cutoff):string
    {
        if($cutoff===null)return '1=1';
        if($cutoff===0)return '1=0';
        $from=gmdate('Y-m-d\TH:i:s',$cutoff);
        return "e.created>='$from' AND NOT EXISTS (SELECT 1 FROM inventory_removed_products r
            WHERE r.company_id=e.company_id AND r.product_key=e.product_key)";
    }

    /** Keep real order events independent of stock-only marketplace observations. */
    public static function currentInbox(Database $db,int $company,?int $cutoff,string $type,string $payload):string
    {
        if($cutoff===null)return '1=1';
        $stock=NotificationCategory::predicate($type,'stocks',$payload);
        $stock="($stock OR ($type='operation' AND $payload LIKE '%\"saleStock\":%'))";
        if($cutoff===0)return "NOT $stock";
        $created=str_contains($payload,'.')?explode('.',$payload)[0].'.created':'created';
        $from=gmdate('Y-m-d\TH:i:s',$cutoff);
        $key="COALESCE(JSON_EXTRACT($payload,'$.productKey'),JSON_EXTRACT($payload,'$.saleStock.productKey'),
            JSON_EXTRACT($payload,'$.marketplaceChange.productKey'))";
        if($db->mysql())$key="JSON_UNQUOTE($key)";
        return "(NOT $stock OR ($created>='$from' AND NOT EXISTS (SELECT 1 FROM inventory_removed_products r
            WHERE r.company_id=$company AND r.product_key=$key)))";
    }

    public static function currentNotice(Database $db,int $company,?int $cutoff,array $event,array $detail):bool
    {
        if($cutoff===null||($event['event_type']??null)!=='operation')return true;
        if(!isset($detail['saleStock'])&&NotificationCategory::forEvent('operation',$detail)!=='stocks')return true;
        if($cutoff===0||($event['created']??'')<gmdate('Y-m-d\TH:i:s',$cutoff))return false;
        $key=$detail['productKey']??$detail['saleStock']['productKey']??$detail['marketplaceChange']['productKey']??null;
        return !is_string($key)||!(new InventoryVisibility($db))->removed($company,$key);
    }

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

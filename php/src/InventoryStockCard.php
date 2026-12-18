<?php
declare(strict_types=1);
namespace Omnigo;

/** Keep historical product references while reading the current SKU card. */
final class InventoryStockCard
{
    public static function productKeySql(Database $db,string $alias,string $column='product_key',bool $includeOrderMatches=true):string
    {
        $key=$alias.'.'.$column;
        $path=$db->mysql()?"CONCAT('$.inventoryStockCodeIdentity.members.\"', $key, '\"')"
            :"('$.inventoryStockCodeIdentity.members.\"' || $key || '\"')";
        $value="JSON_EXTRACT(cp.payload,$path)";
        if($db->mysql())$value="JSON_UNQUOTE($value)";
        if($includeOrderMatches){
            $orderAlias=str_replace('.members.', '.orderMembers.', $value);
            $value="COALESCE($value,$orderAlias)";
        }
        return "COALESCE((SELECT $value FROM company_profiles cp WHERE cp.company_id=$alias.company_id),$key)";
    }

    public static function primaryProductSql(Database $db):string
    {
        return 'p.product_key='.self::productKeySql($db,'p');
    }

    /** Decode the store's mapping once for scans over many stock cards. */
    public static function primaryProductFilter(Database $db,array $profile):array
    {
        $identity=$profile[InventoryLiveSkuIdentity::POLICY]??[];
        $members=$identity['members']??[];
        $orderMembers=$identity['orderMembers']??[];
        if(!is_array($members)||!is_array($orderMembers))return [self::primaryProductSql($db),[]];
        $aliases=$members+$orderMembers;
        // Preserve SQL JSON semantics for older, noncanonical mappings.
        $excluded=[];
        foreach($aliases as $key=>$target){
            if(!is_string($key)||!is_string($target)||!preg_match('/^[a-f0-9]{64}$/D',$key)||!preg_match('/^[a-f0-9]{64}$/D',$target))
                return [self::primaryProductSql($db),[]];
            if($key!==$target)$excluded[]=$key;
        }
        if(!$excluded)return ['1=1',[]];
        if(count($excluded)>800)return [self::primaryProductSql($db),[]];
        $column=$db->mysql()?'BINARY p.product_key':'p.product_key';
        return [$column.' NOT IN ('.implode(',',array_fill(0,count($excluded),'?')).')',$excluded];
    }

    public static function primaryKey(Database $db,int $company,string $key):string
    {
        $row=$db->one('SELECT '.self::productKeySql($db,'p').' AS card_key FROM inventory_products p WHERE p.company_id=? AND p.product_key=?',[$company,$key]);
        return $row['card_key']??$key;
    }

    public static function providers(array $snapshots): array
    {
        $providers=array_unique(array_column($snapshots,'provider'));
        return array_values(array_intersect(InventoryCatalogPage::LABELS,$providers));
    }
}

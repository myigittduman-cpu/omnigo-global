<?php
declare(strict_types=1);
namespace Omnigo;

/** Stores whose marketplace stock and listings are managed through Omnigo. */
final class InventoryWorkflow
{
    private const STORES=['FIESTA ANKASTRE','TERZİOĞLU SHOP'];

    /** @return list<int> */
    public static function companies(Database $db): array
    {
        $matches=[];
        foreach($db->all('SELECT id,name FROM companies WHERE name IN (?,?) ORDER BY id',self::STORES) as $row){
            if(in_array($row['name'],self::STORES,true))$matches[$row['name']][]=(int)$row['id'];
        }
        return array_values(array_map(static fn(array $ids):int=>$ids[0],
            array_filter($matches,static fn(array $ids):bool=>count($ids)===1)));
    }

    public static function enabled(Database $db,int $company): bool
    {
        return in_array($company,self::companies($db),true);
    }
}

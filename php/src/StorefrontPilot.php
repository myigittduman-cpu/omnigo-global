<?php
declare(strict_types=1);
namespace Omnigo;

/** Pilot, bağlantı ve kullanıcı ayarlarından bağımsızdır. */
final class StorefrontPilot
{
    public static function available(Database $db,int $company):bool
    {
        $matches=array_values(array_filter($db->all('SELECT id,name FROM companies'),static fn($row)=>
            mb_strtoupper(strtr(trim($row['name']),['İ'=>'I','ı'=>'I','i'=>'I']),'UTF-8')==='TERZIOĞLU SHOP'));
        return count($matches)===1&&(int)$matches[0]['id']===$company&&StorefrontSchema::ready($db);
    }
    public static function require(Database $db,array $user,int $company):void
    {
        Security::admin($user);
        if(!self::available($db,$company))Http::fail(404,'E-Ticaret Sitesi pilotu bu mağazada açık değil.');
    }
}

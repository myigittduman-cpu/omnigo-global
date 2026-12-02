<?php
declare(strict_types=1);
namespace Omnigo;

final class WebsiteAccess
{
    public static function available(Database $db,int $company):bool
    {
        if(in_array($company,[1,4],true)||!WebsiteSchema::ready($db))return false;
        return (bool)$db->one('SELECT id FROM companies WHERE id=?',[$company]);
    }
    public static function require(Database $db,array $user,int $company):void
    {
        if(!in_array($user['role']??'',['admin','client'],true)||(($user['role']??'')!=='admin'&&(int)($user['company_id']??0)!==$company))Http::fail(403,'Bu siteye erişemezsiniz.');
        if(!self::available($db,$company))Http::fail(404,'Site oluşturucu bu mağazada açık değil.');
    }
}

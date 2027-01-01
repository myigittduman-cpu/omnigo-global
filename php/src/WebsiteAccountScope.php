<?php
declare(strict_types=1);
namespace Omnigo;

final class WebsiteAccountScope
{
    public static function matches(Database $db,array $user):bool
    {
        if(($user['role']??null)!=='client')return false;
        $record=$db->one('SELECT payload FROM company_profiles WHERE company_id=?',[$user['company_id']]);
        return self::matchesProfile($user,$record['payload']??null);
    }

    public static function matchesProfile(array $user,?string $payload):bool
    {
        if(($user['role']??null)!=='client'||$payload===null)return false;
        $profile=json_decode($payload,true,32,JSON_THROW_ON_ERROR);
        return isset($profile['websiteAccountId'])&&(int)$profile['websiteAccountId']===(int)$user['id'];
    }

    public static function enforce(array $user,string $path):void
    {
        if(empty($user['websiteOnly']))return;
        if(in_array($path,['/api/me','/api/logout','/api/account/initial-password','/api/websites',
            '/api/websites/media','/api/websites/publish','/api/websites/unpublish','/api/websites/domain',
            '/api/websites/domain-verify','/api/websites/export','/api/websites/orders'],true))return;
        Http::fail(403,'Bu hesap yalnız web sitesi yönetimine erişebilir.');
    }
}
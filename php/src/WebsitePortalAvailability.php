<?php
declare(strict_types=1);
namespace Omnigo;

/** Pause the portal builder while published storefronts continue to serve shoppers. */
final class WebsitePortalAvailability
{
    public static function managementOpen():bool
    {
        return WebsiteDeploymentSettings::value('OMNIGO_WEBSITE_MANAGEMENT','enabled')==='1';
    }

    public static function companyAllowed(int $company):bool
    {
        $enrolled=array_map('trim',explode(',',WebsiteDeploymentSettings::value('OMNIGO_WEBSITE_ENROLLED_COMPANIES','companies')));
        return self::managementOpen()&&in_array((string)$company,$enrolled,true);
    }

    public static function operatorAllowed(array $user):bool
    {
        $operator=filter_var(WebsiteDeploymentSettings::value('OMNIGO_WEBSITE_OPERATOR_ID','operator'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        return $operator!==false&&($user['role']??null)==='admin'&&(int)($user['id']??0)===$operator;
    }

    public static function requireManagement(int $company,array $user): void
    {
        if(!self::companyAllowed($company))Http::fail(404,'Web sitesi yönetimi bu mağazada açık değil.');
        if(!self::operatorAllowed($user))Http::fail(403,'Web sitesini yalnız yetkili Omnigo Global yöneticisi yönetebilir.');
    }
}

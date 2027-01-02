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

    public static function customerAllowed(int $company,array $user):bool
    {
        $companies=WebsiteDeploymentSettings::value('OMNIGO_WEBSITE_CUSTOMER_COMPANIES','customerCompanies');
        return ($user['role']??null)==='client'
            &&(int)($user['company_id']??0)===$company
            &&in_array((string)$company,array_map('trim',explode(',',$companies)),true);
    }

    public static function managerAllowed(int $company,array $user):bool
    {
        if(($user['websiteSessionCompany']??null)===$company&&WebsiteSession::isCustomer($company,$user))return true;
        return self::operatorAllowed($user)||self::customerAllowed($company,$user);
    }

    /** Open the internal web workspace without enrolling a public site or bypassing a separate login. */
    public static function adminWorkspace(Database $db,int $company,array $user):bool
    {
        if(($user['role']??null)!=='admin'||!self::managementOpen()||WebsiteSession::required($company))return false;
        if(!class_exists(WebsiteOwnerAccess::class)||!WebsiteOwnerAccess::canManageAccounts($db,$user))return false;
        return PortalCompanies::find($db,$company)!==null&&WebsiteAccess::available($db,$company);
    }

    public static function requireManagement(int $company,array $user): void
    {
        if(!self::companyAllowed($company))Http::fail(404,'Web sitesi yönetimi bu mağazada açık değil.');
        if(!self::managerAllowed($company,$user))Http::fail(403,'Bu oturumun site yönetimi yetkisi yok.');
    }
}

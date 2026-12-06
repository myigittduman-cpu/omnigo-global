<?php
declare(strict_types=1);
namespace Omnigo;

/** Pause the portal builder while published storefronts continue to serve shoppers. */
final class WebsitePortalAvailability
{
    public static function managementOpen():bool
    {
        return getenv('OMNIGO_WEBSITE_MANAGEMENT')==='1';
    }

    public static function companyAllowed(int $company):bool
    {
        $enrolled=array_map('trim',explode(',',(string)getenv('OMNIGO_WEBSITE_ENROLLED_COMPANIES')));
        return self::managementOpen()&&in_array((string)$company,$enrolled,true);
    }

    public static function requireManagement(int $company): void
    {
        if(!self::companyAllowed($company))Http::fail(404,'Web sitesi yönetimi bu mağazada açık değil.');
    }
}

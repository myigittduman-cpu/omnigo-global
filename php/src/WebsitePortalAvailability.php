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

    public static function requireManagement(): void
    {
        if(!self::managementOpen())Http::fail(403,'E-Ticaret Sitesi çok yakında.');
    }
}

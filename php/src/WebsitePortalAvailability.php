<?php
declare(strict_types=1);
namespace Omnigo;

/** Pause the portal builder while published storefronts continue to serve shoppers. */
final class WebsitePortalAvailability
{
    private const MANAGEMENT_OPEN = false;

    public static function requireManagement(): void
    {
        if(!self::MANAGEMENT_OPEN)Http::fail(403,'E-Ticaret Sitesi çok yakında.');
    }
}

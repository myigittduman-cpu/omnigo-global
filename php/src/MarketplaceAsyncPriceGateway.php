<?php
declare(strict_types=1);
namespace Omnigo;

interface MarketplaceAsyncPriceGateway
{
    public function priceStatus(array $configuration,string $receipt,int $price,int $deadline):string;
}

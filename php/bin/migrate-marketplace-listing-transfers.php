<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__).'/bootstrap.php';

$config = require (getenv('OMNIGO_CONFIG') ?: dirname(__DIR__).'/config.php');
$db = new \Omnigo\Database($config['database']);
$transfers = new \Omnigo\MarketplaceListingTransfers($db);

if (!$transfers->installed()) {
    \Omnigo\MarketplaceListingTransfers::install($db);
}

if (!$transfers->installed()) {
    throw new RuntimeException('Stok kartı aktarım kuyruğu doğrulanamadı.');
}

echo "Stok kartı aktarım kuyruğu hazır.\n";

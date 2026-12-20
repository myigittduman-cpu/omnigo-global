<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{DirectListingPublication, MarketplaceStockFailure};

function checkTypeSearch(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$queries = [];
$status = 200;
$response = ['productTypes'=>[
    ['name'=>'SINK','displayName'=>'Eviye','marketplaceIds'=>['A33AVAJ2PDY3EV']],
    ['name'=>'FAUCET','marketplaceIds'=>['A33AVAJ2PDY3EV']],
    ['name'=>'OTHER','displayName'=>'Other market','marketplaceIds'=>['OTHER_MARKET']],
]];
$amazon = new DirectListingPublication('amazontr',
    ['clientId'=>'test','clientSecret'=>'test','refreshToken'=>'test','sellerId'=>'EXAMPLE'], time()+30,
    static function(string $method, string $url) use (&$queries, &$response, &$status): array {
        if ($url === 'https://api.amazon.com/auth/o2/token') {
            return ['status'=>200,'body'=>'{"access_token":"test"}'];
        }
        checkTypeSearch($method === 'GET' && str_starts_with($url,
            'https://sellingpartnerapi-eu.amazon.com/definitions/2020-09-01/productTypes?'), 'Expected an EU product type lookup.');
        parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
        checkTypeSearch($query['locale'] === 'tr_TR' && $query['marketplaceIds'] === 'A33AVAJ2PDY3EV', 'Only Amazon Türkiye.');
        $queries[] = $query;
        return ['status'=>$status, 'body'=>json_encode($response, JSON_THROW_ON_ERROR)];
    });

$all = $amazon->categories('  ', '  ');
checkTypeSearch(count($queries[0]) === 2, 'The full list must not send empty search parameters.');
checkTypeSearch($all === [
    ['id'=>'SINK','label'=>'Eviye','path'=>'Eviye (SINK)'],
    ['id'=>'FAUCET','label'=>'FAUCET','path'=>'FAUCET'],
], 'Preserve name, localized label and ordering while excluding foreign types.');

$title = 'Köşe eviye + süzgeç & montaj';
checkTypeSearch($amazon->categories(itemName: ' '.$title.' ') === $all, 'Suggestions use the same return shape.');
checkTypeSearch($queries[1]['itemName'] === $title && $queries[1]['searchLocale'] === 'tr_TR' &&
    !isset($queries[1]['keywords']), 'Encoded title only, no keywords.');
$response = ['productTypes'=>[]];
checkTypeSearch($amazon->categories(' eviye ') === [], 'No match is a valid response.');
checkTypeSearch($queries[2]['keywords'] === 'eviye' && $queries[2]['searchLocale'] === 'tr_TR' &&
    !isset($queries[2]['itemName']), 'Search by keyword only.');
try {
    $amazon->categories('eviye', $title);
    throw new RuntimeException('Combined search should fail.');
} catch (InvalidArgumentException) {
    checkTypeSearch(count($queries) === 3, 'Combined filters must not reach Amazon.');
}
foreach ([[200, ['productTypes'=>[['name'=>'']]]], [200, []], [403, ['productTypes'=>[]]]] as [$status, $response]) {
    try {
        $amazon->categories();
        throw new RuntimeException('Malformed replies and access failures must not become empty search results.');
    } catch (MarketplaceStockFailure) {}
}
echo "Amazon product type search checks passed.\n";

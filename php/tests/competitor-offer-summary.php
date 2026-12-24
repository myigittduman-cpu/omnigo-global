<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/bootstrap.php';

use Omnigo\CompetitorOfferSummary as Summary;

$checks = 0;
$expect = static function (mixed $actual, mixed $expected, string $case) use (&$checks): void {
    if ($actual !== $expected) throw new RuntimeException('Unexpected result: '.$case);
    ++$checks;
};

$hbSolo = static fn(array $orders):bool => Summary::summarize('hepsiburada',
    ['variants'=>[['sku'=>'ABC','buyboxOrders'=>$orders]]],'ABC','seller')['singleSeller']??false;
$own = ['merchantId'=>'seller','price'=>120,'rank'=>1];
$expect($hbSolo([$own]),true,'Verified owner');
$expect($hbSolo([$own,[]]),false,'Incomplete additional offer');
$expect($hbSolo([]),false,'No observation');
$expect($hbSolo([['price'=>120,'rank'=>1]]),false,'Unidentified seller');
$expect(Summary::summarize('trendyol',['buyboxInfo'=>[['barcode'=>'abc','buyboxOrder'=>1,
    'hasMultipleSeller'=>false,'buyboxPrice'=>100]]],'abc')['singleSeller']??false,true,'Explicit single seller');
$ty = ['barcode' => '001', 'buyboxPrice' => '5.07', 'secondBuyboxPrice' => 5.07, 'thirdBuyboxPrice' => 6];
$result = Summary::summarize('trendyol', ['buyboxInfo' => [
    ['barcode' => '1', 'buyboxPrice' => 1], $ty + ['buyboxOrder' => 2],
]], '001');
$expect($result['ownRank'], 2, 'Own rank');
$expect(array_column($result['offers'], 'rank'), [1,3], 'Another seller at equal price is retained');
$expect($result['lowestCompetitorCents'], 507, 'Anonymous prices with reliable ranks');
$expect($result['offers'][0]['identity'], 'anonymous', 'No invented shop name');
$expect($result['autoPricingAllowed'], false, 'Read-only');
$unknown = Summary::summarize('trendyol', ['buyboxInfo' => [$ty + ['buyboxOrder' => 0]]], '001');
$expect($unknown['lowestCompetitorCents'], null, 'Unknown rank');
$expect($unknown['offers'][0]['relationship'], 'uncertain', 'Own offer cannot be ruled out');
$expect(Summary::summarize('trendyol', ['buyboxInfo' => [$ty, $ty]], '001')['offers'], [], 'Duplicate group');

$hb = ['variants' => [['sku' => 'HB1', 'buyboxOrders' => [
    ['merchantName' => 'Our store', 'rank' => 1, 'price' => 1],
    ['merchantName' => 'Store two', 'rank' => 2, 'price' => '2.30', 'originalPrice' => 3],
    ['rank' => 3, 'price' => 10, 'isSalable' => false],
    ['rank' => 4, 'price' => '1.01', 'currency' => 'USD'],
    ['price' => 0], ['price' => -1], ['price' => '3e2'], ['price' => '0.001'], ['price' => INF],
    ['price' => true], ['price' => 1000000001], null,
]]]];
$result = Summary::summarize('hepsiburada', $hb, 'HB1', null, 'Our Store');
$expect(count($result['offers']), 1, 'Names, currency and amounts');
$expect($result['offers'][0]['priceCents'], 230, 'Current price');
$expect($result['offers'][0]['identity'], 'named', 'Name only');
$expect($result['lowestCompetitorCents'], null, 'Display name does not establish identity');
$expect(Summary::summarize('hepsiburada', $hb, 'HB2')['offers'], [], 'No cross-SKU fallback');
$hb['variants'][0]['buyboxOrders'][0]['merchantId'] = 'ABcd-0123';
$hb['variants'][0]['buyboxOrders'][1]['merchantId'] = 'ABcd-0124';
$result = Summary::summarize('hepsiburada', $hb, 'HB1', 'abCD-0123');
$expect($result['ownRank'], 1, 'HB merchant identity ignores letter case');
$expect($result['lowestCompetitorCents'], 230, 'Case variants are not competitors');

$price = ['ListingPrice' => ['Amount' => '20.15', 'CurrencyCode' => 'TRY']];
$amazon = ['payload' => ['Identifier' => ['SellerSKU' => 'SKU'], 'Offers' => [
    $price + ['SellerId' => 'seller', 'MyOffer' => false],
    $price + ['SellerId' => 'other', 'MyOffer' => true],
    $price + ['SellerId' => 'other', 'MyOffer' => false, 'IsBuyBoxWinner' => true],
    ['ListingPrice' => ['Amount' => 1, 'CurrencyCode' => 'EUR']],
    ['ListingPrice' => ['Amount' => 2]], $price,
]]];
$result = Summary::summarize('amazontr', $amazon, 'SKU', 'seller');
$expect(count($result['offers']), 2, 'Own flag or own identifier veto');
$expect($result['lowestCompetitorCents'], 2015, 'Amazon price');
$expect($result['offers'][1]['relationship'], 'uncertain', 'Unattributed offer');
$expect($result['offers'][0]['isBuyBoxWinner'], true, 'Verified competitor won the Buy Box');
$expect($result['ownBuyBoxWinner'], null, 'No implicit loss');
$flag = static fn(array $row): array => Summary::summarize('amazontr',
    ['payload' => ['SKU' => 'SKU', 'Offers' => [$price + $row]]], 'SKU', 'seller');
$expect($flag(['SellerId'=>'seller','IsBuyBoxWinner'=>true])['ownBuyBoxWinner'], true, 'Verified seller won');
$expect($flag(['MyOffer'=>true,'IsBuyBoxWinner'=>false])['ownBuyBoxWinner'], false, 'Explicit loss');
$expect($flag(['MyOffer'=>true,'IsBuyBoxWinner'=>'false'])['ownBuyBoxWinner'], null, 'Invalid flag');
$expect($flag(['MyOffer'=>true,'SellerId'=>'other','IsBuyBoxWinner'=>true])['ownBuyBoxWinner'], null, 'Contradictory identity');
$expect($flag(['IsBuyBoxWinner'=>true])['offers'][0]['isBuyBoxWinner'], null, 'Unattributed winner');
$expect(Summary::summarize('amazontr', $amazon, 'different')['offers'], [], 'Amazon mismatched product');
$amazon['payload']['Identifier']['MarketplaceId'] = 'different';
$expect(Summary::summarize('amazontr', $amazon, 'SKU')['offers'], [], 'Another Amazon marketplace');

$active = ['currency_iso_code' => 'TRY', 'active' => true];
$mirakl = ['products' => [['product_sku' => 'C', 'offers' => [
    ['shop_id' => 10, 'price' => 3] + $active,
    ['shop_id' => 11, 'price' => 10] + $active,
    ['shop_name' => 'Masked', 'shop_id' => null, 'price' => 2] + $active,
    ['shop_id' => 0, 'price' => 1, 'MyOffer' => false] + $active,
    ['price' => 1, 'active' => false] + $active,
    ['price' => 1, 'currency_iso_code' => 'GBP'] + $active,
    ['price' => 1, 'quantity' => 0] + $active,
    ['price' => 1, 'currency_iso_code' => 'TRY'],
]]]];
foreach (['koctas','teknosa','mediamarkt'] as $provider) {
    $result = Summary::summarize($provider, $mirakl, 'C', '10');
    $expect(array_column($result['offers'], 'priceCents'), [1000,200,100], 'Active TRY only');
    $expect($result['lowestCompetitorCents'], 1000, 'Masked offer excluded from minimum');
    $expect($result['offers'][1]['relationship'], 'uncertain', 'Masked seller');
    $expect($result['offers'][2]['identity'], 'anonymous', 'Invalid shop ID');
    $expect($result['autoPricingAllowed'], false, 'No repricing');
}

try {
    Summary::summarize('unknown', [], 'x');
    throw new RuntimeException('Unsupported provider accepted');
} catch (InvalidArgumentException) {
    ++$checks;
}
echo "Competitor offer summary: $checks checks passed.\n";

<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\MarketplacePricingPreview;

function check(bool $pass, string $case): void
{
    if (!$pass) throw new RuntimeException($case);
}

$now = 1_800_000_000;
$scope = ['companyId'=>4, 'provider'=>'hepsiburada', 'productKey'=>'fixture',
    'currency'=>'TRY', 'salesVatBasisPoints'=>2000];
$listing = $scope + ['priceOwner'=>'omnigo', 'active'=>true, 'identityVerified'=>true, 'sellerId'=>'seller-A',
    'taxBasis'=>'gross', 'priceGrossCents'=>24000, 'observedAt'=>$now];
$competitor = array_replace($listing, ['sellerId'=>'seller-B', 'priceGrossCents'=>20000]);
$rule = $scope + ['costsVerified'=>true, 'costTaxBasis'=>'net', 'unitCostNetCents'=>10000,
    'shippingNetCents'=>700, 'otherNetCents'=>100, 'effectiveCommissionBasisPoints'=>1500,
    'targetNetMarginBasisPoints'=>1000];

// 18000 gross = 15000 net, minus 2700 commission and 10800 fixed costs = 1500 profit.
foreach ([
    [24000,20000,1,20000], [24000,17999,1,18000], [17000,15000,1,18000],
    [18997,20000,100,18997], [24000,20101,100,20200],
] as [$current,$market,$step,$expected]) {
    $result = MarketplacePricingPreview::quote(array_replace($listing,['priceGrossCents'=>$current]),
        array_replace($competitor,['priceGrossCents'=>$market]), $rule + ['roundUpCents'=>$step], $now);
    check($result['minimumGrossCents'] === 18000 && $result['suggestedGrossCents'] === $expected, 'Margin floor or rounding');
    check($result['canSend'] === false && $result['status'] === ($expected === $current ? 'unchanged' : 'preview'), 'Preview only');
}

foreach ([
    'listing'=>['priceOwner'=>'entegra', 'externalStockOwner'=>'Entegra', 'active'=>false, 'observedAt'=>$now-901,
        'taxBasis'=>'net', 'currency'=>'USD', 'priceGrossCents'=>PHP_INT_MAX],
    'competitor'=>['companyId'=>1, 'productKey'=>'other', 'provider'=>'n11', 'sellerId'=>'  SELLER-a ',
        'identityVerified'=>false, 'observedAt'=>$now+1, 'salesVatBasisPoints'=>1000, 'active'=>false,
        'priceGrossCents'=>'12345', 'taxBasis'=>'net'],
    'rule'=>['companyId'=>2, 'currency'=>'EUR', 'costTaxBasis'=>'gross', 'unitCostNetCents'=>0, 'costsVerified'=>false,
        'shippingNetCents'=>-1, 'otherNetCents'=>PHP_INT_MAX, 'effectiveCommissionBasisPoints'=>9500,
        'targetNetMarginBasisPoints'=>0, 'roundUpCents'=>0],
] as $source=>$cases) {
    foreach ($cases as $field=>$bad) {
        foreach ([$bad, null] as $value) {
            if ($field === 'externalStockOwner' && $value === null) continue;
            $inputs = compact('listing', 'competitor', 'rule');
            $inputs[$source][$field] = $value;
            $result = MarketplacePricingPreview::quote($inputs['listing'], $inputs['competitor'], $inputs['rule'], $now);
            check($result['suggestedGrossCents'] === null && $result['minimumGrossCents'] === null
                && $result['canSend'] === false, 'Failed open for '.$source.'.'.$field);
        }
    }
}
echo "Marketplace pricing preview passed\n";

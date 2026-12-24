<?php
declare(strict_types=1);

use Omnigo\SmartPriceEngine as Engine;

require_once dirname(__DIR__).'/bootstrap.php';

$now = strtotime('2026-12-24T22:00:00Z');
$row = ['active'=>true, 'blocked'=>'', 'priceCents'=>2_700_000, 'competitorCents'=>2_650_000,
    'competitorAt'=>gmdate(DATE_ATOM, $now - 60), 'buyboxWon'=>false];
$rule = ['enabled'=>true, 'strategy'=>'below', 'costCents'=>2_000_000, 'expenseCents'=>75_000,
    'commissionBps'=>1000, 'marginBps'=>800, 'floorCents'=>2_550_000, 'ceilingCents'=>3_000_000,
    'differenceCents'=>1000, 'maxDropBps'=>300, 'maxChanges'=>3, 'intervalMinutes'=>30];
$decide = static fn(array $data=[], array $options=[], array $history=[]):array =>
    Engine::decide($data + $row, $options + $rule, $history, $now);
$checks = 0;
$expect = static function (mixed $actual, mixed $expected, string $case) use (&$checks): void {
    if ($actual !== $expected) throw new RuntimeException('Smart pricing: '.$case);
    ++$checks;
};
$decision = $decide();
$expect($decision['status'], 'down', 'undercut');
$expect($decision['suggestedCents'], 2_649_000, 'undercut amount');
$expect($decision['profitCents'], 309_100, 'unit profit');
$expect($decision['deltaProfitCents'], -45_900, 'profit impact');
$expect($decide([], ['strategy'=>'equal'])['suggestedCents'], 2_650_000, 'match price');
$expect($decide([], ['strategy'=>'clearance'])['status'], 'down', 'clearance');
$expect($decide([], ['strategy'=>'profit'])['status'], 'hold', 'profit never reduces');
$expect($decide(['competitorCents'=>2_800_000], ['strategy'=>'profit'])['status'], 'up', 'profit opportunity');
$expect($decide(['competitorCents'=>2_800_000], ['strategy'=>'clearance'])['status'], 'hold', 'clearance never raises');
$expect($decide([], ['strategy'=>'fixed'])['status'], 'hold', 'fixed');
$expect($decide([], ['enabled'=>false])['status'], 'hold', 'disabled');
$expect($decide([], ['strategy'=>'buybox'])['status'], 'down', 'buybox lost');
$expect($decide(['buyboxWon'=>true], ['strategy'=>'buybox'])['status'], 'hold', 'buybox retained');
$expect($decide(['buyboxWon'=>null], ['strategy'=>'buybox'])['status'], 'blocked', 'buybox unknown');
foreach (['strategy'=>'live', 'enabled'=>1, 'costCents'=>0, 'commissionBps'=>null, 'marginBps'=>9000,
    'expenseCents'=>-1, 'differenceCents'=>0, 'intervalMinutes'=>15, 'floorCents'=>3_100_000,
    'ceilingCents'=>PHP_INT_MAX, 'maxChanges'=>0, 'maxDropBps'=>10001] as $key=>$invalid) {
    $expect(Engine::valid([$key=>$invalid] + $rule), false, 'invalid '.$key);
}
foreach ([30,60,120,360] as $minutes) $expect(Engine::valid(['intervalMinutes'=>$minutes] + $rule), true, 'frequency');
foreach ([['active'=>false], ['blocked'=>'Kampanya'], ['blocked'=>'Eşleşme belirsiz'], ['blocked'=>'Bağlantı güncel değil'],
    ['competitorCents'=>0], ['competitorCents'=>PHP_INT_MAX], ['competitorCents'=>'2600000'], ['priceCents'=>0],
    ['competitorAt'=>'2026-02-31T00:00:00Z'], ['competitorAt'=>'now'], ['competitorAt'=>gmdate('c',$now+1)],
    ['competitorAt'=>gmdate('c',$now-21_601)], ['competitorCents'=>2_400_000], ['competitorCents'=>3_100_000]] as $case) {
    $result = $decide($case);
    $expect($result['status'], 'blocked', 'blocked listing');
    $expect($result['suggestedCents'], null, 'no target for blocked listing');
}
$expect($decide(['competitorAt'=>gmdate('c',$now-21_600)])['status'], 'down', 'inclusive TTL');
$expect($decide(['competitorAt'=>'2026-12-25T00:30:00.000+03:00'])['status'], 'down', 'ISO offset');
$expect($decide(['competitorCents'=>8_100_001], ['ceilingCents'=>9_000_000])['status'], 'blocked', 'outlier');
$expect($decide(['competitorCents'=>8_100_000], ['ceilingCents'=>9_000_000])['status'], 'up', 'exact outlier threshold');
$expect($decide([], ['marginBps'=>1200])['status'], 'blocked', 'required margin');
$small = ['priceCents'=>10, 'competitorCents'=>9];
$cheap = ['strategy'=>'equal', 'floorCents'=>0, 'costCents'=>7, 'expenseCents'=>0, 'maxDropBps'=>1000];
$expect($decide($small, $cheap)['profitCents'], 1, 'commission rounds up');
$expect($decide($small, ['marginBps'=>1112]+$cheap)['status'], 'blocked', 'required profit rounds up');
$first = $decision + ['priceCents'=>2_700_000, 'at'=>$now-1800];
$history = [$first, ['status'=>'blocked','at'=>$now-600], ['status'=>'hold','at'=>$now-300]];
$expect($decide([], ['maxChanges'=>1], $history)['status'], 'hold', 'same target consumes no change');
$expect($decide(['competitorCents'=>2_660_000], ['maxChanges'=>1], $history)['status'], 'blocked', 'change cap');
$expect($decide(['competitorCents'=>2_660_000], [], $history)['status'], 'up', 'relative to previous simulation');
$expect($decide(['competitorCents'=>2_620_000], [], $history)['status'], 'down', 'exact daily limit');
$expect($decide(['competitorCents'=>2_619_999], [], $history)['status'], 'blocked', 'no compounded daily drops');
$expect($decide([], ['maxChanges'=>1], [['at'=>$now-3601]+$first])['status'], 'down', 'Istanbul date reset');
$expect($decide([], ['maxChanges'=>1], [['at'=>$now-3600]+$first])['status'], 'hold', 'Istanbul midnight included');
$expect($decide([], [], [['at'=>$now+1]+$first])['status'], 'blocked', 'future history');
echo "Smart price simulation: $checks checks passed.\n";

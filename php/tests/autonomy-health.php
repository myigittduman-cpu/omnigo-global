<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\AutonomyHealth;

function assertHealth(bool $ok): void
{
    if (!$ok) throw new RuntimeException('Autonomy health check failed.');
}
$now = 1798000000;
$store = [
    'channels'=>[
        'idefix'=>['orders'=>['status'=>'ready'],'catalog'=>['status'=>'running'],'payouts'=>['status'=>'session_expired','message'=>'PRIVATE']],
        'pazarama'=>['orders'=>['status'=>'ready'],'payouts'=>['status'=>'retry'],'mer2'=>true],
        'trendyol'=>['orders'=>['status'=>'ready'],'catalog'=>['status'=>'disabled'],'catalogFailure'=>true],
        'n11'=>['orders'=>['status'=>'stale'],'payouts'=>['status'=>'manual']],
        'pttavm'=>['orders'=>['status'=>'running'],'payouts'=>['status'=>'probe']],
    ],
    'queueErrors'=>[
        ['provider'=>'trendyol','service'=>'catalog','state'=>'failed'],
        ['provider'=>'pttavm','state'=>'blocked'],
        ['provider'=>'pazarama','state'=>'pending','mer2'=>true],
        ['provider'=>'n11','state'=>'disabled'],
        ['provider'=>'unknown','state'=>'failed'],
    ],
];
$clean = ['channels'=>['n11'=>['orders'=>['status'=>'ready']]]];
$snapshot = static fn(int $at) => ['capturedAt'=>gmdate('c',$at),'complete'=>true,'stores'=>[1=>$store,2=>$clean]];
$first = AutonomyHealth::inspect($snapshot($now), [], $now);
assertHealth($first['stores'][1]['channels']===5 && !$first['stores'][1]['issues']);
assertHealth(!AutonomyHealth::inspect($snapshot($now), $first, $now+700)['stores'][1]['issues']);
$second = AutonomyHealth::inspect($snapshot($now+300), $first, $now+300);
assertHealth(!$second['stores'][1]['issues']);
$third = AutonomyHealth::inspect($snapshot($now+600), $second, $now+600);
$issues = $third['stores'][1]['issues'];
assertHealth(count($issues)===4 && !$third['stores'][2]['issues']);
assertHealth(str_contains(implode(' ', $issues),'oturumunu') && str_contains(implode(' ', $issues),'MER-2'));
assertHealth(!str_contains(json_encode($third,JSON_THROW_ON_ERROR),'PRIVATE'));
$recovered = $snapshot($now+700);
$recovered['stores'][1] = $clean;
assertHealth(!AutonomyHealth::inspect($recovered, $third, $now+700)['stores'][1]['pending']);
$stale = AutonomyHealth::inspect($snapshot($now), $first, $now+1200);
assertHealth(count($stale['stores'][1]['issues'])===1 && count($stale['stores'][2]['issues'])===1);
$miss = AutonomyHealth::inspect([], $first, $now+300);
assertHealth(!$miss['stores'][1]['issues']);
assertHealth(count(AutonomyHealth::inspect([], $miss, $now+1201)['stores'][1]['issues'])===1);
$partial = $snapshot($now);
$partial['complete'] = false;
$a = AutonomyHealth::inspect($partial, [], $now);
$partial['capturedAt'] = $now+1201;
assertHealth(count(AutonomyHealth::inspect($partial, $a, $now+1201)['stores'][2]['issues'])===1);
$probe=['capturedAt'=>$now,'complete'=>true,'stores'=>[4=>['channels'=>['idefix'=>['payouts'=>['status'=>'probe','lastSuccessAt'=>gmdate('c',$now-3000)]]]]]];
$initial=AutonomyHealth::inspect($probe,[],$now);
assertHealth(!$initial['stores'][4]['issues']);
$probe['capturedAt']=$now+302;
assertHealth(count(AutonomyHealth::inspect($probe,$initial,$now+302)['stores'][4]['issues'])===1);
echo "Autonomy health OK\n";

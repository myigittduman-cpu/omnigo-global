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
$probe['stores'][4]['channels']['idefix']['payouts']=['status'=>'probe','lastSuccessAt'=>gmdate('c',$now+300),'panelLastSuccessAt'=>gmdate('c',$now-7200)];
assertHealth(isset(AutonomyHealth::inspect($probe,$initial,$now+302)['stores'][4]['alerts']['idefix.payouts']));
$probe['stores'][4]['channels']['idefix']['payouts']['panelLastSuccessAt']=gmdate('c',$now+300);
assertHealth(!AutonomyHealth::inspect($probe,$initial,$now+302)['stores'][4]['issues']);
echo "Autonomy health OK\n";

$problem=['alerts'=>['amazontr.requests'=>'Amazon iade','n11.orders'=>'n11 sipariş'],'pending'=>[]];
$sample=['channels'=>['amazontr'=>['requests'=>['status'=>'ready']],'n11'=>['orders'=>['status'=>'ready']]]];
[$body,$incident]=AutonomyHealth::notification($problem,[],$sample,true,$now,false);
assertHealth($body==='Amazon iade n11 sipariş');
unset($problem['alerts']['n11.orders']);
[$body,$incident]=AutonomyHealth::notification($problem,$incident,$sample,true,$now+300,false);
assertHealth($body===null);
$busy=$sample;
$busy['channels']['amazontr']['requests']['status']='running';
foreach([[$busy,true],[$sample,false]] as [$reading,$complete]){
    [$body,$incident]=AutonomyHealth::notification([],$incident,$reading,$complete,$now+600,false);
    assertHealth($body===null&&!isset($incident['clearAt']['amazontr.requests']));
}
foreach([900,900,1200] as $delta){
    [$body,$incident]=AutonomyHealth::notification([],$incident,$sample,true,$now+$delta,false);
    assertHealth($delta===1200?$body==='':$body===null);
}
$stock=['alerts'=>['idefix.updates'=>'Stock','n11.orders'=>'Orders']];
assertHealth(AutonomyHealth::notification($stock,[],$sample,true,$now,true)[0]==='Orders');
assertHealth(AutonomyHealth::notification($stock,[],$sample,true,$now,false)[0]==='Stock Orders');
assertHealth(AutonomyHealth::notification($problem,['open'=>true,'legacy'=>['Amazon iade']],$sample,true,$now,false)[0]===null);
echo "Incident lifecycle OK\n";

// The same store and provider must have a new successful read between two failed samples.
$poll=static function(int $at,string $status,?int $last,array $prior) : array {
    $order=['status'=>$status,'lastSuccessAt'=>$last===null?null:gmdate('c',$last)];
    $stores=[
        1=>['channels'=>['n11'=>['orders'=>$order],'pttavm'=>['orders'=>['status'=>'stale']]]],
        2=>['channels'=>['n11'=>['orders'=>['status'=>'retry']]]],
    ];
    return AutonomyHealth::inspect(['capturedAt'=>$at,'complete'=>true,'stores'=>$stores],$prior,$at);
};
$a=$poll($now,'error',$now-196,[]);
$b=$poll($now+301,'stale',$now+126,$a);
assertHealth(!isset($b['stores'][1]['alerts']['n11.orders']));
assertHealth($b['stores'][1]['pending']['n11.orders']===$now+301);
assertHealth(isset($b['stores'][1]['alerts']['pttavm.orders'],$b['stores'][2]['alerts']['n11.orders']));
foreach([null,$now-1,$now,$now+302] as $bad) {
    assertHealth(isset($poll($now+301,'stale',$bad,$a)['stores'][1]['alerts']['n11.orders']));
}
assertHealth(isset($poll($now+301,'blocked',$now+225,$a)['stores'][1]['alerts']['n11.orders']));
assertHealth(isset($poll($now+602,'stale',$now+126,$b)['stores'][1]['alerts']['n11.orders']));
$c=$poll($now+602,'error',$now+502,$b);
assertHealth(!isset($c['stores'][1]['alerts']['n11.orders']));
$d=$poll($now+903,'retry',$now+871,$c);
assertHealth(str_contains($d['stores'][1]['alerts']['n11.orders'],'gecikme'));
assertHealth(!isset($poll($now+904,'ready',$now+904,$d)['stores'][1]['delays']['n11.orders']));
echo "Independent order incident windows OK\n";

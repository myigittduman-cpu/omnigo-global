<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\SalesPeriodMetrics;

$windows=SalesPeriodMetrics::windows(new DateTimeImmutable('2026-12-25T07:00:00+03:00'));
$verified=[
    'turnoverCents'=>5000,'salesTurnoverCents'=>4000,'cancelledTurnoverCents'=>1000,
    'returnCents'=>250,'orders'=>3,'cancelledOrders'=>1,'returnedOrders'=>1,
    'availableFrom'=>'2026-11-01','partial'=>false,
];
$unknown=[
    'turnoverCents'=>null,'salesTurnoverCents'=>null,'cancelledTurnoverCents'=>null,
    'returnCents'=>null,'orders'=>0,'cancelledOrders'=>0,'returnedOrders'=>null,
]+$verified;
$result=SalesPeriodMetrics::summarize($windows,[
    'n11'=>['month'=>$verified,'previousMonth'=>$verified],
    'Amazon Türkiye'=>['month'=>$unknown,'previousMonth'=>$unknown],
    'idefix'=>['month'=>['turnoverCents'=>0,'salesTurnoverCents'=>0,'cancelledTurnoverCents'=>0,
        'returnCents'=>0,'orders'=>0,'cancelledOrders'=>0,'returnedOrders'=>0]+$verified],
]);
foreach(['month','previousMonth'] as $key){
    $total=$result['all'][$key];
    $missing=$key==='month'?['Amazon Türkiye']:['Amazon Türkiye','idefix'];
    if(!$total['partial']||$total['turnoverCents']!==5000||$total['salesTurnoverCents']!==4000
        ||$total['cancelledTurnoverCents']!==1000||$total['orders']!==3||$total['cancelledOrders']!==1
        ||$total['returnCents']!==null||$total['returnedOrders']!==null||$total['averageCents']!==null
        ||$total['missingChannels']['turnover']!==$missing||$total['missingChannels']['returns']!==$missing
        ||$result['Amazon Türkiye'][$key]['turnoverCents']!==null||$result['n11'][$key]['partial']){
        throw new RuntimeException('Partial coverage was silently discarded or misrepresented.');
    }
}
if($result['idefix']['month']['turnoverCents']!==0||$result['idefix']['month']['missingChannels']!==[]
    ||$result['all']['year']['orders']!==null||$result['all']['year']['turnoverCents']!==null){
    throw new RuntimeException('Verified zero and unknown must remain distinct.');
}
$sale=static fn(string $day,?int $amount):array=>[
    'at'=>new DateTimeImmutable($day.'T10:00:00+03:00'),'orders'=>1,
    'grossCents'=>$amount,'cancelCents'=>$amount===null?null:0,'returnCents'=>null,
    'turnoverCents'=>$amount,'cancelledTurnoverCents'=>$amount===null?null:0,
    'salesTurnoverCents'=>$amount??0,'quantity'=>1,'salesQuantity'=>1,
];
$orders=[
    $sale('2026-11-25',8400),$sale('2026-12-01',5000),$sale('2026-12-02',1099000),
    $sale('2026-12-03',1099000),$sale('2026-12-04',null),$sale('2026-12-05',null),
    $sale('2026-12-22',4000),
];
$from=new DateTimeImmutable('2026-12-02T00:00:00+03:00');
$through=new DateTimeImmutable('2026-12-21T23:59:59+03:00');
$direct=SalesPeriodMetrics::marketplace($orders,$windows,$from,$through,false,false,true);
$customer=SalesPeriodMetrics::marketplace($orders,$windows,$from,$through,false,true,true);
$channels=['Amazon Türkiye'=>$direct,'n11'=>['month'=>$verified]];
$report=SalesPeriodMetrics::summarize($windows,$channels);
$home=SalesPeriodMetrics::summarize($windows,$channels,false);
if($report['all']['month']['turnoverCents']!==2203000||$report['Amazon Türkiye']['month']['turnoverCents']!==2198000
    ||$report['all']['month']['missingChannels']['turnover']!==['Amazon Türkiye']
    ||$report['all']['month']['averageCents']!==null||!$report['Amazon Türkiye']['month']['partial']
    ||$home['all']['month']['turnoverCents']!==null||isset($customer['month']['verifiedTurnoverCents'])){
    throw new RuntimeException('Verified checkout amounts must remain scoped to the administrator report.');
}
echo "Partial period totals passed.\n";

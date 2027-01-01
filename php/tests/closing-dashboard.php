<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/fixtures/dashboard-context.php';

use Omnigo\{ClosingSales,Database,MarketplaceSalesSummary,Repository};

function verifyDashboardClosing(bool $ok,string $message):void
{
    if(!$ok)throw new RuntimeException($message);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
prepareDashboardTestSchema($db);
$directory=sys_get_temp_dir().'/dashboard-'.bin2hex(random_bytes(8));
$repo=new Repository($db,closingDirectory:$directory);
$company=$repo->createCompany('VİZYONA',['Koçtaş','PTT AVM']);
$other=$repo->createCompany('Diğer',['Koçtaş']);
$admin=dashboardTestActor($db,'admin');
$customer=dashboardTestActor($db,'client',$company);
$channels=$repo->records($company,'channels',$admin);
$save=static function(string $kind,array $data)use($db,$company):void{
    $db->run('INSERT INTO records(company_id,kind,payload,updated) VALUES(?,?,?,?)',
        [$company,$kind,json_encode($data,JSON_THROW_ON_ERROR),gmdate('c')]);
};
$clock=new DateTimeImmutable('2027-01-02T16:00:00+03:00');
$save('sync_koctas',['startDate'=>'2026-12-01T00:00:00+03:00','watermark'=>$clock->format(DATE_ATOM)]);
foreach([['2026-12-01',900],['2026-12-01',900],['2026-12-03',7000],['2027-01-01',800]] as $index=>[$date,$gross]){
    $save('order_koctas',['externalId'=>'example-'.$index,'createdAt'=>$date.'T14:00:00+03:00',
        'orders'=>1,'grossCents'=>$gross,'cancelCents'=>0,'returnCents'=>0,'products'=>[]]);
}
$stats=['orders'=>4,'gross'=>1800,'excludedOrders'=>3,'excluded'=>900,'netOrders'=>1,'revenue'=>900,
    'returned'=>200,'customer'=>300,'panel'=>400];
$web=['orders'=>1,'gross'=>100,'excludedOrders'=>1,'excluded'=>100,'netOrders'=>0,'revenue'=>0,
    'returned'=>0,'customer'=>0,'panel'=>100];
$rows=[['channel'=>'Koçtaş']+$stats,['channel'=>'PTT AVM']+array_fill_keys(array_keys($stats),0),
    ['channel'=>ClosingSales::WEB,'testOnly'=>true]+$web];
foreach($web as $key=>$amount)$stats[$key]+=$amount;
$statement=compact('company','rows','stats')+['from'=>'2026-12-01','to'=>'2026-12-31','vatExcluded'=>false,'hbDiscountIncluded'=>false];
$daily=['company'=>$company,'month'=>'2026-12','webSku'=>'TEST','channels'=>[
    'Koçtaş'=>[['01',900,'sale'],['03',300,'customer'],['04',200,'return'],['05',400,'panel']],
    'PTT AVM'=>[],ClosingSales::WEB=>[['02',100,'test']],
]];
$paths=[$directory.'/closing-statement-1-2026-12.json',$directory.'/closing-sales-1-2026-12.json'];
if(!mkdir($directory,0700))throw new RuntimeException('Fixture directory unavailable');
try{
    foreach([$statement,$daily] as $i=>$fixture){
        if(file_put_contents($paths[$i],json_encode($fixture,JSON_THROW_ON_ERROR))===false)throw new RuntimeException('Fixture unavailable');
    }
    $before=$db->all('SELECT * FROM records ORDER BY id');
    $service=new MarketplaceSalesSummary($db,closingDirectory:$directory);
    $report=$service->dashboard($company,$channels,'2026-12',$clock,includePeriodMetrics:true);
    $by=array_column($report['channels'],null,'channel');
    $days=array_column($by['Koçtaş']['days'],null,'date');
    verifyDashboardClosing($days['2026-12-05']['panelCancellationCents']===400&&$days['2026-12-06']['panelCancellationCents']===0,'Daily panel amounts');
    verifyDashboardClosing($by['PTT AVM']['periods']['month']['closingBreakdown']&&$by['PTT AVM']['periods']['month']['panelCancellationCents']===0,'Closed zero');
    $metrics=$report['periodMetrics']['all'];
    $prior=$metrics['previousMonth'];
    verifyDashboardClosing($prior['orders']===5&&$prior['turnoverCents']===1900&&$prior['salesTurnoverCents']===1100
        &&$prior['cancelledTurnoverCents']===800&&$prior['panelCancellationCents']===500&&$prior['returnCents']===200,'Previous month including Web exactly once');
    verifyDashboardClosing($metrics['month']['turnoverCents']===800&&$metrics['month']['closingBreakdown']
        &&$metrics['month']['panelCancellationCents']===0&&$metrics['month']['policyRevenueCents']===800
        &&!isset($report['periodMetrics'][ClosingSales::WEB]['month']),'Current policy excludes previous web test');
    $current=$service->dashboard($company,$channels,'2027-01',$clock,includePeriodMetrics:true);
    verifyDashboardClosing(!in_array(ClosingSales::WEB,array_column($current['channels'],'channel'),true)
        &&$current['periodMetrics']['all']['previousMonth']===$prior,'Archive only in comparisons');
    $data=$repo->dashboard($admin,$company,'2026-12');
    $totals=$data['summary'];
    verifyDashboardClosing($data['closingBreakdown']&&$totals['closingBreakdown']&&$totals['orders']===5
        &&$totals['turnoverCents']===1900&&$totals['cancelledTurnoverCents']===800&&$totals['panelCancellationCents']===500
        &&$totals['salesTurnoverCents']===1100&&$totals['returnCents']===200&&$totals['netCents']===900,'Dashboard totals');
    verifyDashboardClosing(!in_array(ClosingSales::WEB,$data['storeMarketplaces'],true)&&!in_array(ClosingSales::WEB,array_column($data['channels'],'name'),true),'No new connection');
    verifyDashboardClosing(!in_array(ClosingSales::WEB,array_column($data['homeMonth']['channels'],'channel'),true),'No archive in the active month widget');
    $sales=array_column($data['sales'],null,'channel');
    verifyDashboardClosing($sales[ClosingSales::WEB]['panelCancellationCents']===100&&$sales['Koçtaş']['panelCancellationCents']===400,'Scoped sales');
    $range=$repo->dashboard($admin,$company,'2026-12',['from'=>'2026-12-03','to'=>'2026-12-04']);
    verifyDashboardClosing($range['summary']['orders']===2&&$range['summary']['panelCancellationCents']===0
        &&$range['summary']['netCents']===0&&!in_array(ClosingSales::WEB,array_column($range['sales'],'channel'),true),'Date selection');
    $span=$repo->dashboard($admin,$company,'2027-01',['from'=>'2026-12-04','to'=>'2027-01-01']);
    verifyDashboardClosing($span['summary']['orders']===3&&$span['summary']['panelCancellationCents']===400
        &&$span['summary']['netCents']===800,'Mixed range with live and closed orders');
    $previous=$repo->dashboard($admin,$company,'2026-11');
    verifyDashboardClosing(!isset($previous['closingBreakdown'])&&!isset($previous['summary']['panelCancellationCents']),'Earlier month unchanged');
    $store=$repo->dashboard($customer,$company,'2026-12');
    $json=json_encode($store,JSON_THROW_ON_ERROR);
    verifyDashboardClosing(!str_contains($json,'panelCancellationCents')&&!str_contains($json,'closingBreakdown')
        &&!str_contains($json,ClosingSales::WEB),'No admin details');
    verifyDashboardClosing($store['summary']['orders']===4&&$store['summary']['turnoverCents']===1300,'Customer sales after customer cancellations and returns');
    verifyDashboardClosing(!isset($repo->dashboard($admin,$other,'2026-12')['closingBreakdown']),'Company isolation');
    verifyDashboardClosing($before===$db->all('SELECT * FROM records ORDER BY id'),'Read only');
    echo "Dashboard closing tests passed.\n";
}finally{
    foreach($paths as $path)if(is_file($path))unlink($path);
    rmdir($directory);
}

<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/fixtures/dashboard-context.php';
use Omnigo\{ClosingSales,CustomerTurnoverDisplay,Database,HttpError,Repository,SalesAnalytics};

function assertClosedSales(bool $valid,string $message):void
{
    if(!$valid)throw new RuntimeException($message);
}
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
prepareDashboardTestSchema($db);
$repo=new Repository($db);
$company=$repo->createCompany('VİZYONA',['n11']);
$other=$repo->createCompany('Başka',['n11']);
$admin=dashboardTestActor($db,'admin');
$customer=dashboardTestActor($db,'client',$company);
$directory=sys_get_temp_dir().'/closing-sales-'.bin2hex(random_bytes(8));
$service=new SalesAnalytics($db,statementDirectory:$directory);
$from='2026-12-01';$to='2026-12-31';
$save=static function(string $kind,array $record)use($db,$company):void{
    $db->run('INSERT INTO records(company_id,kind,payload,updated) VALUES(?,?,?,?)',
        [$company,$kind,json_encode($record,JSON_THROW_ON_ERROR),gmdate('c')]);
};
$save('sync_n11',['startDate'=>'2026-11-01T00:00:00+03:00','watermark'=>'2027-01-02T14:00:00+03:00']);
foreach([['12-01',600,600],['12-01',600,600],['12-04',200,0],['12-31',900,900],['12-31',700,0],['12-31',500,0]] as $index=>[$date,$gross,$cancel]){
    $save('order_n11',['externalId'=>'row-'.$index,'createdAt'=>'2026-'.$date.'T14:00:00+03:00','orders'=>1,
        'grossCents'=>$gross,'cancelCents'=>$cancel,'returnCents'=>0,'products'=>[
            ['sku'=>'SKU','title'=>'Sample','grossCents'=>$gross,'cancelCents'=>$cancel,'returnCents'=>0,'quantity'=>1,'netQuantity'=>$cancel?0:1],
        ]]);
}
$before=$db->all('SELECT * FROM records ORDER BY id');
$stats=['orders'=>4,'gross'=>2400,'excludedOrders'=>3,'excluded'=>1700,'netOrders'=>1,'revenue'=>700,
    'returned'=>200,'customer'=>600,'panel'=>900];
$web=['orders'=>1,'gross'=>100,'excludedOrders'=>1,'excluded'=>100,'netOrders'=>0,'revenue'=>0,
    'returned'=>0,'customer'=>0,'panel'=>100];
$rows=[['channel'=>'n11']+$stats,['channel'=>ClosingSales::WEB,'testOnly'=>true]+$web];
foreach($web as $key=>$amount)$stats[$key]+=$amount;
$statement=compact('company','rows','stats','from','to')+['vatExcluded'=>false,'hbDiscountIncluded'=>false];
$daily=['company'=>$company,'month'=>'2026-12','webSku'=>'WEB','channels'=>[
    'n11'=>[['01',600,'unlocated'],['04',200,'return'],['31',900,'panel'],['31',700,'sale']],
    ClosingSales::WEB=>[['02',100,'test']],
]];
$paths=[$directory.'/closing-statement-1-2026-12.json',$directory.'/closing-sales-1-2026-12.json'];
if(!mkdir($directory,0700))throw new RuntimeException('Fixture directory unavailable');
try{
    foreach([$statement,$daily] as $i=>$fixture){
        if(file_put_contents($paths[$i],json_encode($fixture,JSON_THROW_ON_ERROR))===false)throw new RuntimeException('Fixture unavailable');
    }
    $report=$service->report($admin,$company,'n11',$from,$to);
    $totals=$report['totals'];
    assertClosedSales($totals['orders']===4&&$totals['netCents']===700&&$totals['cancelledTurnoverCents']===1500,'Approved totals');
    assertClosedSales($totals['panelCancellationCents']===900&&$totals['returnedOrders']===1&&$totals['salesOrders']===1,'Cancellation split');
    assertClosedSales($report['products'][0]['panelCancellationCents']===900&&$report['products'][0]['netQuantity']===1,'Product allocation');
    assertClosedSales($report['days'][$from]['orders']===1&&array_sum(array_column($report['days'],'grossCents'))===2400,'Day conservation');
    $partial=$service->report($admin,$company,'n11',$to,'2027-01-01');
    assertClosedSales($partial['totals']['grossCents']===1600&&$partial['totals']['panelCancellationCents']===900,'Date filter');
    $entry=$service->report($admin,$company,ClosingSales::WEB,$from,$to);
    assertClosedSales($entry['totals']['panelCancellationCents']===100&&$entry['totals']['netCents']===0,'Web scope');
    $client=CustomerTurnoverDisplay::project($service->report($customer,$company,'n11',$from,$to),false,true);
    assertClosedSales($client['totals']['turnoverCents']===1600&&$client['totals']['orders']===4,'Client net');
    assertClosedSales($client['products'][0]['quantity']===2&&$client['products'][0]['turnoverCents']===1600,'Client products');
    assertClosedSales(!str_contains(json_encode($client,JSON_THROW_ON_ERROR),'panelCancellationCents'),'No operator breakdown');
    $first=new DateTimeImmutable($from);$last=new DateTimeImmutable($to);
    assertClosedSales(!ClosingSales::open($db,$company,$first,$last,true,$directory)->webEntry(),'Test order excluded');
    assertClosedSales(!ClosingSales::open($db,$other,$first,$last,false,$directory),'Other store');
    assertClosedSales(!ClosingSales::open($db,$company,$first->modify('+1 month'),$last->modify('+1 month'),false,$directory),'Other month');
    assertClosedSales($db->all('SELECT * FROM records ORDER BY id')===$before,'No order changes');
    $daily['channels']['n11'][0][1]++;
    if(file_put_contents($paths[1],json_encode($daily,JSON_THROW_ON_ERROR))===false)throw new RuntimeException('Fixture unavailable');
    try{
        ClosingSales::open($db,$company,$first,$last,false,$directory);
        throw new RuntimeException('Invalid daily amount accepted');
    }catch(HttpError $error){assertClosedSales($error->getCode()===503,'Invalid monthly allocation');}
}finally{
    foreach($paths as $path)if(is_file($path))unlink($path);
    rmdir($directory);
}
echo "Closing sales OK\n";

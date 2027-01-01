<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/fixtures/dashboard-context.php';

use Omnigo\{AdminMonthClosing,Database,HttpError,MonthlyClosingReport,Repository,ReportingService,SalesPolicy};

function expectPolicy(bool $condition,string $label):void
{
    if(!$condition)throw new RuntimeException($label);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
prepareDashboardTestSchema($db);
Omnigo\FinanceSchema::install($db);
$repo=new Repository($db);
$company=$repo->createCompany('Sample',['idefix']);
$admin=dashboardTestActor($db,'admin');
$client=dashboardTestActor($db,'client',$company);
$permissions=new \Omnigo\CustomerPermissions($db,$company);
$config=$permissions->configuration();
$grants=$config['defaults'];
foreach(['overview','analytics'] as $page){
    $config['pages'][$page]='shown';
    $grants[$page]['view']=true;
}
$permissions->save($admin,['version'=>$config['version'],'pages'=>$config['pages'],'userChanges'=>[$client['id']=>$grants]]);
$clock=new DateTimeImmutable('2027-01-03T14:00:00+03:00');
$save=static function(string $kind,array $value)use($db,$company):void{
    $db->run('INSERT INTO records(company_id,kind,payload,updated) VALUES(?,?,?,?)',
        [$company,$kind,json_encode($value,JSON_THROW_ON_ERROR),gmdate('c')]);
};
$save('sync_idefix',['startDate'=>'2026-12-01T00:00:00+03:00','watermark'=>$clock->format(DATE_ATOM),
    'ordersPublished'=>true,'refundsVerified'=>true,
    'returnRequests'=>['items'=>[['id'=>'approved','claimId'=>'claim','orderNumber'=>'item-4','lineId'=>'line-4',
        'status'=>'approved','quantity'=>1,'amountCents'=>1200]]]]);
foreach([[10000,0,0,null],[2200,2200,0,'CUSTOMER'],[3300,3300,0,'SELLER'],[4400,4400,0,null],[5500,0,1200,null]] as $idx=>[$gross,$cancel,$returned,$actor]){
    $values=['grossCents'=>$gross,'cancelCents'=>$cancel,'returnCents'=>$returned,'netCents'=>$gross-$cancel-$returned];
    $save('order_idefix',$values+['externalId'=>'item-'.$idx,'createdAt'=>'2027-01-01T11:00:00+03:00','orders'=>1,
        'products'=>[$values+['quantity'=>1,'netQuantity'=>($cancel||$returned)?0:1,'sku'=>'ABC'.$idx,'title'=>'Example','lineId'=>'line-'.$idx,
            'shippingState'=>$cancel?'cancelled':'delivered','cancelledQuantity'=>$cancel?1:0,'cancelledBy'=>$actor]]]);
}
$save('sync_hepsiburada',['financial'=>['returnRequests'=>['items'=>[
    ['id'=>'approved','claimType'=>'Return','status'=>'Refunded','orderNumber'=>'test','lineId'=>'sku','quantity'=>1,'amountCents'=>900],
    ['id'=>'case','claimType'=>'UndeliveredProduct','status'=>'Refunded','orderNumber'=>'test','lineId'=>'sku','amountCents'=>1000],
]]]]);
$before=$db->all('SELECT * FROM records ORDER BY id');
$service=new AdminMonthClosing($db,receipts:[]);
$initial=$service->report($admin,$company,'2027-01',true,$clock);
expectPolicy($initial['stats']['panel']===0&&$initial['stats']['revenue']===24200,'Source cancellation without request or manual entry');
$ledger=new Omnigo\ManualClosingEntries($db);
foreach([1100,2200] as $index=>$amount){
    $ledger->save($admin,$company,['companyId'=>$company,'month'=>'2027-01','channel'=>'idefix',
        'amountCents'=>$amount,'note'=>'Internal memo '.$index,'requestId'=>'d29da30b-d189-46b9-be78-4ab897ac2e0'.$index],
        $clock->modify('-2 days')->modify('+'.$index.' minutes'));
}
$report=$service->report($admin,$company,'2027-01',true,$clock);
$share=AdminMonthClosing::forStore($report);
expectPolicy(count($report['manualEntries'])===2&&!isset($share['manualEntries']),'Entry history is private');
expectPolicy($report['stats']['gross']===25400&&$report['stats']['orders']===5,'Order totals');
expectPolicy($report['stats']['panel']===3300&&$report['stats']['revenue']===20900,'Only manual operator cancellations');
expectPolicy($report['stats']['customer']===0&&$report['stats']['returned']===1200,'Settled deductions');
expectPolicy($share['stats']['revenue']===24200&&!str_contains(json_encode($share,JSON_THROW_ON_ERROR),'"panel"'),'Customer share');
try{
    $service->report($client,$company,'2027-01',false,$clock);
    throw new RuntimeException('Client must not have closing access');
}catch(HttpError $error){expectPolicy($error->getCode()===403,'Admin-only access');}
foreach([$client,$admin] as $actor){
    $isClient=$actor['role']==='client';
    $net=$isClient?24200:20900;
    $dashboard=$repo->dashboard($actor,$company,'2027-01');
    expectPolicy($dashboard['summary']['policyRevenueCents']===$net&&$dashboard['sales'][0]['policyRevenueCents']===$net,'Dashboard ledger');
    expectPolicy(!str_contains(json_encode($dashboard,JSON_THROW_ON_ERROR),'Internal memo'),'Notes stay out of overview');
    $analytics=(new ReportingService($db))->report($actor,$company,'2027-01-01','2027-01-03','all',$clock);
    expectPolicy($analytics['salesPolicy']===true,'Policy period');
    foreach([$analytics['totals'],$analytics['series'][0]['totals'],$analytics['series'][0]['days'][0]] as $row){
        expectPolicy($row['policyAdjustmentCents']===1200&&$row['policyGrossCents']===25400&&$row['policyRevenueCents']===$net,'Consistent reporting');
        expectPolicy($isClient?!array_key_exists('panelCancellationCents',$row):$row['panelCancellationCents']===3300,'Operator scope');
    }
    $closing=(new MonthlyClosingReport($db))->report($actor,$company,'2027-01',$clock);
    if($isClient){
        expectPolicy($closing['fields']===['orders','policyGrossCents','policyAdjustmentCents','policyRevenueCents']
            &&$closing['totals']['policyRevenueCents']===24200&&$closing['totals']['policyAdjustmentCents']===1200
            &&!str_contains(json_encode($closing,JSON_THROW_ON_ERROR),'panelCancellationCents'),'Private customer closing');
    }
    if(!$isClient||isset($closing['totals']['afterReturnsCents'])){
        expectPolicy($closing['totals']['afterReturnsCents']===$net,'No duplicate return');
    }
    $hb=new SalesPolicy($db,$company,'hepsiburada',$isClient);
    $line=['grossCents'=>5000,'cancelCents'=>0,'returnCents'=>1900,'quantity'=>1,'lineId'=>'sku'];
    $source=$line+['orders'=>1,'externalId'=>'test','createdAt'=>'2027-01-02T12:00:00Z','products'=>[$line]];
    $entry=$hb->apply(['source'=>$source,'order'=>$source]);
    expectPolicy($entry['source']['returnCents']===900&&$entry['order']['netCents']===4100,'Failed delivery is not a customer refund');
    expectPolicy($hb->apply($entry)===$entry,'No duplicate adjustment');
}
expectPolicy($before===$db->all('SELECT * FROM records ORDER BY id'),'No order mutations');
echo "sales-policy ok\n";

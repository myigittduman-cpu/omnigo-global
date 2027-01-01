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
        'orderNumber'=>'item-'.(2+$index),'amountCents'=>$amount,'note'=>'Internal memo '.$index,'requestId'=>'d29da30b-d189-46b9-be78-4ab897ac2e0'.$index],
        $clock->modify('-2 days')->modify('+'.$index.' minutes'));
}
$report=$service->report($admin,$company,'2027-01',true,$clock);
$share=AdminMonthClosing::forStore($report);
expectPolicy(count($report['manualEntries'])===2&&!isset($share['manualEntries']),'Entry history is private');
expectPolicy($report['stats']['gross']===25400&&$report['stats']['orders']===5,'Order totals');
expectPolicy($report['stats']['panel']===3300&&$report['stats']['revenue']===24200,'Only manual operator cancellations');
expectPolicy($report['stats']['customer']===0&&$report['stats']['returned']===1200,'Settled deductions');
expectPolicy($share['stats']['revenue']===24200&&!str_contains(json_encode($share,JSON_THROW_ON_ERROR),'"panel"'),'Customer share');
try{
    $service->report($client,$company,'2027-01',false,$clock);
    throw new RuntimeException('Client must not have closing access');
}catch(HttpError $error){expectPolicy($error->getCode()===403,'Admin-only access');}
foreach([$client,$admin] as $actor){
    $isClient=$actor['role']==='client';
    $net=24200;
    $snapshot=new Omnigo\PolicySalesSnapshot($db,$actor,$company,$clock,'2027-01-01');
    $daily=$snapshot->read('2027-01-01','2027-01-01');
    $home=$snapshot::home($daily,'2027-01-01',true,true);
    expectPolicy(!$home['partial']&&$home['channels']===[['channel'=>'idefix','orders'=>5,'turnoverCents'=>$net]],
        'A verified return reduces daily turnover once for either role');
    expectPolicy($snapshot::home($daily,'2027-01-01',false,true)['channels']===[['channel'=>'idefix','orders'=>5]],
        'A restricted account sees no amount');
    if(!$isClient){
        $today=(new Omnigo\OrderList($db))->dailyMarketplaceOrders($actor,$company,'2027-01-01');
        expectPolicy($today['unified']&&$today['channels']===[['channel'=>'idefix','orders'=>5,'grossCents'=>$net]],
            'Daily endpoint never reintroduces raw invoice totals');
    }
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

// A missing or incomplete feed is different from a complete period without any orders.
$emptyCompany=$repo->createCompany('Zero',['idefix']);
$emptyClient=dashboardTestActor($db,'client',$emptyCompany);
$emptyPolicy=new Omnigo\CustomerPermissions($db,$emptyCompany);
$emptyPolicy->save($admin,['version'=>$emptyPolicy->configuration()['version'],'pages'=>$config['pages'],
    'userChanges'=>[$emptyClient['id']=>$grants]]);
$entry=['companyId'=>$emptyCompany,'month'=>'2027-01','channel'=>'idefix','amountCents'=>2700,
    'orderNumber'=>'LATE','note'=>'Missing order','requestId'=>'ab0eb7f7-6765-48c3-b1a5-4651f892e332'];
$blocked=static function(array $data)use($admin,$emptyCompany,$ledger,$clock):void{
    try{
        $ledger->save($admin,$emptyCompany,$data,$clock);
        throw new RuntimeException('Unexpected entry');
    }catch(HttpError $error){expectPolicy($error->getCode()===409,'Expected an unavailable amount or a duplicate');}
};
$blocked($entry);
$sync=['startDate'=>'2027-01-01T00:00:00+03:00','watermark'=>$clock->modify('-1 day')->format(DATE_ATOM),
    'ordersPublished'=>true,'refundsVerified'=>true];
$db->run('INSERT INTO records(company_id,kind,payload,updated) VALUES(?,?,?,?)',
    [$emptyCompany,'sync_idefix',json_encode($sync,JSON_THROW_ON_ERROR),gmdate('c')]);
$blocked($entry);
foreach([$admin,$emptyClient] as $actor){
    $gap=(new ReportingService($db))->report($actor,$emptyCompany,'2027-01-01','2027-01-03','all',$clock);
    expectPolicy($gap['salesPartial']&&$gap['totals']['orders']===null&&$gap['totals']['policyRevenueCents']===null,
        'A stale feed does not supply a zero store total');
}
$sync['watermark']=$clock->format(DATE_ATOM);
$db->run("UPDATE records SET payload=? WHERE company_id=? AND kind='sync_idefix'",
    [json_encode(['refundsVerified'=>false]+$sync,JSON_THROW_ON_ERROR),$emptyCompany]);
$blocked($entry);
$db->run("UPDATE records SET payload=? WHERE company_id=? AND kind='sync_idefix'",
    [json_encode($sync,JSON_THROW_ON_ERROR),$emptyCompany]);
$ledger->save($admin,$emptyCompany,$entry,$clock);
$newEntry=['requestId'=>'ab0eb7f7-6765-48c3-b1a5-4651f892e333','amountCents'=>1500,'orderNumber'=>'SECOND']+$entry;
$ledger->save($admin,$emptyCompany,$newEntry,$clock);
$zero=$service->report($admin,$emptyCompany,'2027-01',true,$clock);
expectPolicy(!$zero['partial']&&$zero['stats']['orders']===0&&$zero['stats']['panel']===4200
    &&$zero['stats']['revenue']===4200,'Zero-order channel can receive multiple entries');
foreach([$admin,$emptyClient] as $actor){
    $clientView=$actor['role']==='client';
    $expected=4200;
    $snapshot=new Omnigo\PolicySalesSnapshot($db,$actor,$emptyCompany,$clock,'2027-01-01');
    $synthetic=['marketplaceSales'=>[],'summary'=>[]];
    $snapshot->dashboard($synthetic,'2027-01',null);
    [$daily,$monthly]=$synthetic['policyHome'];
    foreach([$daily,$monthly] as $period){
        expectPolicy($snapshot::home($period,'2027-01-03',true,true)['channels']===
            [['channel'=>'idefix','orders'=>0,'turnoverCents'=>4200]],'Manual amount must not invent an order');
    }
    $analytics=(new ReportingService($db))->report($actor,$emptyCompany,'2027-01-01','2027-01-03','all',$clock);
    $overview=(new Omnigo\MarketplaceSalesSummary($db))->dashboard($emptyCompany,[['name'=>'idefix']],'2027-01',$clock,
        includePeriodMetrics:!$clientView,customerView:$clientView,homeMonth:true);
    $market=$overview['channels'][0]['periods'];
    foreach([$analytics['totals'],$analytics['series'][0]['days'][2],$market['month'],$market['today']] as $value){
        expectPolicy($value['orders']===0&&$value['policyGrossCents']===4200&&$value['policyRevenueCents']===$expected,
            'No fictitious orders in overview or analytics');
    }
    expectPolicy($market['homeMonth']['salesTurnoverCents']===$expected,'Home month follows the same rule');
    if($clientView){
        $clientReport=(new MonthlyClosingReport($db))->report($actor,$emptyCompany,'2027-01',$clock);
        expectPolicy($clientReport['totals']['policyRevenueCents']===4200&&$clientReport['totals']['orders']===0
            &&!str_contains(json_encode([$clientReport,$analytics,$overview],JSON_THROW_ON_ERROR),'panelCancellationCents'),
            'The operator field never reaches customer reports');
    }
}
$laterOrder=['externalId'=>'late','createdAt'=>'2027-01-02T13:00:00+03:00','orders'=>1,
    'grossCents'=>1000,'cancelCents'=>0,'returnCents'=>0,'netCents'=>1000];
$db->run('INSERT INTO records(company_id,kind,payload,updated) VALUES(?,?,?,?)',
    [$emptyCompany,'order_idefix',json_encode($laterOrder,JSON_THROW_ON_ERROR),gmdate('c')]);
$withSale=$service->report($admin,$emptyCompany,'2027-01',true,$clock);
expectPolicy(!$withSale['partial']&&$withSale['stats']['orders']===1&&$withSale['stats']['revenue']===4200
    &&AdminMonthClosing::forStore($withSale)['stats']['revenue']===4200,'Credit only the missing portion of a late sale');
$blocked(['requestId'=>'ab0eb7f7-6765-48c3-b1a5-4651f892e334','amountCents'=>1]+$entry);
// A late snapshot moves the included share to the actual sale day, not to both dates.
foreach([$admin,$emptyClient] as $actor){
    $day=(new ReportingService($db))->report($actor,$emptyCompany,'2027-01-03','2027-01-03','all',$clock);
    expectPolicy($day['totals']['policyRevenueCents']===3200,'A narrow range still matches the entire calendar month');
}
$laterOrder['grossCents']=$laterOrder['netCents']=2700;
$db->run("UPDATE records SET payload=? WHERE company_id=? AND kind='order_idefix'",
    [json_encode($laterOrder,JSON_THROW_ON_ERROR),$emptyCompany]);
$late=$service->report($admin,$emptyCompany,'2027-01',true,$clock);
$lateClient=(new MonthlyClosingReport($db))->report($emptyClient,$emptyCompany,'2027-01',$clock);
expectPolicy($late['stats']['revenue']===4200&&$late['stats']['panel']===4200
    &&$lateClient['totals']['policyRevenueCents']===4200,'A fully imported sale replaces its credit for both roles');
expectPolicy(!preg_match('/orderNumber|LATE|SECOND|Missing order|manualEntries|panelCancellationCents/',json_encode($lateClient,JSON_THROW_ON_ERROR)),
    'The customer payload has no internal references, explanations or amounts');

// One real order exists on the second day. Corrections can only contribute the unimported balance on day three.
$sourceRows=$db->all('SELECT * FROM records ORDER BY id');
$checkCorrections=static function(int $panel,int $credit,int $count)use($db,$admin,$emptyClient,$emptyCompany,$service,$clock):array{
    $expected=2700+$credit;
    $report=$service->report($admin,$emptyCompany,'2027-01',true,$clock);
    $share=AdminMonthClosing::forStore($report);
    expectPolicy(!$report['partial']&&count($report['manualEntries'])===$count&&$report['stats']['panel']===$panel,
        'Only active references contribute to the operator total');
    foreach([$report['stats'],$report['rows'][0],$share['stats'],$share['rows'][0]] as $row){
        expectPolicy($row['orders']===1&&$row['gross']===$expected&&$row['revenue']===$expected,
            'Manager and store share count the actual order and the missing amount only once');
    }
    $customer=(new MonthlyClosingReport($db))->report($emptyClient,$emptyCompany,'2027-01',$clock);
    expectPolicy($customer['totals']['orders']===1&&$customer['totals']['policyGrossCents']===$expected
        &&$customer['totals']['policyRevenueCents']===$expected&&$customer['totals']['policyAdjustmentCents']===0,
        'The customer receives the revised total without operator deductions');
    foreach([$admin,$emptyClient] as $actor){
        $clientView=$actor['role']==='client';
        $analysis=(new ReportingService($db))->report($actor,$emptyCompany,'2027-01-01','2027-01-03','all',$clock);
        $overview=(new Omnigo\MarketplaceSalesSummary($db))->dashboard($emptyCompany,[['name'=>'idefix']],'2027-01',$clock,
            includePeriodMetrics:!$clientView,customerView:$clientView,homeMonth:true);
        $days=$analysis['series'][0]['days'];
        expectPolicy($days[1]['policyRevenueCents']===2700&&$days[2]['policyRevenueCents']===$credit,
            'An edit or deletion cannot remove the imported amount or duplicate it on a different day');
        foreach([$analysis['totals'],$overview['channels'][0]['periods']['month']] as $value){
            expectPolicy($value['orders']===1&&$value['policyGrossCents']===$expected&&$value['policyRevenueCents']===$expected,
                'Corrections reach both roles without generating orders');
            if(!$clientView)expectPolicy($value['panelCancellationCents']===$panel,'Revised operator total in admin reports');
        }
        if($clientView){
            $payload=json_encode([$customer,$share,$analysis,$overview],JSON_THROW_ON_ERROR);
            expectPolicy(!preg_match('/"panel"|panelCancellationCents|manualEntries|entryId|revision|orderNumber|LATE|SECOND|Missing order|Edited memo|ab0eb7f7-/',$payload),
                'Customer reports and shares exclude manual details after edits and deletion');
        }
    }
    return array_column($report['manualEntries'],null,'orderNumber');
};
$active=$checkCorrections(4200,1500,2);
$original=$active['LATE'];
expectPolicy(is_string($original['entryId']??null)&&is_int($original['revision']??null)&&$original['revision']>0,
    'The administrator receives a stable record identifier and a revision');
$edit=['action'=>'update','entryId'=>$original['entryId'],'revision'=>$original['revision'],
    'requestId'=>'ab0eb7f7-6765-48c3-b1a5-4651f892e335','amountCents'=>3600,'note'=>'Edited memo']+$entry;
expectPolicy($ledger->save($admin,$emptyCompany,$edit,$clock)===['ok'=>true],'Update a partially imported reference');
$active=$checkCorrections(5100,2400,2);
expectPolicy($active['LATE']['entryId']===$original['entryId']&&$active['LATE']['revision']>$original['revision']
    &&$active['LATE']['note']==='Edited memo'&&$active['LATE']['amountCents']===3600,'Edit replaces the same entry');
$blocked(['orderNumber'=>'SECOND','revision'=>$active['LATE']['revision'],'requestId'=>'ab0eb7f7-6765-48c3-b1a5-4651f892e336']+$edit);
$remove=static function(array $row,string $requestId)use($ledger,$admin,$emptyCompany,$clock):void{
    $command=['companyId'=>$emptyCompany,'month'=>'2027-01','action'=>'delete','entryId'=>$row['entryId'],
        'revision'=>$row['revision'],'requestId'=>$requestId,'confirmed'=>true];
    expectPolicy($ledger->save($admin,$emptyCompany,$command,$clock)===['ok'=>true],'Delete a confirmed manual reference');
};
$remove($active['LATE'],'ab0eb7f7-6765-48c3-b1a5-4651f892e337');
$remaining=$checkCorrections(1500,1500,1);
expectPolicy(isset($remaining['SECOND'])&&!isset($remaining['LATE']),'Delete only the selected reference');
$remove($remaining['SECOND'],'ab0eb7f7-6765-48c3-b1a5-4651f892e338');
expectPolicy($checkCorrections(0,0,0)===[],'The last deletion restores imported sales alone');
expectPolicy($sourceRows===$db->all('SELECT * FROM records ORDER BY id'),'Corrections never mutate operational records');

foreach([0,150000,200000] as $included){
    $index=new Omnigo\ManualSalesTotals([['month'=>'2027-01','date'=>'2027-01-02','channel'=>'n11',
        'orderNumber'=>'ONE','amountCents'=>200000]]);
    $index->observe('n11','2027-01','one',$included);
    $index->observe('n11','2026-12','one',200000);
    $index->observe('n11','2027-01','different',200000);
    $index->observe('idefix','2027-01','one',200000);
    foreach([true,false] as $clientView){
        $row=['turnoverCents'=>800000+$included,'salesTurnoverCents'=>800000+$included,'returnCents'=>0];
        $index->apply($row,'n11','2027-01-01','2027-01-31');
        SalesPolicy::decorate($row,$clientView);
        expectPolicy($row['policyRevenueCents']===1000000&&$row['policyGrossCents']===1000000,
            'The same 2,000 TRY sale counts only once in 10,000 TRY');
    }
}
// A real checkout and a late correction on a different date must not duplicate turnover.
Omnigo\WebsiteSchema::install($db);
$repo->createCompany('Other',[]);
$web=$repo->createCompany('Online',[]);
expectPolicy($web===4,'Dedicated website fixture');
$webClient=dashboardTestActor($db,'client',$web);
$webAccess=new Omnigo\CustomerPermissions($db,$web);
$webAccess->save($admin,['version'=>$webAccess->configuration()['version'],'pages'=>$config['pages'],
    'userChanges'=>[$webClient['id']=>$grants]]);
$project=Omnigo\FiestaWebOrders::PROJECT;
$time='2027-01-01T21:20:00+00:00';
$db->run('INSERT INTO website_projects (project_key,company_id,payload,domain_token,created,updated) VALUES(?,?,?,?,?,?)',
    [$project,$web,'{}','test',$time,$time]);
foreach(['paid','awaiting_transfer','cancelled'] as $id=>$status){
    $db->run('INSERT INTO website_orders (project_key,order_key,request_id,request_hash,method,status,total_cents,payload,created,updated) VALUES(?,?,?,?,?,?,?,?,?,?)',
        [$project,'payment'.$id,(string)$id,'hash','eft',$status,5099,'{}',$time,$time]);
}
$ledger->save($admin,$web,['companyId'=>$web,'month'=>'2027-01','channel'=>'Fiesta Web','amountCents'=>7000,
    'orderNumber'=>'OG-PAYMENT0','note'=>'Private operator note','requestId'=>'ab0eb7f7-6765-48c3-b1a5-4651f892e339'],$clock);
foreach([$admin,$webClient] as $actor){
    $snapshot=new Omnigo\PolicySalesSnapshot($db,$actor,$web,$clock,'2027-01-01');
    $sum=0;
    foreach([1=>[0,0],2=>[1,5099],3=>[0,1901]] as $index=>[$count,$expected]){
        $day='2027-01-0'.$index;
        $period=$snapshot->read($day,$day);
        $home=$snapshot::home($period,$day,true,true);
        expectPolicy($home['channels']===[['channel'=>'Fiesta Web','orders'=>$count,'turnoverCents'=>$expected]],
            'Paid checkouts and corrections use the Istanbul sale day and credit only the missing difference');
        $sum+=$expected;
    }
    $r=(new ReportingService($db))->report($actor,$web,'2027-01-01','2027-01-03','all',$clock);
    $close=$actor['role']==='admin'?$service->report($actor,$web,'2027-01',true,$clock)['stats']['revenue']:
        (new MonthlyClosingReport($db))->report($actor,$web,'2027-01',$clock)['totals']['policyRevenueCents'];
    expectPolicy(!$r['salesPartial']&&$r['unifiedSales']&&$r['totals']['orders']===1&&$r['totals']['policyRevenueCents']===$sum
        &&$close===$sum&&array_sum(array_column($r['series'][0]['days'],'policyRevenueCents'))===$sum,
        'Web closing, daily and analysis totals agree');
    if($actor['role']==='client')expectPolicy(!str_contains(json_encode($r,JSON_THROW_ON_ERROR),'panelCancellationCents'),'No private web fields');
}
echo "sales-policy ok\n";

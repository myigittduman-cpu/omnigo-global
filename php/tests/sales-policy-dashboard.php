<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/fixtures/dashboard-context.php';

use Omnigo\{Database,MarketplaceSalesSummary,Repository,CustomerTurnoverDisplay};

function checkPolicyDashboard(bool $valid,string $label):void
{
    if(!$valid)throw new RuntimeException($label);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
prepareDashboardTestSchema($db);
$repo=new Repository($db);
$company=$repo->createCompany('Örnek',['idefix']);
$other=$repo->createCompany('Başka',['idefix']);
$admin=dashboardTestActor($db,'admin');
$client=dashboardTestActor($db,'client',$company);
$channels=$repo->records($company,'channels',$admin);
$save=static function(int $id,string $kind,array $data)use($db):void{
    $db->run('INSERT INTO records(company_id,kind,payload,updated) VALUES(?,?,?,?)',
        [$id,$kind,json_encode($data,JSON_THROW_ON_ERROR),gmdate('c')]);
};
$clock=new DateTimeImmutable('2027-01-01T14:00:00+03:00');
$sync=['startDate'=>'2026-11-01T00:00:00+03:00','watermark'=>$clock->format(DATE_ATOM),'ordersPublished'=>true,'refundsVerified'=>true];
$save($company,'sync_idefix',$sync);
$save($other,'sync_idefix',$sync);
foreach([['2026-12-31T20:59:59Z',900,null,0],['2026-12-31T21:00:00Z',800,null,0],
    ['2027-01-01T01:00:00Z',200,'CUSTOMER',0],['2027-01-01T02:00:00Z',300,'SELLER',0],
    ['2027-01-01T03:00:00Z',400,null,400]] as $id=>[$date,$gross,$actor,$returned]){
    $cancel=$actor===null?0:$gross;
    $values=['grossCents'=>$gross,'cancelCents'=>$cancel,'returnCents'=>$returned,'netCents'=>$gross-$cancel-$returned];
    $order=$values+['externalId'=>'test-'.$id,'createdAt'=>$date,'orders'=>1,
        'products'=>[$values+['quantity'=>1,'netQuantity'=>($cancel||$returned)?0:1,'lineId'=>'line-'.$id,
            'shippingState'=>$cancel?'cancelled':'delivered','cancelledQuantity'=>$cancel?1:0,'cancelledBy'=>$actor]]];
    $save($company,'order_idefix',$order);
    if($id===1)$save($other,'order_idefix',$order);
}
$before=$db->all('SELECT * FROM records ORDER BY id');
$service=new MarketplaceSalesSummary($db);
$health=$service->dashboard($company,$channels,'2027-01',$clock);
checkPolicyDashboard(!str_contains(json_encode($health,JSON_THROW_ON_ERROR),'policyGrossCents'),'Health reads stay independent');
foreach([true,false] as $customer){
    $overview=$service->dashboard($company,$channels,'2027-01',$clock,includePeriodMetrics:!$customer,customerView:$customer,homeMonth:true);
    $channel=$overview['channels'][0];
    $net=1700;
    foreach([$channel['periods']['today'],$channel['periods']['month'],$channel['days'][array_key_last($channel['days'])]] as $value){
        checkPolicyDashboard($value['policyGrossCents']===1700&&$value['policyAdjustmentCents']===0
            &&$value['policyRevenueCents']===$net,'Financial views agree');
        checkPolicyDashboard($customer?!isset($value['panelCancellationCents']):$value['panelCancellationCents']===0,'Operator scope');
    }
    checkPolicyDashboard(!isset($channel['periods']['today']['previous']['policyGrossCents']),'Prior day keeps the old rules');
    checkPolicyDashboard($channel['periods']['homeMonth']['salesOrders']===4&&$channel['periods']['homeMonth']['salesTurnoverCents']===$net,'Home month');
    if(!$customer){
        $metrics=$overview['periodMetrics']['all'];
        checkPolicyDashboard($metrics['month']['orders']===4&&$metrics['month']['policyRevenueCents']===1700
            &&$metrics['previousMonth']['turnoverCents']===900&&!isset($metrics['previousMonth']['policyGrossCents']),'Istanbul cutoff');
    }
    $dashboard=$repo->dashboard($customer?$client:$admin,$company,'2027-01');
    checkPolicyDashboard($dashboard['salesPolicy']===true,'Active policy');
    foreach([$dashboard['summary'],$dashboard['sales'][0]] as $row){
        checkPolicyDashboard($row['orders']===4&&$row['policyRevenueCents']===$net&&$row['policyGrossCents']===1700,'Selected month');
    }
    if($customer){
        checkPolicyDashboard(!str_contains(json_encode($dashboard,JSON_THROW_ON_ERROR),'panelCancellationCents'),'No operator amounts');
        $hidden=CustomerTurnoverDisplay::dashboardWithoutAmounts($dashboard);
        checkPolicyDashboard(!str_contains(json_encode($hidden,JSON_THROW_ON_ERROR),'policyGrossCents'),'Restricted money');
    }
}
$range=$repo->dashboard($admin,$company,'2027-01',['from'=>'2026-12-31','to'=>'2027-01-01']);
checkPolicyDashboard(!isset($range['salesPolicy'])&&$range['summary']['orders']===5,'Mixed periods retain the original structure');
$otherData=$repo->dashboard($admin,$other,'2027-01');
checkPolicyDashboard($otherData['summary']['panelCancellationCents']===0&&$otherData['summary']['policyRevenueCents']===800,'Other tenant without cancellations');
checkPolicyDashboard($before===$db->all('SELECT * FROM records ORDER BY id'),'Snapshots stay unchanged');
$policy=new \Omnigo\CustomerPermissions($db,$company);
$config=$policy->configuration();
$grants=$config['defaults'];
foreach(['overview','channels','analytics','overviewSales','overviewTop','inventory'] as $page){
    $config['pages'][$page]='removed';
    $grants[$page]['view']=false;
}
$policy->save($admin,['version'=>$config['version'],'pages'=>$config['pages'],'userChanges'=>[$client['id']=>$grants]]);
$restricted=$repo->dashboard($client,$company,'2027-01');
checkPolicyDashboard(!isset($restricted['salesPolicy'])&&$restricted['sales']===[]
    &&!str_contains(json_encode($restricted,JSON_THROW_ON_ERROR),'policyGrossCents'),'No dashboard access');
foreach([0,300] as $cancel){
    $id=$repo->createCompany('Tarama '.$cancel,['koctas']);
    $start='2027-01-01T00:00:00+03:00';
    $through='2027-01-01T12:00:00+03:00';
    $save($id,'sync_koctas',['startDate'=>$start,'watermark'=>$through,'scanEnd'=>$clock->format(DATE_ATOM)]);
    $amounts=['grossCents'=>1000,'cancelCents'=>$cancel,'returnCents'=>100,'orders'=>3];
    $save($id,'sales',['channel'=>'Koçtaş','integration'=>'koctas','month'=>'2027-01',...$amounts,
        'dailySales'=>['from'=>$start,'through'=>$through,'days'=>['2027-01-01'=>$amounts]]]);
    $scope=[['name'=>'Koçtaş']];
    $clientScan=$service->dashboard($id,$scope,'2027-01',$clock,customerView:true);
    $adminScan=$service->dashboard($id,$scope,'2027-01',$clock,includePeriodMetrics:true);
    $expected=null;
    checkPolicyDashboard($clientScan['currentMonthTurnoverCents']===$expected
        &&$adminScan['periodMetrics']['all']['month']['policyRevenueCents']===$expected,'Scan requires independent request evidence');
}
echo "Sales policy dashboard tests passed.\n";

<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{AdminMonthClosing,Database,FinanceSchema,HttpError,Repository,RecentOrderSchema,WebsiteSchema};

function verifyStatement(bool $test,string $message):void
{
    if(!$test)throw new RuntimeException($message);
}
function expectStatementError(int $status,callable $action):void
{
    try{$action();}catch(HttpError $e){
        verifyStatement($e->getCode()===$status,'Unexpected status');
        return;
    }
    throw new RuntimeException('Expected rejection');
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
FinanceSchema::install($db);
RecentOrderSchema::install($db);
WebsiteSchema::install($db);
$repo=new Repository($db);
$company=$repo->createCompany('VİZYONA',['Hepsiburada','n11']);
$other=$repo->createCompany('Başka',['Hepsiburada']);
$admin=['role'=>'admin','id'=>1];
$directory=sys_get_temp_dir().'/monthly-'.bin2hex(random_bytes(8));
$service=new AdminMonthClosing($db,statementDirectory:$directory);
$month='2024-02';
$stats=['orders'=>5,'gross'=>50009,'excludedOrders'=>3,'excluded'=>5000,'netOrders'=>2,'revenue'=>45009,
    'returned'=>500,'customer'=>1800,'panel'=>2700];
$rows=[['channel'=>'Hepsiburada']+$stats,['channel'=>'n11']+array_fill_keys(array_keys($stats),0)];
$source=compact('company','rows','stats')+['from'=>'2024-02-01','to'=>'2024-02-29',
    'vatExcluded'=>false,'hbDiscountIncluded'=>false,'origin'=>'private'];
$path=$directory.'/closing-statement-1-2024-02.json';
$save=static function(array $data)use($path):void{
    if(file_put_contents($path,json_encode($data,JSON_THROW_ON_ERROR))===false)throw new RuntimeException('Fixture write failed');
};
$load=fn()=>$service->report($admin,$company,$month,true);
if(!mkdir($directory,0700))throw new RuntimeException('Fixture directory unavailable');
try{
    $base=$load();
    verifyStatement(!isset($base['stats']['excludedOrders']),'No invented totals');
    $save($source);
    $report=$load();
    verifyStatement($report['stats']===$stats+['unclassified'=>0],'All measures');
    verifyStatement($report['rows'][0]['panel']===2700&&$report['rows'][0]['revenue']===45009,'Single panel deduction');
    verifyStatement(!isset($report['origin'])&&$report['admin'],'No private metadata');
    $customer=AdminMonthClosing::forStore($report);
    verifyStatement(!$customer['admin']&&$customer['stats']['revenue']===47709,'Hidden panel amounts restored once');
    foreach([...$customer['rows'],$customer['stats']] as $row){
        verifyStatement(array_keys($row)===array_values(array_intersect(['channel','orders','gross','returned','customer','revenue'],array_keys($row))),'Projection fields');
    }
    verifyStatement($service->report($admin,$company,$month,false)===$customer,'Single projection');
    $web=['orders'=>1,'gross'=>500,'excludedOrders'=>1,'excluded'=>500,'netOrders'=>0,'revenue'=>0,
        'returned'=>0,'customer'=>0,'panel'=>500];
    $special=$source;
    $special['rows'][]=['channel'=>'Vizyona Web','testOnly'=>true]+$web;
    foreach($web as $key=>$amount)$special['stats'][$key]+=$amount;
    $save($special);
    verifyStatement($load()['stats']['panel']===3200&&$load()['stats']['revenue']===45009,'Cancelled test deducted once');
    $shared=AdminMonthClosing::forStore($load());
    verifyStatement($shared['stats']===$customer['stats']&&$shared['rows'][2]['orders']===0,'No test sale on hidden share');
    $special['rows'][0]['testOnly']=true;
    $save($special);
    expectStatementError(503,$load);
    $save($source);
    verifyStatement(!isset($service->report($admin,$other,$month,true)['stats']['excludedOrders']),'No cross-company data');
    foreach(['2024-01','2024-03'] as $m)verifyStatement(!isset($service->report($admin,$company,$m,true)['stats']['excludedOrders']),'No adjacent month reuse');
    verifyStatement(!isset($service->report($admin,$company,$month,true,new DateTimeImmutable('2024-02-20'))['stats']['excludedOrders']),'Current month is not closed');
    expectStatementError(403,fn()=>$service->report(['role'=>'client'],$company,$month,true));
    foreach([['company'=>$other],['vatExcluded'=>true],['hbDiscountIncluded'=>true],['to'=>'2024-02-28'],
        ['rows'=>[$rows[0],$rows[0]]],['stats'=>array_fill_keys(array_keys($stats),0)]] as $change){
        $save(array_replace($source,$change));
        expectStatementError(503,$load);
    }
    foreach(['gross'=>50008,'netOrders'=>3,'excluded'=>-1,'orders'=>'5','panel'=>1,'returned'=>0,'customer'=>1801] as $key=>$bad){
        $changed=$source;$changed['rows'][0][$key]=$bad;
        $save($changed);
        expectStatementError(503,$load);
    }
    verifyStatement(!$db->one('SELECT 1 FROM finance_entries'),'Ledger unchanged');
}finally{
    if(is_file($path))unlink($path);
    rmdir($directory);
}
verifyStatement($load()['stats']===$base['stats'],'Independent calculation unchanged');
echo "Closing statement scope, arithmetic and sharing tests passed.\n";

<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/fixtures/dashboard-context.php';

use Omnigo\{Database,DirectMarketplaceSyncAdapter,DirectOrderSales,Repository,SalesAnalytics,TurnoverAmounts};

function checkEmptySales(bool $condition,string $reason):void
{
    if(!$condition)throw new RuntimeException($reason);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
prepareDashboardTestSchema($db);
$direct=array_intersect(DirectOrderSales::PROVIDERS,['amazontr','mediamarkt']);
$company=(new Repository($db))->createCompany('FIESTA ANKASTRE',['Koçtaş',...array_keys($direct)]);
$admin=dashboardTestActor($db,'admin');
$clock=new DateTimeImmutable('now',new DateTimeZone('Europe/Istanbul'));
$date=$clock->format('Y-m-d');
$old=$clock->modify('-5 days')->format(DATE_ATOM);
$save=static function(string $provider,string $ref,string $at,?int $amount)use($db,$company):void{
    $row=['externalId'=>$ref,'createdAt'=>$at,'orders'=>1,'state'=>'SHIPPED','grossCents'=>$amount];
    $db->run('INSERT INTO recent_orders(company_id,provider,external_id,payload,updated) VALUES(?,?,?,?,?)',
        [$company,$provider,$ref,json_encode($row,JSON_THROW_ON_ERROR),gmdate('c')]);
};
foreach($direct as $provider){
    $key=DirectMarketplaceSyncAdapter::stateKey($company,$provider,'orders');
    $db->run('INSERT INTO application_preferences VALUES(?,?,1,0)',[$key,json_encode(['lastThrough'=>$clock->getTimestamp()])]);
    $save($provider,'older',$old,990000);
}
$at=$date.'T00:00:00+03:00';
$records=['sync_koctas'=>['startDate'=>$old,'watermark'=>$clock->format(DATE_ATOM)],
    'order_koctas'=>['createdAt'=>$at,'orders'=>1,'grossCents'=>12500,'cancelCents'=>0,'returnCents'=>0]];
foreach($records as $kind=>$payload){
    $db->run('INSERT INTO records(company_id,kind,payload,updated) VALUES(?,?,?,?)',
        [$company,$kind,json_encode($payload,JSON_THROW_ON_ERROR),gmdate('c')]);
}
$analytics=new SalesAnalytics($db);
$read=static fn(string $name)=>$analytics->report($admin,$company,$name,$date,$date,0,25,$clock)['totals'];
$totals=['Koçtaş'=>$read('Koçtaş')];
checkEmptySales($totals['Koçtaş']['salesTurnoverCents']===12500,'Confirmed order');
foreach($direct as $name=>$provider){
    $totals[$name]=$read($name);
    checkEmptySales($totals[$name]['orders']===0&&$totals[$name]['salesTurnoverCents']===null,'Empty update feed '.$name);
}
foreach($direct as $provider){
    $version=1;
    $orderKey=DirectMarketplaceSyncAdapter::stateKey($company,$provider,'orders');
    $db->run('UPDATE application_preferences SET preference_value=? WHERE preference_key=?',[json_encode(['lastThrough'=>$clock->getTimestamp(),'connectionVersion'=>$version]),$orderKey]);
    $reference=['connectionVersion'=>$version,'lastThrough'=>$clock->getTimestamp(),'comparison'=>['state'=>'healthy','total'=>0,'from'=>$old,'through'=>$clock->format(DATE_ATOM)]];
    $db->run('INSERT INTO application_preferences VALUES(?,?,1,0)',[DirectMarketplaceSyncAdapter::stateKey($company,$provider,'reconciliation'),json_encode($reference)]);
    $db->run('INSERT INTO application_preferences VALUES(?,?,1,0)',['direct_marketplace:'.$company.':'.$provider,'{}']);
}
$summary=TurnoverAmounts::ZERO;
TurnoverAmounts::add($summary,$totals['Koçtaş']);
foreach($direct as $name=>$provider){
    $verified=$read($name);
    checkEmptySales($verified['orders']===0&&$verified['salesTurnoverCents']===0&&$verified['returnCents']===($provider==='mediamarkt'?0:null),'Confirmed empty feed '.$name);
    TurnoverAmounts::add($summary,$verified);
}
checkEmptySales($summary['salesTurnoverCents']===12500,'Known daily turnover must survive verified empty channels');
$save('amazontr','missing',$at,null);
$unknown=$read(array_search('amazontr',$direct,true));
checkEmptySales($unknown['orders']===1&&$unknown['salesTurnoverCents']===null,'Order missing an amount must not count as zero');
echo "Empty sales turnover checks passed.\n";

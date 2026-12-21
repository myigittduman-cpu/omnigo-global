<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,DirectMarketplaceSyncAdapter,DirectOrderSales,MarketplaceSalesSummary,RecentOrderSchema,Repository,SalesAnalytics};

function verifyDirect(bool $ok,string $reason):void
{
    if(!$ok)throw new RuntimeException($reason);
}
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
RecentOrderSchema::install($db);
$repo=new Repository($db);
$names=array_keys(DirectOrderSales::PROVIDERS);
$company=$repo->createCompany('A',$names);
$other=$repo->createCompany('B',$names);
$clock=new DateTimeImmutable('2026-10-09T12:00:00+03:00');
$analytics=new SalesAnalytics($db);
$summary=new MarketplaceSalesSummary($db);
foreach(DirectOrderSales::PROVIDERS as $name=>$provider){
    $key=DirectMarketplaceSyncAdapter::stateKey($company,$provider,'orders');
    $state=['lastThrough'=>$clock->getTimestamp()];
    $db->run('INSERT INTO application_preferences VALUES(?,?,1,0)',[$key,json_encode($state)]);
    $channels=[['name'=>$name]];
    verifyDirect(!$summary->dashboard($company,$channels,'2026-10',$clock)['channels'][0]['available'],'No assumed history');
    foreach([[$company,'A','SHIPPED'],[$company,'B','CANCELED'],[$other,'A','SHIPPED']] as [$id,$ref,$status]){
        $order=['externalId'=>$ref,'createdAt'=>'2026-10-07T22:00:00+00:00','state'=>$status,'orders'=>1,
            'products'=>[['lineId'=>'1','sku'=>'ITEM','title'=>'Test','quantity'=>2]]];
        if($provider!=='ciceksepeti')$order['grossCents']=1000;
        $db->run('INSERT INTO recent_orders(company_id,provider,external_id,payload,updated) VALUES(?,?,?,?,?)',[$id,$provider,$ref,json_encode($order),gmdate('c')]);
    }
    $item=$summary->dashboard($company,$channels,'2026-10',$clock)['channels'][0];
    $day=$item['periods']['month'];
    verifyDirect($item['periods']['today']['salesTurnoverCents']===null,'Empty date has no confirmed amount');
    $empty=$analytics->report(['role'=>'admin'],$company,$name,'2026-10-09','2026-10-09');
    verifyDirect($empty['totals']['grossCents']===null&&$empty['totals']['salesTurnoverCents']===null,'Empty range has no confirmed amount');
    verifyDirect($day['orders']===2&&$day['salesOrders']===1&&$day['salesQuantity']===2,'Scoped cancellation');
    verifyDirect(!$item['refundsVerified']&&$day['amountCents']===null&&$day['returnCents']===null,'Missing refunds');
    $report=$analytics->report(['role'=>'admin'],$company,$name,'2026-10-08','2026-10-08');
    verifyDirect($report['totals']['orders']===2&&$report['totals']['netCents']===null,'Scoped analysis');
    verifyDirect($report['products'][0]['netCents']===null&&$report['products'][0]['netQuantity']===2,'No invented prices');
    verifyDirect($day['salesTurnoverCents']===($provider==='ciceksepeti'?null:1000)&&$day['salesTurnoverCents']===$report['totals']['salesTurnoverCents'],'Consistent turnover');
    $db->run('UPDATE application_preferences SET preference_value=? WHERE preference_key=?',[json_encode($state+['page'=>1,'through'=>$clock->getTimestamp()]),$key]);
    verifyDirect(!$summary->dashboard($company,$channels,'2026-10',$clock)['channels'][0]['available'],'Incomplete page');
}
echo "Direct sales reports passed.\n";

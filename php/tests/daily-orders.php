<?php declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,HttpError,OrderList,RecentOrderSchema,SalesCalendar};

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
RecentOrderSchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'First'),(2,'Second')");
$db->run('INSERT INTO company_profiles(company_id,payload) VALUES(1,?)',[json_encode(['workspacePolicy'=>['pages'=>['orders'=>'hidden']]])]);
$today=SalesCalendar::day('now');
$start=new DateTimeImmutable($today.' 00:00:00',new DateTimeZone('Europe/Istanbul'));
$date=$start->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM);
$insert=function(int $shop,string $channel,string $id,?int $cents,string $when,bool $recent=false)use($db){
    $value=json_encode(['externalId'=>$id,'createdAt'=>$when,'orders'=>1,'grossCents'=>$cents],JSON_THROW_ON_ERROR);
    if($recent)$db->run('INSERT INTO recent_orders(company_id,provider,external_id,payload,updated) VALUES(?,?,?,?,?)',[$shop,$channel,$id,$value,$when]);
    else $db->run('INSERT INTO records(company_id,kind,payload,updated) VALUES(?,?,?,?)',[$shop,'order_'.$channel,$value,$when]);
};
for($i=0;$i<19;$i++)$insert(1,'n11','row-'.$i,1003,$date);
$insert(1,'n11','row-0',99876,$date,true);
$insert(1,'n11','recent',125,$date,true);
$insert(1,'n11','yesterday',999,$start->modify('-1 second')->format(DATE_ATOM));
$insert(1,'n11','tomorrow',999,$start->modify('+1 day')->format(DATE_ATOM));
$insert(1,'amazontr','uncosted',null,$date);
$insert(1,'shopify','exclusive',500,$date);
$insert(2,'n11','other',775,$date,true);
$list=new OrderList($db);
$admin=['id'=>1,'role'=>'admin'];
$result=$list->dailyMarketplaceOrders($admin,1);
if($result!==['date'=>$today,'channels'=>[
    ['channel'=>'n11','orders'=>20,'grossCents'=>19182],['channel'=>'Amazon Türkiye','orders'=>1,'grossCents'=>null]
],'showAmounts'=>true])throw new RuntimeException('Daily orders mismatch');
if($list->dailyMarketplaceOrders($admin,2)['channels']!==[['channel'=>'n11','orders'=>1,'grossCents'=>775]])throw new RuntimeException('Company scope');
$active=['createdAt'=>$date,'orders'=>1,'externalId'=>'active','state'=>'SHIPPING','grossCents'=>14100];
$cancelled=['createdAt'=>$date,'orders'=>1,'externalId'=>'cancelled','state'=>'CANCELED','amazonRemainingCents'=>0];
foreach([$active,$cancelled,$cancelled+['grossCents'=>12500]] as $index=>$order){
    $order['externalId'].=$index;
    $db->run('INSERT INTO recent_orders(company_id,provider,external_id,payload,updated) VALUES(?,?,?,?,?)',
        [2,'amazontr',$order['externalId'],json_encode($order,JSON_THROW_ON_ERROR),$date]);
}
if($list->dailyMarketplaceOrders($admin,2)['channels'][0]!==['channel'=>'Amazon Türkiye','orders'=>3,'grossCents'=>14100])
    throw new RuntimeException('Unfulfilled cancellations must not add turnover or make a known daily total unknown.');
try{$list->dailyMarketplaceOrders(['id'=>2,'role'=>'client','company_id'=>1],1);}
catch(HttpError $error){if($error->getCode()===403){echo "Daily marketplace orders OK\n";return;}throw $error;}
throw new RuntimeException('Missing orders permission check');

<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/fixtures/dashboard-context.php';
use Omnigo\{Database,HttpError,MobilePushMessage,NotificationFeed,Repository,ShopifyNotification};

function check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
prepareDashboardTestSchema($db);
Omnigo\SupportSchema::migrate($db);
$repo=new Repository($db);
$excluded=$repo->createCompany('Vizyona');
$company=$repo->createCompany('Fixture',['n11']);
$admin=dashboardTestActor($db,'admin');
$client=dashboardTestActor($db,'client',$company);
$payload=['events'=>['payment_updated'],'operation'=>'approval_overdue','payoutChannel'=>'Shopify','payoutDate'=>'2026-12-20'];
$db->run("INSERT INTO order_notifications(company_id,provider,order_key,event_type,payload,created) VALUES(?,'portal',?,'operation',?,?)",[$company,hash('sha256','fixture'),json_encode($payload,JSON_THROW_ON_ERROR),gmdate('c')]);
$event=$db->one('SELECT * FROM order_notifications WHERE id=?',[$db->insertId()]);
$feed=(new NotificationFeed($db))->listing($admin['id'],$company,0,'all','all');
check(count($feed['items'])===1&&$feed['totalUnread']===1,'A Shopify reminder must remain visible and counted');
check(stripos($feed['items'][0]['message'],'shopify')===false,'The shared reminder is brand neutral');
$push=MobilePushMessage::create([],$event,'fixture');
check(stripos($push['body'],'shopify')===false&&str_contains($push['url'],'noticeId='.$event['id']),'Neutral push retains the scoped detail route');
$target=static fn(array $row)=>ShopifyNotification::destination($db,$admin,$company,$row);
check($target($event)===['view'=>'shopify','shopifySection'=>'payments','type'=>'operation'],'Payout destination without financial details');
$order=[...$event,'provider'=>'shopify','event_type'=>'order','payload'=>'{}'];
check($target($order)['shopifySection']==='orders','Shopify order destination');
check($target([...$order,'event_type'=>'operation','payload'=>'{"events":["cancelled"]}'])['type']==='order','Order changes use the same authorized section');
check($target([...$order,'event_type'=>'operation','payload'=>'{"events":["inventory_low"]}'])===null,'Unrelated operations keep their existing destination');
check($target([...$order,'provider'=>'n11'])===null,'Other orders keep their usual detail');
foreach([[$admin,$excluded],[$client,$company]] as [$user,$id]){
    try{ShopifyNotification::destination($db,$user,$id,[...$order,'company_id'=>$id]);throw new RuntimeException('Forbidden destination');}
    catch(HttpError $error){check(in_array($error->getCode(),[403,404],true),'Excluded store and missing grants are denied');}
}
$db->run("INSERT INTO audit(user_id,company_id,action,record_id,before_value,created) VALUES(?,?,'Hakediş silindi',42,?,?)",[$admin['id'],$company,'{"channel":"Shopify"}',gmdate('c')]);
$legacy=[...$event,'order_key'=>hash('sha256','admin-payment:'.$db->insertId()),'payload'=>'{"events":["payment_updated"],"operation":"deleted","targetId":42}'];
check($target($legacy)['shopifySection']==='payments','Old deletions resolve by exact audit reference');
check($target([...$legacy,'order_key'=>hash('sha256','unrelated')])===null,'Unrelated historical payments do not inherit the channel');
check($event===$db->one('SELECT * FROM order_notifications WHERE id=?',[$event['id']]),'Routing does not alter notification history');
echo "Shopify notification scope OK\n";

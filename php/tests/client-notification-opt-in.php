<?php
declare(strict_types=1);
use Omnigo\{CustomerNotificationPolicy,CustomerPermissions,CustomerInitialPolicy,CustomerPermissionCatalog,Database,DesktopClientNotifications,MobilePushMessage,NotificationAudience,NotificationFeed,NotificationSchema};
require dirname(__DIR__).'/bootstrap.php';
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
NotificationSchema::migrate($db); Omnigo\SupportSchema::migrate($db); Omnigo\ShipmentSchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'Bir'),(2,'İki')");
$db->run("INSERT INTO users VALUES(1,'a@test.invalid','Admin','x','admin',NULL),(2,'b@test.invalid','B','x','client',1),(3,'c@test.invalid','C','x','client',1),(4,'d@test.invalid','D','x','client',2)");
$admin=['id'=>1,'role'=>'admin'];
$client=['id'=>2,'role'=>'client','company_id'=>1];
function check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
$policy=CustomerInitialPolicy::template($db);
foreach(['orders','returns','inventory','shipments','deliveries','support'] as $page){
    $policy['pages'][$page]='shown';
    $policy['defaults'][$page]=array_fill_keys(CustomerPermissionCatalog::pages()[$page]['actions'],true);
}
$policy['notificationAudiences']['client']=array_replace(CustomerNotificationPolicy::DEFAULTS,['support'=>false,'deliveryAdded'=>true]);
$policy['notificationRecipients']=[1=>['newOrder'=>false],2=>['newOrder'=>true,'payments'=>false]];
$db->run('INSERT INTO company_profiles(company_id,payload) VALUES(1,?)',[json_encode(['workspacePolicy'=>$policy],JSON_THROW_ON_ERROR)]);
$permissions=new CustomerPermissions($db,1);
$before=$permissions->configuration(false);
foreach(CustomerNotificationPolicy::CLIENT_OPT_INS as $key)check(!$before['notificationAudiences']['client'][$key],"Legacy $key");
check(!$before['notificationAudiences']['client']['support']&&$before['notificationAudiences']['client']['deliveryAdded'],'Shared options changed');
check((array)$before['notificationRecipients']===[1=>['newOrder'=>false],2=>['payments'=>false]],'Overrides migrated incorrectly');
$settings=$before['notificationAudiences'];
$settings['client']=array_replace($settings['client'],array_fill_keys(CustomerNotificationPolicy::CLIENT_OPT_INS,true));
$permissions->save($admin,['version'=>$before['version'],'notificationAudiences'=>$settings,'userChanges'=>[]]);
$permissions=new CustomerPermissions($db,1);
$before=$permissions->configuration(false);
check(!$before['notificationAudiences']['client']['newOrder'],'Old editor opted users in');
$insert=function(string $type,array $data)use($db):array{
    $db->run('INSERT INTO order_notifications(company_id,provider,order_key,event_type,payload,created) VALUES(?,?,?,?,?,?)',[1,'n11',bin2hex(random_bytes(16)),$type,json_encode([...$data,'private'=>'REDACT_ME'],JSON_THROW_ON_ERROR),gmdate('c')]);
    return $db->one('SELECT * FROM order_notifications WHERE id=?',[$db->insertId()]);
};
$old=$insert('order',[]);
$permissions->save($admin,['version'=>$before['version'],'notificationClientOptIn'=>true,'notificationAudiences'=>$settings,'notificationRecipients'=>[3=>['newOrder'=>false]],'userChanges'=>[]]);
$active=new CustomerNotificationPolicy($db,$client,1);
$floors=['shipment'=>['order'=>17,'audit'=>90]];
foreach(['audit'=>90,'order'=>17] as $source=>$floor){
    $where=\Omnigo\ClientNotice::predicate($active,'kind','payload','id',$floors,1,$source);
    check(str_contains($where,"id>$floor AND kind='shipment'"),"Wrong shipment floor for $source");
}
check(!$active->permits($old),'Old event replayed');
$rows=[$insert('order',[]),$insert('user',['audience'=>'admin','operation'=>'reply'])];
foreach(['marketplace_import_started','marketplace_import_completed','marketplace_import_failed','inventory_low','inventory_restocked','inventory_adjusted','purchase_price_updated','cancelled','cancellation_requested','return_updated','delivery_added','shipment_added','dispatched','document_uploaded'] as $key){
    $rows[]=$insert('operation',['audience'=>'admin','events'=>[$key],'section'=>'orders']);
}
foreach($rows as $event){
    check(NotificationAudience::deliverable($db,$client,$event),'No delivery '.json_encode($event));
    check(!NotificationAudience::deliverable($db,['id'=>4,'company_id'=>2,'role'=>'client'],$event),'Cross-store access');
    $push=MobilePushMessage::create([],$event,'test','client');
    check(!str_contains(json_encode($push),'REDACT_ME')&&!str_contains($push['url'],'noticeId'),'Unsafe push');
}
check(!NotificationAudience::deliverable($db,['id'=>3,...array_diff_key($client,['id'=>true])],$rows[0]),'Personal exception lost');
check(!$active->permits($insert('operation',['events'=>['unknown'],'audience'=>'admin'])),'Unknown admin notice leaked');
$feed=(new NotificationFeed($db))->listing(2,1,0);
check(count($feed['items'])===count($rows)&&!str_contains(json_encode($feed),'REDACT_ME'),'Inbox leaked or missing events');
$desktop=(new DesktopClientNotifications($db))->arrivals($client,0);
check(count($desktop['items'])===count($rows)&&!str_contains(json_encode($desktop),'REDACT_ME'),'Desktop leaked or missing events');
$market=(new NotificationFeed($db))->listing(2,1,0,'all','client-marketplaces');
check(count($market['items'])===$feed['categoryCounts']['client-marketplaces']['all']&&count($market['items'])>0,'Incorrect marketplace counts');
foreach($market['items'] as $item)check($item['category']==='marketplaces','Unrelated notice in client marketplaces');
foreach($desktop['items'] as $item)check(Omnigo\DesktopNoticeFormat::supports($item,'client',true),'Desktop filtered out opted-in item');
check((new Omnigo\CustomerOrderNotifications($db,1))->enabled(Omnigo\CustomerOrderNotifications::DELIVERY_ADDED),'Delivery source lost its setting');
$profile=json_decode($db->one('SELECT payload FROM company_profiles WHERE company_id=1')['payload'],true);
$profile['workspacePolicy']['defaults']['orders']['viewCancelledRecords']=false;
$profile['workspacePolicy']['defaults']['orders']['documents']=false;
$profile['workspacePolicy']['defaults']['inventory']['viewPurchasePrice']=false;
$db->run('UPDATE company_profiles SET payload=? WHERE company_id=1',[json_encode($profile,JSON_THROW_ON_ERROR)]);
$restricted=new CustomerNotificationPolicy($db,$client,1);
foreach(['cancellation','documents','stockPurchasePrice'] as $option)check(!$restricted->enabled($option),"Missing action check $option");
echo "Client notification opt-in verified.\n";

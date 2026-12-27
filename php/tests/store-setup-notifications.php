<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{CustomerNotificationPolicy,Database,NotificationAudience,NotificationFeed,NotificationSchema,OrderNotifications,ShipmentSchema,StoreSetupRun,SupportSchema};

function setupCheck(bool $ok,string $message):void
{
    if(!$ok)throw new RuntimeException($message);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
NotificationSchema::migrate($db);
SupportSchema::migrate($db);
ShipmentSchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'Example'),(2,'Other')");
$db->run("INSERT INTO users VALUES(1,'first@example.test','First','hash','admin',NULL),(11,'other@example.test','Other','hash','admin',NULL),(2,'client@example.test','Client','hash','client',1)");
foreach([1,11,2] as $id){
    $db->run('INSERT INTO notification_devices(user_id,kind,device_key,credential_tag,session_token,expires,last_seen) VALUES(?,?,?,?,?,?,?)',
        [$id,'android','device-'.$id,'tag','session',time()+3600,time()]);
}
$notify=new ReflectionMethod(StoreSetupRun::class,'notify');
$plan=['initiatorId'=>11,'runId'=>str_repeat('a',32),'providers'=>['private'=>'sensitive']];
foreach(StoreSetupRun::EVENTS as $event){
    foreach([$plan,$plan,['initiatorId'=>2]+$plan,[]] as $attempt){
        $db->transaction(fn()=>$notify->invoke(null,$db,1,time(),$attempt,$event));
    }
}
$events=$db->all('SELECT * FROM order_notifications ORDER BY id');
setupCheck(count($events)===3,'A run has at most one notification per phase');
setupCheck(!str_contains(json_encode($events,JSON_THROW_ON_ERROR),'sensitive'),'Plan data leaked');
$devices=$db->all('SELECT d.user_id FROM push_deliveries p JOIN notification_devices d ON d.id=p.device_id');
setupCheck(array_column($devices,'user_id')===[11,11,11],'Only the initiating administrator should be queued');
foreach($db->all('SELECT id,role,company_id FROM users') as $user){
    $recipient=(int)$user['id']===11;
    foreach($events as $event){
        setupCheck(NotificationAudience::permits($user,$event)===$recipient,'Incorrect push audience');
        setupCheck(CustomerNotificationPolicy::recipient($db,$user,$event)===$recipient,'Incorrect detail access');
    }
    $page=(new NotificationFeed($db))->listing((int)$user['id'],1,0,'all','marketplaces');
    setupCheck($page['counts']['unread']===($recipient?3:0)&&count($page['items'])===($recipient?3:0),'Incorrect bell count');
    if($recipient)setupCheck(count(array_unique(array_column($page['items'],'message')))===3,'Phase titles must be distinct');
    if($user['role']==='admin'){
        $poll=(new OrderNotifications($db))->arrivals(0,true,true,true,$user);
        setupCheck(count($poll['items'])===($recipient?3:0),'Incorrect desktop audience');
    }
}
$notify->invoke(null,$db,1,time(),['initiatorId'=>1,'runId'=>str_repeat('b',32)],StoreSetupRun::STARTED);
setupCheck((new NotificationFeed($db))->listing(1,1,0)['counts']['all']===1,'New run must have an independent recipient');

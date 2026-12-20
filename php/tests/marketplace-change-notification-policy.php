<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{AdminNotificationInbox,CustomerNotificationPolicy,Database,HttpError,MarketplaceChangeNotice,MobileNotificationPolicy,
    NotificationFeed,NotificationSchema,NotificationState,OperationalNotifications,ShipmentSchema,SupportSchema};

function check(bool $condition,string $message):void {if(!$condition)throw new RuntimeException($message);}
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
NotificationSchema::migrate($db);SupportSchema::migrate($db);ShipmentSchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'Bir'),(2,'İki')");
$db->run("INSERT INTO users VALUES(1,'a@test.test','A','hash','admin',NULL),(2,'b@test.test','B','hash','client',1),(3,'c@test.test','C','hash','client',2)");
$users=array_column($db->all('SELECT id,role,company_id FROM users'),null,'id');
$db->run("INSERT INTO company_profiles(company_id,payload,version) VALUES(1,'{}',1)");
$preferences=static function(array $overrides=[])use($db):void{
    $profile=array_replace_recursive(['workspacePolicy'=>['pages'=>['inventory'=>'shown']]],$overrides);
    $db->run('UPDATE company_profiles SET payload=? WHERE company_id=1',[json_encode($profile,JSON_THROW_ON_ERROR)]);
};
$preferences();
$body=['events'=>[MarketplaceChangeNotice::EVENT],'section'=>'inventory','audience'=>'admin','auditId'=>67,'productTitle'=>'Test',
    'marketplaceChange'=>['companyId'=>1,'auditId'=>67,'provider'=>'n11','productKey'=>str_repeat('a',64),
        'sku'=>'ABC','title'=>'Test','status'=>'changed','fields'=>['Fiyat']]];
$insert=static function(array $payload)use($db):array{
    $db->run("INSERT INTO order_notifications(company_id,provider,order_key,event_type,payload,created) VALUES(1,'n11',?,'operation',?,?)",
        [bin2hex(random_bytes(32)),json_encode($payload,JSON_THROW_ON_ERROR),gmdate('c')]);
    return $db->one('SELECT * FROM order_notifications WHERE id=?',[$db->insertId()]);
};
$event=$insert($body);$id=(int)$event['id'];
$wrongAudience=$insert([...$body,'audience'=>'client']);
$wrongStore=$insert(array_replace_recursive($body,['marketplaceChange'=>['companyId'=>2]]));
$feed=new NotificationFeed($db);
$stocks=static fn():array=>$feed->listing(1,1,0,'all','stocks');
$allowed=static fn(array $row):bool=>CustomerNotificationPolicy::recipient($db,$users[1],$row);
check($stocks()['counts']['all']===1&&$stocks()['items'][0]['id']===$id&&$stocks()['items'][0]['category']==='stocks',
    'Only the valid notice belongs to stock.');
check($feed->listing(1,1,0,'all','marketplaces')['counts']['all']===0,'Marketplace and stock counters overlap.');
$global=(new AdminNotificationInbox($db))->listing($users[1],'all','stocks');
check($global['items'][0]['companyId']===1&&$global['counts']['unread']===1,'Global bell lost the store.');
check($allowed($event)&&!$allowed($wrongAudience)&&!$allowed($wrongStore)
    &&!(new CustomerNotificationPolicy($db,$users[1],2))->permits($event),'Invalid operation detail scope.');
$detail=(new OperationalNotifications($db))->detail(1,$id);
check($detail['marketplaceChange']===$body['marketplaceChange']&&!empty($detail['message']),'Missing product detail.');
check(!MobileNotificationPolicy::allows([],$event),'An inbox change triggered an interrupting notification.');
foreach([2=>1,3=>2] as $user=>$store){
    check(!$feed->listing($user,$store,0)['items']&&!CustomerNotificationPolicy::recipient($db,$users[$user],$event),
        'Customer received an admin notice.');
}
$state=new NotificationState($db);
try{$state->read(2,1,'operation',$id);throw new RuntimeException('Unauthorized read.');}
catch(HttpError $e){check($e->getCode()===404,'Wrong hidden notice response.');}
$state->read(1,1,'operation',$id);
check($stocks()['counts']['read']===1,'Admin could not read the notice.');
foreach([
    ['workspacePolicy'=>['pages'=>['inventory'=>'hidden']]],
    ['workspacePolicy'=>['notificationAudiences'=>['admin'=>['stock'=>false]]]],
    ['workspacePolicy'=>['notificationRecipients'=>[1=>['stockAdjusted'=>false]]]],
    ['notificationResume'=>[1=>['stockAdjusted'=>['order'=>$id]]]],
    ['notificationResume'=>[1=>['stock'=>['order'=>$id]]]],
] as $policy){
    $preferences($policy);
    check(!$stocks()['items']&&!$feed->listing(1,1,0)['items']&&!$allowed($event),'Muted stock event resurfaced in the list or detail.');
}
$next=$insert($body);
check($allowed($next)&&$stocks()['counts']['all']===1,'A fresh event was suppressed after resume.');
echo "Marketplace product changes: stock category, admin detail, store scope, quiet settings and resume passed.\n";

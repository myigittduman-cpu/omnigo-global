<?php
declare(strict_types=1);

use Omnigo\{CustomerInitialPolicy,CustomerNotificationPolicy,CustomerNotificationRecipients,CustomerPermissions,Database,HttpError,InventorySchema,ManagementRoutes,NotificationFeed,NotificationSchema,Security,ShipmentSchema,SupportSchema};

require dirname(__DIR__).'/bootstrap.php';
function verify(bool $ok,string $message):void{
    if(!$ok)throw new RuntimeException($message);
}
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
NotificationSchema::migrate($db);
SupportSchema::migrate($db);
ShipmentSchema::install($db);
$routes=new ManagementRoutes($db,[],new Security($db,[]));
$db->run("INSERT INTO companies VALUES(2,'TERZİOĞLU SHOP'),(4,'FIESTA ANKASTRE'),(7,'Other')");
$db->run("INSERT INTO users VALUES(1,'admin@test.invalid','Admin','x','admin',NULL),(2,'t@test.invalid','T','x','client',2),(4,'f@test.invalid','F','x','client',4),(7,'o@test.invalid','O','x','client',7)");
$users=array_column($db->all('SELECT id,role,company_id FROM users'),null,'id');
$newOrder=static function(int $company)use($db):int{
    $db->run("INSERT INTO order_notifications(company_id,provider,order_key,event_type,payload,created) VALUES(?,'n11',?,'order','{}',?)",[$company,bin2hex(random_bytes(6)),gmdate('c')]);
    return $db->insertId();
};
foreach([2,4,7] as $company){
    $client=$users[$company];
    $_GET['company']=(string)$company;
    foreach(['GET','PUT'] as $method){
        try{
            $routes->handle('/api/management/permissions',$method,$client);
            throw new RuntimeException("Client allowed to $method permission settings");
        }catch(HttpError $e){verify($e->getCode()===403,"Expected admin check on $method");}
    }
    $accounts=CustomerNotificationRecipients::accounts($db,$company);
    verify(array_map('intval',array_column($accounts,'id'))===[1,$company],'Recipient list crossed stores');
    $policy=CustomerInitialPolicy::template($db);
    $policy['pages']['orders']='hidden';
    $policy['defaults']['orders']['view']=false;
    $policy['defaults']['orders']['documents']=true;
    $policy['defaults']['orders']['upload']=true;
    $db->run('INSERT INTO company_profiles(company_id,payload) VALUES(?,?)',[$company,json_encode(['workspacePolicy'=>$policy],JSON_THROW_ON_ERROR)]);
    $permissions=new CustomerPermissions($db,$company);
    $cfg=$permissions->configuration(false);
    $before=$permissions->access($client);
    $past=$newOrder($company);
    $permissions->save($users[1],['version'=>$cfg['version'],'userChanges'=>[],'notificationClientOptIn'=>true,
        'notificationRecipients'=>[$company=>['newOrder'=>true,'documents'=>true]]]);
    $saved=new CustomerPermissions($db,$company);
    $after=$saved->access($client);
    verify($after['grants']===$before['grants']&&$after['pages']===$before['pages'],'Notification changes altered permissions');
    verify(!$saved->allows($client,'orders','upload')&&!$saved->allows($client,'orders','documents'),'Dormant actions exposed');
    $delivery=new CustomerNotificationPolicy($db,$client,$company);
    verify(!$delivery->enabled('documents'),'Missing document access');
    $overview=$company!==7;
    verify($delivery->enabled('newOrder')===$overview,'Wrong overview scope');
    $profile=json_decode($db->one('SELECT payload FROM company_profiles WHERE company_id=?',[$company])['payload'],true,32,JSON_THROW_ON_ERROR);
    $floors=$profile['notificationResume'][$company]??[];
    verify(($floors['newOrder']['order']??null)===($overview?$past:null),'Resume boundary mismatched effective access');
    verify(!isset($floors['documents']),'Dormant grant recorded as active');
    $next=$newOrder($company);
    $feed=(new NotificationFeed($db))->listing($company,$company,0,'all','client-marketplaces');
    verify(array_column($feed['items'],'id')===($overview?[$next]:[]),'Old orders replayed or other store widened');
}
echo "Store notification scope and resume boundaries verified.\n";

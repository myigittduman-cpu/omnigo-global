<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,AccountDirectorySchema,AccountSettingsSchema,AdminMfaSchema,PasswordAge,PortalAccessReadiness};

putenv('OMNIGO_WEBSITE_SITE_ONLY_CUSTOMERS=1');
putenv('OMNIGO_WEBSITE_CUSTOMER_ACCOUNTS={"1":4}');
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
AccountDirectorySchema::ensure($db);
AccountSettingsSchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'Sample')");
$db->run("INSERT INTO users VALUES(1,'admin@example.org','A','fixture','admin',NULL),
    (2,'missing','B','fixture','client',1),(3,'disabled','C','fixture','client',1),
    (4,'site','D','fixture','client',1)");
$db->run("INSERT INTO account_controls VALUES(3,0)");
$db->run("INSERT INTO sessions VALUES('old',1,'a',?),('ok',2,'b',?),('gone',1,'c',1)",[time()+120,time()+120]);
$config=['admin_mfa'=>true,'mail'=>['enabled'=>true,'key'=>base64_encode(random_bytes(32)),'from'=>'test@example.org']];
$first=PortalAccessReadiness::inspect($db,$config);
if(!$first['blockingConditions']||!in_array('admin_mfa_sessions',$first['missingTables'],true)
    ||$first['roles']['admin']['unknownAge']!==1) throw new RuntimeException('Missing prerequisites');
AdminMfaSchema::install($db);
$db->run("INSERT INTO admin_mfa_sessions VALUES('ok',2,?)",[time()+120]);
PasswordAge::record($db,1,'fixture');
PasswordAge::record($db,2,'fixture');
$issued=time()-365*86400;
$db->run('UPDATE user_preferences SET updated=?,payload=? WHERE user_id=2',[
    $issued,json_encode(['tag'=>hash('sha256','2|'.$issued.'|fixture')],JSON_THROW_ON_ERROR)
]);
$db->pdo->exec('PRAGMA query_only=ON');
$result=PortalAccessReadiness::inspect($db,$config);
if(!$result['blockingConditions']||!$result['mailConfigured']||$result['mailDeliveryVerified']||$result['missingTables']
    ||$result['roles']['admin']!==['active'=>1,'invalidEmail'=>0,'unknownAge'=>0,'expired'=>0,'unverifiedSessions'=>1]
    ||$result['roles']['client']!==['active'=>1,'invalidEmail'=>1,'unknownAge'=>0,'expired'=>1,'unverifiedSessions'=>0]
    ||preg_match('/fixture|example.org/',json_encode($result,JSON_THROW_ON_ERROR))) throw new RuntimeException('Unexpected counts');
echo "Portal access readiness passed.\n";

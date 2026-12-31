<?php
declare(strict_types=1);
use Omnigo\{Database,Security,LoginIdentity,WebsitePanel,WebsiteDomainLogin,WebsitePanelMember,HttpError};
if(PHP_SAPI!=='cli')exit(1);
$portal=$argv[1]??throw new InvalidArgumentException();
require $portal.'/bootstrap.php';
foreach(['WebsiteAccess','WebsiteSession','Security','WebsitePortalAvailability','WebsiteDeploymentSettings','WebsiteAccountScope','LoginIdentity'] as $name)require $portal.'/src/'.$name.'.php';
foreach(['WebsitePanelMember','WebsiteDomainLogin','WebsitePanel'] as $name)require __DIR__.'/../src/'.$name.'.php';
putenv('OMNIGO_WEBSITE_MANAGEMENT=1');
putenv('OMNIGO_WEBSITE_ENROLLED_COMPANIES=4,5');
putenv('OMNIGO_WEBSITE_LOGIN_DOMAINS={"5":{"host":"shop.example.org","store":"sample"}}');
function check(bool $ok):void{if(!$ok)throw new RuntimeException('Check failed');}
function denied(Closure $run):void{try{$run();throw new RuntimeException('Access was granted');}catch(HttpError $e){check(in_array($e->getCode(),[401,403],true));}}
try{
$db=new Database(['dsn'=>'sqlite::memory:']);
foreach(['companies(id INTEGER,name)','users(id INTEGER PRIMARY KEY,role,company_id INTEGER,password,email,name)','company_profiles(company_id INTEGER,payload)','user_preferences(user_id,profile_key,payload)','website_projects(company_id INTEGER,project_key,domain,published_version)','website_media(asset_key)','account_profiles(user_id,deleted_at)','account_controls(user_id INTEGER,active INTEGER)','login_attempts(attempt_key PRIMARY KEY,attempt_count,reset_at)','website_sessions(token PRIMARY KEY,user_id,csrf,expires)'] as $table)$db->run('CREATE TABLE '.$table);
$config=['origin'=>'https://portal.omnigoglobal.com','portal_role'=>'client','require_portal_mfa'=>false];
$reflection=new ReflectionClass(Security::class);
$security=$reflection->newInstanceWithoutConstructor();
foreach(['db'=>$db,'config'=>$config] as $field=>$value)$reflection->getProperty($field)->setValue($security,$value);
LoginIdentity::install($db);
WebsitePanelMember::install($db);
$owner=bin2hex(random_bytes(24));$member=bin2hex(random_bytes(24));
$db->run("INSERT INTO companies VALUES(4,'Fiesta Ankastre'),(5,'Sample')");
$db->run("INSERT INTO website_projects VALUES(4,'a','www.fiestaankastre.com',1),(5,'b','shop.example.org',1)");
$db->run("INSERT INTO users VALUES(36,'client',4,?,'owner@example.org','Owner')",[Security::hashPassword($owner)]);
LoginIdentity::save($db,36,'fiesta.webtest');
$db->run('INSERT INTO company_profiles VALUES(4,?)',[json_encode(['websiteAccountId'=>36])]);
$original=$db->one('SELECT password FROM users WHERE id=36');
WebsitePanelMember::provision($db,4,36,'fiestaankastre',Security::hashPassword($member));
check($original===$db->one('SELECT password FROM users WHERE id=36')&&!LoginIdentity::find($db,'auto','fiestaankastre'));
$panel=new WebsitePanel($db,$security,$config);
$auth=static function(array $body,int $company)use($panel):array{
 $_GET['store']=$company===4?'fiesta':'sample';
 return (new ReflectionMethod($panel,'authenticate'))->invoke($panel,$body);
};
$old=['identifier'=>'fiesta.webtest','password'=>$owner];
$new=['identifier'=>'fiestaankastre','password'=>$member];
check($auth($old,4)['company']===4);
check($auth($new,4)['company']===4);
denied(fn()=>$auth($new,5));
denied(fn()=>$auth(['identifier'=>'fiestaankastre','password'=>$owner],4));
denied(fn()=>$auth(['identifier'=>'fiesta.webtest','password'=>$member],4));
check(WebsiteDomainLogin::loginUrl($db,4)==='https://www.fiestaankastre.com/admin/login');
check(WebsiteDomainLogin::loginUrl($db,5)==='https://shop.example.org/admin/login');
$db->run('UPDATE website_projects SET published_version=NULL WHERE company_id=4');
check(WebsiteDomainLogin::loginUrl($db,4)===null);
$db->run('UPDATE website_panel_members SET active=0');
denied(fn()=>$auth($new,4));
check($auth($old,4)['company']===4);
$db->run('UPDATE website_panel_members SET active=1');
$db->run('INSERT INTO account_controls VALUES(36,0)');
denied(fn()=>$auth($new,4));
check((int)$db->one('SELECT count(*) n FROM website_sessions')['n']===3);
echo "PASS web identities, isolated passwords, store scope, publication, offboarding and owner control\n";
}catch(Throwable $e){echo get_class($e).' '.basename($e->getFile()).':'.$e->getLine()." ".$e->getMessage()."\n";exit(1);}

<?php
declare(strict_types=1);
namespace Omnigo;
if(PHP_SAPI!=='cli')exit(1);

final class PortalConfiguration
{
    public static function load(string $ignored):array{return ['portals'=>['admin'=>'https://admin.example.test']];}
}

function check(bool $condition,string $label):void
{
    if(!$condition)throw new \RuntimeException($label);
}

function denied(callable $action,int $status=403):void
{
    try{$action();}catch(HttpError $e){check($e->getCode()===$status,$e->getCode().' '.$e->getMessage());return;}
    throw new \RuntimeException('Unexpected access');
}

try{
    $portal=$argv[1]??throw new \InvalidArgumentException();
    $source=$argv[2]??dirname(__DIR__).'/src';
    require $portal.'/bootstrap.php';
    foreach(['LoginIdentity','AccountDirectoryRoutes','AccountDirectoryWriter','CustomerUserProvisioning','ManagementRoutes',
        'WebsitePanelMember','WebsiteDomainLogin','WebsitePanel','WebsiteOwnerAccess'] as $name){
        if(is_file($source.'/'.$name.'.php'))require_once $source.'/'.$name.'.php';
    }
    $_SERVER['HTTP_HOST']='admin.example.test';
    putenv('OMNIGO_WEBSITE_MANAGEMENT=1');
    putenv('OMNIGO_WEBSITE_ENROLLED_COMPANIES=4,5');
    putenv('OMNIGO_WEBSITE_LOGIN_DOMAINS={"5":{"host":"shop.example.test","store":"sample"}}');
    $db=new Database(['dsn'=>'sqlite::memory:']);
    $schema=file_get_contents($portal.'/tests/schema.sqlite.sql');
    if(!$schema)throw new \RuntimeException('Schema unavailable');
    $db->pdo->exec($schema);
    InventorySchema::install($db);ShipmentSchema::install($db);NotificationSchema::migrate($db);SupportSchema::migrate($db);
    AccountSettingsSchema::install($db);AccountDirectorySchema::ensure($db);AdminMfaSchema::install($db);ClientSessionOperator::install($db);
    WebsiteSchema::install($db);WebsitePanelMember::install($db);
    $db->run("INSERT INTO companies VALUES(4,'Fiesta Ankastre'),(5,'Example shop'),(6,'Other')");
    $db->run("INSERT INTO users VALUES(1,'owner@example.test','Owner','test','admin',NULL),(2,'admin@example.test','Manager','test','admin',NULL)");
    $db->run('INSERT INTO website_panel_owner VALUES(1,1)');
    $config=['origin'=>'https://portal.example.test','portal_role'=>'client','require_portal_mfa'=>false];
    $security=new Security($db,$config);
    $admin=['id'=>1,'role'=>'admin'];$other=['id'=>2,'role'=>'admin'];
    $access=new WebsiteOwnerAccess($db);
    $read=fn(int $store=4)=>$access->overview($admin,$store);
    $change=fn(array $body,int $store=4)=>$access->change($admin,$store,$body);
    $newCompany=(new Repository($db))->createCompany('Test müşteri',[]);
    check($newCompany>6&&WebsitePortalAvailability::adminWorkspace($db,$newCompany,$other),'new admin workspace');
    check($access->overview($other,$newCompany)['workspace']===['count'=>1,'published'=>0],'new private workspace');
    check(!WebsitePortalAvailability::adminWorkspace($db,$newCompany,['id'=>2,'role'=>'client']),'customer denied admin workspace');
    putenv('OMNIGO_WEBSITE_SEPARATE_LOGIN_COMPANIES='.$newCompany);
    check(!WebsitePortalAvailability::adminWorkspace($db,$newCompany,$other),'separate login preserved');
    putenv('OMNIGO_WEBSITE_SEPARATE_LOGIN_COMPANIES=');
    putenv('OMNIGO_WEBSITE_MANAGEMENT=0');
    check(!WebsitePortalAvailability::adminWorkspace($db,$newCompany,$other),'disabled management preserved');
    putenv('OMNIGO_WEBSITE_MANAGEMENT=1');
    $routes=new AccountDirectoryRoutes($db);
    $_GET=['webAccess'=>'1','company'=>'4'];
    check(WebsiteOwnerAccess::canManageAccounts($db,$other),'Omnigo admin can manage accounts');
    check(!$access->overview($other,4)['ownerTools']&&$read()['ownerTools'],'maintenance tools are separate');
    $_GET['operation']='backups';
    denied(fn()=>$routes->handle('/api/admin/users','GET',$other));
    unset($_GET['operation']);
    denied(fn()=>$access->overview(['id'=>999,'role'=>'admin'],4));
    denied(fn()=>$access->overview([...$other,'websiteOnly'=>true],4));
    denied(fn()=>$access->overview(['id'=>2,'role'=>'client'],4));
    $db->run("UPDATE users SET role='client' WHERE id=2");
    denied(fn()=>$access->overview($other,4));
    $db->run("UPDATE users SET role='admin' WHERE id=2");
    denied(fn()=>$routes->handle('/api/admin/users','POST',['id'=>1,'role'=>'client']));
    denied(fn()=>WebsiteOwnerAccess::protectAccount($db,$other,1));
    denied(fn()=>$access->overview([...$admin,'websitePanel'=>true],4));
    $_SERVER['HTTP_HOST']='portal.example.test';denied(fn()=>$read());
    $_SERVER['HTTP_HOST']='admin.example.test';
    check($read()['canCreate'],'primary availability');
    denied(fn()=>$read(777),404);
    $secret=fn()=>bin2hex(random_bytes(18)).'!';
    $pw=$secret();$old=$secret();
    $first=['action'=>'primary','name'=>'Test Primary','email'=>'first@example.test','username'=>'store.owner','password'=>$old];
    $access->change($other,4,$first);
    $change([...$first,'email'=>'other@example.test','username'=>'second.owner'],5);
    check($access->overview($other,5)['primary']['username']==='second.owner','admin reads other customer');
    denied(fn()=>$change($first),409);
    $owner=$read()['primary']['id'];
    denied(fn()=>WebsiteOwnerAccess::protectAccount($db,$other,$owner));
    $base=['owner'=>$owner,'storeVersion'=>'initial'];
    $create=$base+['action'=>'add','username'=>'store.reader','active'=>true,'level'=>'viewer','password'=>$pw];
    denied(fn()=>$access->change($other,4,$create));
    denied(fn()=>$change([...$create,'password'=>'xyz']),400);
    denied(fn()=>$change([...$create,'username'=>'store.owner']),409);
    denied(fn()=>$change([...$create,'level'=>'admin']),400);
    denied(fn()=>$change($create,5),409);
    $change($create);
    denied(fn()=>$change([...$create,'username'=>'STORE.READER']),409);
    denied(fn()=>LoginIdentity::save($db,2,'store.reader'),409);
    $row=$read()['members'][0];
    check(!$read(5)['members']&&!$read(5)['events']&&!$read(6)['primary'],'scope');
    $edit=$base+['action'=>'edit','username'=>$row['username'],'id'=>$row['id'],'revision'=>$row['revision'],'level'=>'orders','active'=>true];
    denied(fn()=>$change([...$edit,'owner'=>$read(5)['primary']['id']],5),404);
    $panel=new WebsitePanel($db,$security,$config);
    $companyDetails=new \ReflectionMethod($panel,'companyDetails');
    $db->run('INSERT INTO company_profiles(company_id,payload) VALUES(?,?)',[$newCompany,json_encode([
        'email'=>'store@example.test','phone'=>'555','notes'=>'internal','workspacePolicy'=>['private'=>true]
    ],JSON_THROW_ON_ERROR)]);
    $details=$companyDetails->invoke($panel,$newCompany);
    check($details===[['Mağaza','Test müşteri'],['Telefon','555'],['İletişim e-postası','store@example.test']],'only store contact fields');
    $db->run('UPDATE company_profiles SET payload=? WHERE company_id=?',['{"phone":"666"}',$newCompany]);
    check($companyDetails->invoke($panel,$newCompany)[1][1]==='666','profile updated on next read');
    check($companyDetails->invoke($panel,5)===[['Mağaza','Example shop']],'profile isolated by company');
    $auth=function(string $name,string $password,string $store='fiesta')use($panel){
        $_GET=['store'=>$store];
        return (new \ReflectionMethod($panel,'authenticate'))->invoke($panel,['identifier'=>$name,'password'=>$password]);
    };
    check($auth('store.reader',$pw)['company']===4,'web member login');
    check($auth('store.owner',$old)['company']===4,'primary login');
    denied(fn()=>$auth('store.reader',$pw,'sample'),401);
    $key=fn()=>WebsitePanelMember::sessionKey(['id'=>$owner,'company_id'=>4],WebsitePanelMember::storeKey($db,4,'sample'),WebsitePanelMember::byId($db,$row['id']));
    $before=$key();
    $change($edit);
    check($key()!==$before,'new level invalidates session');
    denied(fn()=>$change($edit),409);
    $update=fn(array $values)=>$change([...$edit,'revision'=>$read()['members'][0]['revision'],...$values]);
    $before=$key();
    $update(['action'=>'revoke']);check($key()!==$before,'single logout');
    $update(['active'=>false]);denied(fn()=>$auth('store.reader',$pw),401);
    $next=$secret();$update(['active'=>true,'username'=>'store.next','password'=>$next]);
    denied(fn()=>$auth('store.reader',$pw),401);denied(fn()=>$auth('store.next',$pw),401);
    check($auth('store.next',$next)['company']===4,'new credentials');
    $before=$key();$change($base+['action'=>'store','enabled'=>false]);
    denied(fn()=>$auth('store.owner',$old),401);denied(fn()=>$auth('store.next',$next),401);
    $change(['storeVersion'=>$read()['revision'],'owner'=>$owner,'action'=>'store','enabled'=>true]);
    check($key()!==$before,'no restored cookies');
    $before=$key();$change(['storeVersion'=>$read()['revision'],'owner'=>$owner,'action'=>'signout']);
    check($key()!==$before,'global logout');
    $primary=$read()['primary'];$reset=$secret();
    $second=$read(5)['primary'];
    $record=['action'=>'editPrimary','owner'=>$owner,'username'=>$primary['username'],'active'=>true,
        'name'=>'Deneme Hesabı','email'=>'account-check@example.test','revision'=>$primary['revision']];
    denied(fn()=>$change($record,5),409);
    denied(fn()=>$change([...$record,'email'=>'wrong']),400);
    denied(fn()=>$change([...$record,'email'=>$second['email']]),409);
    $access->change($other,4,$record);
    denied(fn()=>$change($record),409);
    $primary=$read()['primary'];
    check($primary['name']===$record['name']&&$primary['email']===$record['email'],'contact fields updated');
    check($read(5)['primary']===$second,'other store profile not changed');
    check($auth('store.owner',$old)['company']===4,'password retained on contact edit');
    $change(['action'=>'editPrimary','owner'=>$owner,'username'=>'store.renewed','password'=>$reset,'active'=>true,'revision'=>$primary['revision']]);
    check($auth('store.renewed',$reset)['company']===4,'primary password changed');
    check($read()['primary']['email']===$record['email'],'legacy form retains recovery address');
    check($auth('store.next',$next)['company']===4,'independent member');
    check($auth('second.owner',$old,'sample')['company']===5,'second store unchanged');
    foreach([$pw,$next,$reset,'password_hash','identity_hash'] as $value)check(!str_contains(json_encode($read(),JSON_THROW_ON_ERROR),$value),'secret exposed');
    foreach(['viewer','orders','editor','manager'] as $level){
        WebsitePanelMember::enforce($level,'manage','GET',null);
        foreach([['manage','PUT',null,'editor'],['manage/media','POST',null,'editor'],['manage/orders','PATCH',null,'orders'],
            ['manage','POST','orderEntry','orders'],['manage/publish','POST',null,null],['manage/export','GET',null,null],
            ['manage','PATCH','paytrSetup',null],['manage/domain','PUT',null,null],['manage','POST',null,null]] as [$name,$method,$desk,$required]){
            $run=fn()=>WebsitePanelMember::enforce($level,$name,$method,$desk);
            if($level==='manager'||$level===$required)$run();else denied($run);
        }
    }
    echo "PASS owner, legacy paths, roles, web sessions, account lifecycle, isolation, stale writes and redaction\n";
}catch(\Throwable $error){
    echo get_class($error).' '.basename($error->getFile()).':'.$error->getLine().' '.$error->getMessage()."\n";
    foreach(array_slice($error->getTrace(),0,4) as $frame)echo basename($frame['file']??'').':'.($frame['line']??0)."\n";
    exit(1);
}

<?php
declare(strict_types=1);
namespace Omnigo;

if(PHP_SAPI!=='cli')exit(1);
require dirname(__DIR__).'/bootstrap.php';

function assertWorkspace(bool $condition,string $message):void
{
    if(!$condition)throw new \RuntimeException($message);
}

function expectWorkspaceError(callable $action,int $code):void
{
    try{$action();}
    catch(HttpError $error){
        assertWorkspace($error->getCode()===$code,'Unexpected HTTP response');
        return;
    }
    throw new \RuntimeException('Expected a rejected operation');
}

try{
    $schema=file_get_contents(__DIR__.'/schema.sqlite.sql');
    if(!$schema)throw new \RuntimeException('SQLite schema unavailable');
    $db=new Database(['dsn'=>'sqlite::memory:']);
    $db->pdo->exec($schema);
    $repository=new Repository($db);
    $projects=new WebsiteProjects($db);
    putenv('OMNIGO_WEBSITE_MANAGEMENT=0');
    $existing=$repository->createCompany('Legacy shop',[]);
    putenv('OMNIGO_WEBSITE_MANAGEMENT=1');
    expectWorkspaceError(fn()=>$repository->createCompany('Incomplete installation',['n11']),503);
    assertWorkspace(count($db->all('SELECT id FROM companies'))===1&&!$db->all('SELECT id FROM records'),'Failed installation must roll back');
    WebsiteSchema::install($db);
    $first=$db->transaction(fn()=>$repository->createCompany('İlk Mağaza',['n11']));
    $second=$repository->createCompany('İkinci Mağaza',[]);
    $key=WebsiteWorkspaceProvisioning::ensure($db,$first);
    $other=WebsiteWorkspaceProvisioning::ensure($db,$second);
    assertWorkspace(is_string($key)&&is_string($other)&&$key!==$other,'Independent project keys');
    assertWorkspace(!$projects->listing($existing),'Do not backfill unrelated stores');
    $one=$projects->row($first,$key);
    $two=$projects->row($second,$other);
    assertWorkspace($one['domain_token']!==$two['domain_token'],'Independent proof tokens');
    foreach([[$one,'İlk Mağaza'],[$two,'İkinci Mağaza']] as [$row,$brand]){
        assertWorkspace($row['domain']===null&&$row['published_version']===null&&$row['published_payload']===null,'Only private drafts');
        $expected=WebsiteModel::blank();
        $expected['brand']=$brand;
        assertWorkspace(json_decode($row['payload'],false,32,JSON_THROW_ON_ERROR)==json_decode(json_encode($expected,JSON_THROW_ON_ERROR),false,32,JSON_THROW_ON_ERROR),'Store-specific blank site');
        expectWorkspaceError(fn()=>$projects->publicData($row['project_key']),404);
    }
    expectWorkspaceError(fn()=>$projects->row($second,$key),404);
    expectWorkspaceError(fn()=>WebsiteWorkspaceProvisioning::ensure($db,998),404);
    assertWorkspace(!$db->all('SELECT id FROM users')&&!$db->all('SELECT token FROM website_sessions'),'No implicit access');
    assertWorkspace(count($db->all('SELECT id FROM records WHERE company_id=?',[$first]))===1,'Preserve channel selection');
    $db->run('UPDATE website_projects SET version=3, published_version=2, published_payload=payload, domain=? WHERE project_key=?',['existing.example.test',$key]);
    $before=$projects->row($first,$key);
    assertWorkspace(WebsiteWorkspaceProvisioning::ensure($db,$first)===$key&&$projects->row($first,$key)===$before,'Retry must preserve the existing site');
    assertWorkspace(count($projects->listing($first))===1&&count($projects->listing($second))===1,'No duplicate projects');
    $db->run("CREATE TRIGGER refuse_site BEFORE INSERT ON website_projects BEGIN SELECT RAISE(ABORT,'offline'); END");
    try{
        $repository->createCompany('Incomplete shop',['n11']);
        throw new \RuntimeException('Expected a failed insert');
    }catch(\PDOException $error){
        if(!str_contains($error->getMessage(),'offline'))throw $error;
    }
    assertWorkspace(count($db->all('SELECT id FROM companies'))===3&&count($db->all('SELECT id FROM records'))===1,'Failure must roll back company and channels');
    assertWorkspace(!$db->pdo->inTransaction(),'No lingering transaction');

    // Exercise the actual store creation path as well as the repository entry point.
    $portal=new Database(['dsn'=>'sqlite::memory:']);
    $portal->pdo->exec($schema);
    InventorySchema::install($portal);
    AccountSettingsSchema::install($portal);
    WebsiteSchema::install($portal);
    $portal->run("INSERT INTO users VALUES(1,'admin@example.test','Admin','test','admin',NULL)");
    $admin=['id'=>1,'role'=>'admin'];
    $newStore=CustomerOnboarding::create($portal,$admin,'Mağaza Örneği',null);
    $sites=(new WebsiteProjects($portal))->listing($newStore);
    assertWorkspace(count($sites)===1&&$sites[0]['brand']==='Mağaza Örneği'&&$sites[0]['publishedVersion']===null,'Customer onboarding must prepare one private site');
    $profile=$portal->one('SELECT payload FROM company_profiles WHERE company_id=?',[$newStore]);
    assertWorkspace($profile&&!isset(json_decode($profile['payload'],true,32,JSON_THROW_ON_ERROR)['websiteAccountId']),'Account assignment is explicit');
    assertWorkspace(count($portal->all('SELECT id FROM users'))===1,'No user created by onboarding');
    assertWorkspace(WebsiteCommonOrders::projects($portal,$newStore)===[$sites[0]['key']],'Read common web orders for new customers');
    assertWorkspace(WebsiteCommonOrders::projects($portal,$newStore+1)===[],'Other companies cannot read orders');
    assertWorkspace(!WebsiteOrderStock::enabled($sites[0]['key']),'No stock reservation side effect');
    $management=new CustomerManagement($portal);
    $current=$management->profile($newStore,true);
    $management->saveProfile($admin,$newStore,['name'=>'Yeni unvan','version'=>$current['version'],'websiteWorkspaceKey'=>str_repeat('f',32)]);
    assertWorkspace(WebsiteCommonOrders::projects($portal,$newStore)===[$sites[0]['key']],'Profile cannot overwrite order binding');
    $portal->run('INSERT INTO website_orders(project_key,order_key,request_id,request_hash,method,status,total_cents,payload,created,updated) VALUES(?,?,?,?,?,?,?,?,?,?)',[
        $sites[0]['key'],str_repeat('b',24),str_repeat('c',32),str_repeat('d',64),'transfer','paid',12500,'{}',gmdate('c'),gmdate('c')
    ]);
    $source=WebsiteCommonOrders::source($portal,'records',WebsiteCommonOrders::projects($portal,$newStore));
    $readOrder=static fn(int $id)=>$portal->one("SELECT payload FROM $source WHERE company_id=? AND kind='order_website'",[$id]);
    assertWorkspace($readOrder($newStore+1)===null,'Order source isolation');
    assertWorkspace(json_decode($readOrder($newStore)['payload'],true,32,JSON_THROW_ON_ERROR)['grossCents']===12500,'Shared order amount');
    $portal->run("UPDATE website_orders SET status='cancelled' WHERE project_key=?",[$sites[0]['key']]);
    assertWorkspace(json_decode($readOrder($newStore)['payload'],true,32,JSON_THROW_ON_ERROR)['cancelCents']===12500,'Updated order status reflected without copying');
    $portal->run("CREATE TRIGGER refuse_profile BEFORE INSERT ON company_profiles BEGIN SELECT RAISE(ABORT,'profile unavailable'); END");
    try{
        CustomerOnboarding::create($portal,$admin,'İptal edilen mağaza',null);
        throw new \RuntimeException('Expected a profile failure');
    }catch(\PDOException $error){
        if(!str_contains($error->getMessage(),'profile unavailable'))throw $error;
    }
    assertWorkspace(count($portal->all('SELECT id FROM companies'))===1&&count($portal->all('SELECT project_key FROM website_projects'))===1,'A later failure must not leave an orphaned site');
    echo "PASS private web provisioning, isolation, idempotence, account separation and rollback\n";
}catch(\Throwable $error){
    fwrite(STDERR,get_class($error).' '.basename($error->getFile()).':'.$error->getLine().' '.$error->getMessage()."\n");
    exit(1);
}

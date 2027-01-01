<?php
declare(strict_types=1);

use Omnigo\{AccountDirectory,AccountDirectorySchema,AdministrationHistory,AdminMonthClosing,AdminNotificationInbox,
    AssistantSales,ChatAccess,ChatSchema,ChatStore,ConnectionHealth,CustomerManagement,CustomerOnboarding,
    CustomerPermissionBatch,Database,HttpError,InboxRepository,LoginIdentity,MonthlyClosingReport,NotificationSchema,
    OrderNotifications,PortalCompanies,ReportingService,Repository,Security,ShipmentSchema,SupportSchema,SystemHealth,
    TransferSnapshot,WebsiteAccountScope};

require dirname(__DIR__).'/bootstrap.php';
function check(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
}
function blocked(callable $call,int $code=404): void {
    try { $call(); }
    catch (HttpError $error) { check($error->getCode()===$code,$error->getMessage()); return; }
    throw new RuntimeException('Missing visibility check');
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
AccountDirectorySchema::ensure($db);
LoginIdentity::install($db);
NotificationSchema::migrate($db);
ShipmentSchema::install($db);
SupportSchema::migrate($db);
ChatSchema::install($db);
$repo=new Repository($db);
$admin=['id'=>1,'role'=>'admin','company_id'=>null];
$real=$repo->createCompany('Test Teknoloji',[]);
$client=['id'=>2,'role'=>'client','company_id'=>$real];
$security=new Security($db,[]);
$ids=static fn(array $rows):array=>array_map('intval',array_column($rows,'id'));
$probes=[];
foreach (['Minute DNS','Auto DNS','Web','SS','Next-Stage 2'] as $source) {
    $name='Omnigo '.$source.' Test '.bin2hex(random_bytes(6));
    $test=$repo->createCompany($name,[]);
    $probes[]=$test;
    check(PortalCompanies::isProbe($name)&&PortalCompanies::find($db,$test)===null,'Reserved from first insert');
    check($ids(PortalCompanies::forUser($db,$admin))===[$real],'Initial store list');
    blocked(fn()=>CustomerOnboarding::create($db,$admin,$name,null),400);
    blocked(fn()=>(new CustomerManagement($db))->saveProfile($admin,$real,['name'=>$name,'version'=>0]),400);
}
$web=$repo->createCompany('Omnigo Web Test',[]);
$empty=$repo->createCompany('Omnigo Test 12345678901z',[]);
$expected=[$real,$web,$empty];
$testClient=['id'=>3,'role'=>'client','company_id'=>$test];
foreach ([1=>null,2=>$real,3=>$test,4=>$web] as $id=>$company) {
    $db->run('INSERT INTO users VALUES(?,?,?,?,?,?)',[$id,"user$id@example.invalid","User $id",'unused',$id===1?'admin':'client',$company]);
}
foreach ([3=>$test,4=>$web] as $id=>$company) {
    $db->run('INSERT INTO company_profiles(company_id,payload) VALUES(?,?)',[$company,json_encode(['websiteAccountId'=>$id],JSON_THROW_ON_ERROR)]);
    $db->run('INSERT INTO audit(user_id,company_id,action,created) VALUES(1,?,?,?)',[$company,'Müşteri kullanıcısı oluşturuldu ve yetkileri tanımlandı',gmdate('c')]);
    $db->run('INSERT INTO account_audit(actor_id,target_id,action,created) VALUES(1,?,?,?)',[$id,'Created',time()]);
}
check(WebsiteAccountScope::matches($db,$testClient),'Provisioning identity preserved');
check($ids(PortalCompanies::forUser($db,$admin))===$expected,'Unconnected, site-only and empty customers visible');
check($ids(PortalCompanies::forUser($db,$client))===[$real]&&!PortalCompanies::forUser($db,$testClient),'Tenant isolation');
check($ids(PortalCompanies::all($db,limit:2,offset:1))===[$web,$empty],'Filter before pagination');
check($security->company($client,$real)===$real,'Customer access');
blocked(fn()=>$security->company($admin,$test));
blocked(fn()=>$security->company($testClient,$test));
blocked(fn()=>$security->company($client,$test),403);
blocked(fn()=>$security->company($client,$web),403);
$accounts=new AccountDirectory($db);
$page=$accounts->listing($admin,['pageSize'=>3]);
check($page['total']===3&&$page['pageCount']===1&&$ids($page['items'])===[4,2,1],'Accounts counted before pagination');
check(count($page['companies'])===3&&!in_array($test,$ids($page['companies']),true),'Account selector');
check($accounts->listing($admin,['q'=>'user3'])['total']===0,'Account search');
blocked(fn()=>$accounts->row(3));
check(count((new AdministrationHistory($db))->listing($admin)['items'])===2,'Both audit projections');
check($ids((new CustomerPermissionBatch($db))->targets($admin))===$expected,'Permission editor');

$db->run("INSERT INTO jobs(company_id,provider,state,next_run) VALUES(?,'n11','failed',0)",[$test]);
$db->run("INSERT INTO order_notifications(company_id,provider,order_key,event_type,payload,created) VALUES(?,'n11','probe','order','{}',?)",[$test,gmdate('c')]);
check(!(new OrderNotifications($db))->arrivals(0)['items'],'Desktop alert');
$db->run("INSERT INTO notification_states(user_id,company_id,event_type,event_id,is_read,dismissal_id,dismissed_at) VALUES(1,?,'order',1,1,'hidden',?)",[$test,gmdate('c')]);
$bell=(new AdminNotificationInbox($db))->listing($admin,'all','all');
check($bell['undoId']===null&&!$bell['items']&&!$bell['totalUnread']&&array_keys((array)$bell['through'])===$expected,'Bell counts');
$inbox=new InboxRepository($db);
$thread=['id'=>'question','title'=>'Item','updated'=>gmdate('c'),'questionStatus'=>0,'replyNeeded'=>true,'recipients'=>[],
    'entities'=>[],'messages'=>[['id'=>'message','sender'=>'CUSTOMER_USER','body'=>'Question','created'=>gmdate('c'),'attachments'=>0]]];
$inbox->save($test,$thread,'pazarama');
$inbox->save($real,$thread,'pazarama');
$summary=$inbox->summary(1,pageSize:10,table:true);
check($summary['total']===1&&$summary['waitingCount']===1&&$summary['unreadCount']===1&&$summary['items'][0]['companyId']===$real,'Question counters');
foreach ([$test,null] as $i=>$company) {
    $db->run("INSERT INTO chat_threads(identity_key,company_id,title,kind,created,updated) VALUES(?,?,'Group','group',0,0)",["key$i",$company]);
    $db->run('INSERT INTO chat_members(thread_id,user_id) VALUES(?,1)',[$db->insertId()]);
}
check(count((new ChatStore($db))->overview($admin)['threads'])===1,'Admin thread preserved');
blocked(fn()=>(new ChatAccess($db))->thread($admin,1));
$health=(new SystemHealth($db,__DIR__))->inspect();
check(array_column($health['checks'],'state','id')['transfers']==='healthy','Failed probe jobs excluded');
$transfers=TransferSnapshot::collect($db);
check($transfers['complete']&&array_keys($transfers['stores'])===$expected,'Transfer report and queue agree');
blocked(fn()=>(new ConnectionHealth($db))->report($admin,0,$test));
$today=gmdate('Y-m-d');
blocked(fn()=>$repo->dashboard($admin,$test,substr($today,0,7)));
blocked(fn()=>(new AdminMonthClosing($db))->report($admin,$test,substr($today,0,7),true));
blocked(fn()=>(new MonthlyClosingReport($db))->report($admin,$test,substr($today,0,7)));
blocked(fn()=>(new ReportingService($db))->report($admin,$test,$today,$today));
check((new AssistantSales($db))->answer($admin,$test,'summary','')==='','AI direct report');
$comparison=(new AssistantSales($db))->answer($admin,$real,'compare','');
check(str_contains($comparison,'Test Teknoloji')&&!str_contains($comparison,$name),'AI comparison');
check(count($db->all('SELECT id FROM companies'))===count($expected)+count($probes),'No tenant removed');
check(count($db->all('SELECT id FROM audit'))===2&&count($db->all('SELECT id FROM account_audit'))===2,'Audit history preserved');
// The first three real stores have no channels and still count towards the page boundary.
$normal=[];
for ($index=0;$index<18;++$index) {
    if ($index===15) $repo->createCompany('Omnigo Web Test 123456abcdef');
    $normal[]=$repo->createCompany('Store '.$index,['n11']);
}
$connections=new ConnectionHealth($db);
$first=$connections->report($admin);
$last=$connections->report($admin,1);
check($first['hasMore']&&!$last['hasMore'],'Real stores determine the last page');
check(array_column($first['items'],'companyId')===array_slice($normal,0,17),'No test channel on page one');
check(array_column($last['items'],'companyId')===array_slice($normal,17),'Last real store preserved');
echo "Portal company isolation OK\n";

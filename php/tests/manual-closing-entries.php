<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{AdminMonthClosing,Database,FinanceSchema,FinanceStore,FiestaWebOrders,HttpError,
    ManualClosingEntries,ReportingRoutes,Security,WebsiteSchema};

function verifyEntry(bool $ok,string $message):void
{
    if(!$ok)throw new RuntimeException($message);
}
function entryError(int $status,callable $call):void
{
    try{$call();}catch(HttpError $error){
        verifyEntry($status===$error->getCode(),'Unexpected status: '.$error->getCode().' for '.$status);
        return;
    }
    throw new RuntimeException('Expected HTTP '.$status);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$schema=file_get_contents(__DIR__.'/schema.sqlite.sql');
if($schema===false)throw new RuntimeException('Missing SQLite test fixture');
$db->pdo->exec($schema);
WebsiteSchema::install($db);
$db->run("INSERT INTO companies(id,name) VALUES(2,'Other'),(4,'Test')");
$db->run("INSERT INTO users(id,email,name,password,role) VALUES(1,'test@example.invalid','Test','-','admin')");
$admin=['id'=>1,'role'=>'admin','csrf'=>'fixture'];
$client=['id'=>2,'company_id'=>4,'role'=>'client'];
$web=$admin+['websiteOnly'=>true];
$routes=new ReportingRoutes($db,new Security($db,[]));
$endpoint='/api/admin/month-closing/entries';
entryError(403,fn()=>$routes->handle($endpoint,'POST',$client));
entryError(403,fn()=>$routes->handle($endpoint,'POST',$web));
entryError(405,fn()=>$routes->handle($endpoint,'GET',$admin));
entryError(405,fn()=>$routes->handle('/api/admin/month-closing','POST',$admin));
unset($_SERVER['HTTP_X_CSRF_TOKEN']);
entryError(403,fn()=>$routes->handle($endpoint,'POST',$admin));

$clock=new DateTimeImmutable('2027-01-01T21:15:00Z');
$input=['companyId'=>4,'month'=>'2027-01','channel'=>FiestaWebOrders::LABEL,'amountCents'=>1200,
    'note'=>'  Örnek kayıt  ','requestId'=>'51ba283f-f732-4e20-84d5-ba00ad5521bc'];
$service=new ManualClosingEntries($db);
$save=static fn(array $changes=[])=>$service->save($admin,4,array_replace($input,$changes),$clock);
verifyEntry($service->entries(4,'2027-01-01','2027-01-31')===[],'An old installation can still read reports');
entryError(503,fn()=>$save());
FinanceSchema::install($db);
$store=new FinanceStore($db);
$store->writeState(4,'payout_adjustments',['existing'=>true],null);
$store->writeState(2,'payout_adjustments',['existing'=>true],null);
$unrelated=$store->state(4,'payout_adjustments');
$stamp='2027-01-01T08:00:00+00:00';
$db->run('INSERT INTO website_projects (project_key,company_id,payload,domain_token,created,updated) VALUES(?,?,?,?,?,?)',
    [FiestaWebOrders::PROJECT,4,'{}','test',$stamp,$stamp]);
foreach(['paid','awaiting_transfer','cancelled'] as $key=>$status){
    $db->run('INSERT INTO website_orders (project_key,order_key,request_id,request_hash,method,status,total_cents,payload,created,updated) VALUES(?,?,?,?,?,?,?,?,?,?)',
        [FiestaWebOrders::PROJECT,(string)$key,(string)$key,'hash','eft',$status,5000,'{}',$stamp,$stamp]);
}
$snapshot=static fn()=>[$db->all('SELECT * FROM website_orders'),$db->all('SELECT * FROM records'),$db->all('SELECT * FROM finance_entries')];
$before=$snapshot();
foreach([$client,$web,$admin+['company_id'=>2]] as $actor){
    entryError(403,fn()=>$service->save($actor,4,$input,$clock));
}
foreach([['companyId'=>2],['amountCents'=>0],['amountCents'=>-1],['amountCents'=>'1'],['amountCents'=>1.2],
    ['amountCents'=>100000000001],['month'=>'2026-12'],['month'=>'2027-02'],['month'=>'2027-13'],['month'=>null],
    ['channel'=>'n11'],['channel'=>null],['note'=>" \t\n "],['note'=>"\u{200B}"],['note'=>str_repeat('ş',501)],
    ['requestId'=>'anything'],['requestId'=>'51ba283f-f732-3e20-84d5-ba00ad5521bc']] as $change){
    entryError(400,fn()=>$save($change));
}
entryError(409,fn()=>$save(['amountCents'=>5001]));
// A failed audit must roll back the ledger and leave the request eligible for retry.
$db->pdo->exec("CREATE TEMP TRIGGER fail_test_audit BEFORE INSERT ON audit BEGIN SELECT RAISE(ABORT,'test failure'); END");
entryError(503,fn()=>$save());
verifyEntry($store->state(4,'manual_closing')===null,'Audit failure rolls back the financial write');
$db->pdo->exec('DROP TRIGGER fail_test_audit');
verifyEntry($save()===['ok'=>true],'Create manual entry');
verifyEntry($save(['requestId'=>strtoupper($input['requestId'])])===['ok'=>true],'Idempotent retry');
entryError(409,fn()=>$save(['amountCents'=>100]));
$otherId='51ba283f-f732-4e20-84d5-ba00ad5521bd';
verifyEntry($save(['requestId'=>'51ba283f-f732-4e20-84d5-ba00ad5521bf'])===['ok'=>true],
    'A new request may add another entry with identical amount, note and time');
entryError(409,fn()=>$save(['requestId'=>$otherId,'amountCents'=>2601]));
entryError(409,fn()=>$service->save($admin,4,array_replace($input,['month'=>'2027-02']),new DateTimeImmutable('2027-02-02T12:00:00Z')));
$rows=$service->entries(4,'2027-01-02','2027-01-02');
verifyEntry(count($rows)===2&&$rows[0]['note']==='Örnek kayıt'&&$rows[0]['date']==='2027-01-02'
    &&$rows[0]['createdAt']==='2027-01-02T00:15:00+03:00'&&$rows[0]['amountCents']===1200,'Local date and normalized note');
verifyEntry(!isset($rows[0]['actor'])&&!isset($rows[0]['requestId']),'No internal identifiers');
verifyEntry($service->entries(2,'2027-01-01','2027-01-31')===[],'Company isolation');
verifyEntry($service->entries(4,'2026-12-15','2027-01-01')===[],'Previous date excluded');
entryError(400,fn()=>$service->entries(4,'2027-01-03','2027-01-02'));
entryError(400,fn()=>$service->entries(4,'2027-02-29','2027-03-01'));
$later=new DateTimeImmutable('2027-02-01T14:00:00+03:00');
$past=array_replace($input,['requestId'=>$otherId,'amountCents'=>2600,'note'=>str_repeat('ç',500)]);
verifyEntry($service->save($admin,4,$past,$later)===['ok'=>true],'Can exhaust the remaining balance');
verifyEntry($service->save($admin,4,$input,$later)===['ok'=>true],'A replay in a later month retains the original date');
verifyEntry(count($service->entries(4,'2027-01-31','2027-02-28'))===1,'Past month entry lands on the final day');
entryError(409,fn()=>$save(['requestId'=>'51ba283f-f732-4e20-84d5-ba00ad5521be','amountCents'=>1]));
$closing=(new AdminMonthClosing($db))->report($admin,4,'2027-01',true,$later);
verifyEntry(count($closing['manualEntries'])===3&&$closing['stats']['panel']===5000&&$closing['stats']['revenue']===0,
    'Administrator summary deducts manual entries exactly once');
$customer=AdminMonthClosing::forStore($closing);
verifyEntry(!isset($customer['manualEntries'])&&!isset($customer['stats']['panel'])&&$customer['stats']['revenue']===5000,
    'Customer summary excludes operator adjustments');
verifyEntry(count($db->all('SELECT id FROM audit WHERE company_id=4'))===3,'One audit per successful write');
verifyEntry($snapshot()===$before&&$store->state(4,'payout_adjustments')===$unrelated,'No operational records or other feeds changed');
verifyEntry($store->state(2,'manual_closing')===null,'No write into a different company');
$db->run("UPDATE finance_sync SET payload='invalid' WHERE company_id=4 AND provider='manual_closing'");
entryError(503,fn()=>$service->entries(4,'2027-01-01','2027-01-31'));
entryError(503,fn()=>$save());
verifyEntry($store->state(4,'manual_closing')['payload']==='invalid','Never overwrite unreadable entries');
echo "Manual month closing entries OK\n";

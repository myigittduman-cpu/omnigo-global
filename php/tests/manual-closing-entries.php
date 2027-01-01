<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{AdminMonthClosing,Database,FinanceSchema,FinanceStore,FiestaWebOrders,HttpError,
    ManualClosingEntries,MonthlyClosingReport,ReportingRoutes,Security,WebsiteSchema};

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
$db->run("INSERT INTO companies(id,name) VALUES(2,'Other'),(4,'FIESTA ANKASTRE')");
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
$input=['companyId'=>4,'month'=>'2027-01','channel'=>FiestaWebOrders::LABEL,'orderNumber'=>'  web-00.1_a/01  ','amountCents'=>1200,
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
        [FiestaWebOrders::PROJECT,$status==='paid'?'WEB-PAID-001':'UNPAID-'.$key,'REQUEST-'.$key,'hash','eft',$status,5000,'{}',$stamp,$stamp]);
}
$snapshot=static fn()=>[$db->all('SELECT * FROM website_orders'),$db->all('SELECT * FROM records'),$db->all('SELECT * FROM finance_entries')];
$before=$snapshot();
foreach([$client,$web,$admin+['company_id'=>2]] as $actor){
    entryError(403,fn()=>$service->save($actor,4,$input,$clock));
}
foreach([['companyId'=>2],['amountCents'=>0],['amountCents'=>-1],['amountCents'=>'1'],['amountCents'=>1.2],
    ['amountCents'=>100000000001],['month'=>'2026-12'],['month'=>'2027-02'],['month'=>'2027-13'],['month'=>null],
    ['orderNumber'=>null],['orderNumber'=>1234],['orderNumber'=>[]],['orderNumber'=>'  '],['orderNumber'=>'-./_'],
    ['orderNumber'=>"A\0"],['orderNumber'=>'A Ç'],['orderNumber'=>'A B'],['orderNumber'=>'#1'],['orderNumber'=>str_repeat('1',81)],
    ['channel'=>'n11'],['channel'=>null],['note'=>" \t\n "],['note'=>"\u{200B}"],['note'=>str_repeat('ş',501)],
    ['requestId'=>'anything'],['requestId'=>'51ba283f-f732-3e20-84d5-ba00ad5521bc']] as $change){
    entryError(400,fn()=>$save($change));
}
entryError(400,fn()=>$service->save($admin,4,array_diff_key($input,['orderNumber'=>true]),$clock));
// A failed audit must roll back the ledger and leave the request eligible for retry.
$db->pdo->exec("CREATE TEMP TRIGGER fail_test_audit BEFORE INSERT ON audit BEGIN SELECT RAISE(ABORT,'test failure'); END");
entryError(503,fn()=>$save());
verifyEntry($store->state(4,'manual_closing')===null,'Audit failure rolls back the financial write');
$db->pdo->exec('DROP TRIGGER fail_test_audit');
verifyEntry($save()===['ok'=>true],'Create manual entry');
verifyEntry($save(['requestId'=>strtoupper($input['requestId']),'orderNumber'=>'WEB-00.1_A/01'])===['ok'=>true],'Idempotent retry');
entryError(409,fn()=>$save(['amountCents'=>100]));
entryError(409,fn()=>$save(['orderNumber'=>'DIFFERENT']));
$otherId='51ba283f-f732-4e20-84d5-ba00ad5521bd';
verifyEntry($save(['requestId'=>'51ba283f-f732-4e20-84d5-ba00ad5521bf','orderNumber'=>'0'])===['ok'=>true],
    'A different order may have the same amount, note and time');
entryError(409,fn()=>$save(['requestId'=>$otherId,'orderNumber'=>'WeB-00.1_A/01','amountCents'=>2601]));
entryError(409,fn()=>$service->save($admin,4,array_replace($input,['month'=>'2027-02']),new DateTimeImmutable('2027-02-02T12:00:00Z')));
$rows=$service->entries(4,'2027-01-02','2027-01-02');
verifyEntry(count($rows)===2&&$rows[0]['note']==='Örnek kayıt'&&$rows[0]['date']==='2027-01-02'
    &&$rows[0]['createdAt']==='2027-01-02T00:15:00+03:00'&&$rows[0]['amountCents']===1200,'Local date and normalized note');
verifyEntry(array_column($rows,'orderNumber')===['WEB-00.1_A/01','0'],'Store normalized references, including zero');
verifyEntry(!isset($rows[0]['actor'])&&!isset($rows[0]['requestId']),'No internal identifiers');
verifyEntry($service->entries(2,'2027-01-01','2027-01-31')===[],'Company isolation');
verifyEntry($service->entries(4,'2026-12-15','2027-01-01')===[],'Previous date excluded');
entryError(400,fn()=>$service->entries(4,'2027-01-03','2027-01-02'));
entryError(400,fn()=>$service->entries(4,'2027-02-29','2027-03-01'));
$later=new DateTimeImmutable('2027-02-01T14:00:00+03:00');
$past=array_replace($input,['requestId'=>$otherId,'orderNumber'=>str_repeat('A',80),'amountCents'=>13700,'note'=>str_repeat('ç',500)]);
verifyEntry($service->save($admin,4,$past,$later)===['ok'=>true],'Missing order value is not capped by recorded revenue');
verifyEntry($service->save($admin,4,$input,$later)===['ok'=>true],'A replay in a later month retains the original date');
verifyEntry(count($service->entries(4,'2027-01-31','2027-02-28'))===1,'Past month entry lands on the final day');
$missing=(new AdminMonthClosing($db))->report($admin,4,'2027-01',true,$later);
verifyEntry(count($missing['manualEntries'])===3&&$missing['stats']['panel']===16100
    &&$missing['stats']['gross']===21100&&$missing['stats']['revenue']===21100,'Missing orders increase sales and revenue once');
$matched=['requestId'=>'51ba283f-f732-4e20-84d5-ba00ad5521be','amountCents'=>5000,'orderNumber'=>'web-paid-001']+$input;
verifyEntry($service->save($admin,4,$matched,$later)===['ok'=>true],'Allow tracking an already included order');
$closing=(new AdminMonthClosing($db))->report($admin,4,'2027-01',true,$later);
verifyEntry(count($closing['manualEntries'])===4&&$closing['stats']['panel']===21100
    &&$closing['stats']['gross']===$missing['stats']['gross']&&$closing['stats']['revenue']===$missing['stats']['revenue'],
    'An included order is tracked but does not change sales or revenue');
$customer=AdminMonthClosing::forStore($closing);
verifyEntry(!isset($customer['manualEntries'])&&!isset($customer['stats']['panel'])&&$customer['stats']['revenue']===21100
    &&$customer['stats']['gross']===21100&&!str_contains(json_encode($customer,JSON_THROW_ON_ERROR),'orderNumber'),
    'Customer sees corrected sales and revenue without internal records');
verifyEntry(count($db->all('SELECT id FROM audit WHERE company_id=4'))===4,'One audit per successful write');
verifyEntry($snapshot()===$before&&$store->state(4,'payout_adjustments')===$unrelated,'No operational records or other feeds changed');
verifyEntry($store->state(2,'manual_closing')===null,'No write into a different company');

// A separate month can reuse an order number. The retry must not duplicate the amount.
$february=['month'=>'2027-02','requestId'=>'51ba283f-f732-4e20-84d5-ba00ad5521ce']+$input;
foreach([$february,$february,['requestId'=>'51ba283f-f732-4e20-84d5-ba00ad5521cf','orderNumber'=>'B','amountCents'=>700]+$february] as $attempt){
    verifyEntry($service->save($admin,4,$attempt,$later)===['ok'=>true],'Allow a confirmed zero-order month');
}
$empty=(new AdminMonthClosing($db))->report($admin,4,'2027-02',true,$later);
verifyEntry(!$empty['partial']&&count($empty['manualEntries'])===2&&$empty['issues']===[]
    &&$empty['stats']['gross']===1900&&$empty['stats']['panel']===1900
    &&$empty['rows'][0]['revenue']===1900&&$empty['stats']['revenue']===1900,'Zero-order period accepts missing sales');
$shared=AdminMonthClosing::forStore($empty);
verifyEntry(!$shared['partial']&&$shared['stats']['gross']===1900&&$shared['stats']['revenue']===1900&&$shared['rows'][0]['revenue']===1900
    &&!isset($shared['manualEntries'])&&!isset($shared['rows'][0]['panel']),'Customer projection includes only corrected amounts');
verifyEntry(count($db->all('SELECT id FROM audit WHERE company_id=4'))===6&&$snapshot()===$before,
    'Only unique ledger entries are audited, without generating orders');
$legacy=json_decode($store->state(4,'manual_closing')['payload'],true,8,JSON_THROW_ON_ERROR);
unset($legacy[$february['requestId']]['orderNumber']);
$db->run("UPDATE finance_sync SET payload=? WHERE company_id=4 AND provider='manual_closing'",
    [json_encode($legacy,JSON_THROW_ON_ERROR)]);
$oldRows=$service->entries(4,'2027-02-01','2027-02-28');
verifyEntry(count($oldRows)===2&&array_column($oldRows,'orderNumber')===['B'],'Legacy entries stay readable without invented references');
// Exercise the upgrade path with neither a revision nor a historical receipt.
$db->run("DELETE FROM finance_sync WHERE company_id=4 AND provider='manual_closing_ops'");
unset($legacy[$february['requestId']]['revision']);
$db->run("UPDATE finance_sync SET payload=? WHERE company_id=4 AND provider='manual_closing'",
    [json_encode($legacy,JSON_THROW_ON_ERROR)]);
$edit=['action'=>'update','entryId'=>$february['requestId'],'revision'=>1,'requestId'=>'51ba283f-f732-4e20-84d5-ba00ad5521d0',
    'orderNumber'=>'FIXED','amountCents'=>980,'note'=>'Corrected note']+$february;
$delete=['companyId'=>4,'month'=>'2027-02','action'=>'delete','entryId'=>$edit['entryId'],'revision'=>2,
    'requestId'=>'51ba283f-f732-4e20-84d5-ba00ad5521d1','confirmed'=>true];
$change=static fn(array $data)=>$service->save($admin,4,$data,new DateTimeImmutable('2027-03-03T09:00:00+03:00'));
foreach([$edit,$delete] as $command){
    foreach([$client,$web,$admin+['company_id'=>2]] as $actor)entryError(403,fn()=>$service->save($actor,4,$command,$later));
    entryError(409,fn()=>$service->save($admin,2,['companyId'=>2]+$command,$later));
    entryError(409,fn()=>$change(['month'=>'2027-01']+$command));
    foreach([['entryId'=>[]],['revision'=>null],['revision'=>'1'],['action'=>'remove'],['action'=>null],['action'=>'create']] as $bad){
        entryError(400,fn()=>$change($bad+$command));
    }
}
entryError(409,fn()=>$change(['orderNumber'=>'B']+$edit));
entryError(409,fn()=>$change(['requestId'=>$otherId]+$edit));
entryError(400,fn()=>$change(['channel'=>'n11']+$edit));
entryError(409,fn()=>$change($delete));
verifyEntry($change($edit)===['ok'=>true]&&$change($edit)===['ok'=>true],'An edit can be retried without a second change');
$edited=array_column($service->entries(4,'2027-02-01','2027-02-28'),null,'entryId')[$edit['entryId']];
verifyEntry($edited['revision']===2&&$edited['amountCents']===980&&$edited['orderNumber']==='FIXED'&&$edited['note']==='Corrected note'
    &&$edited['date']==='2027-02-01'&&$edited['createdAt']===$legacy[$edit['entryId']]['createdAt'],'Preserve original period on edit');
entryError(409,fn()=>$change(['amountCents'=>1550]+$edit));
entryError(409,fn()=>$change(['requestId'=>$delete['requestId']]+$edit));
entryError(400,fn()=>$change(array_diff_key($delete,['confirmed'=>true])));
foreach([false,'true',1,null] as $flag)entryError(400,fn()=>$change(['confirmed'=>$flag]+$delete));
$db->pdo->exec("CREATE TEMP TRIGGER fail_test_delete BEFORE INSERT ON audit BEGIN SELECT RAISE(ABORT,'test failure'); END");
entryError(503,fn()=>$change($delete));
verifyEntry(count($service->entries(4,'2027-02-01','2027-02-28'))===2,'Rollback includes the ledger and receipt');
$db->pdo->exec('DROP TRIGGER fail_test_delete');
verifyEntry($change($delete)===['ok'=>true]&&$change($delete)===['ok'=>true]&&$change($edit)===['ok'=>true],'Late retries cannot undo a delete');
entryError(409,fn()=>$change($february));
entryError(409,fn()=>$change(['requestId'=>'51ba283f-f732-4e20-84d5-ba00ad5521d2']+$edit));
verifyEntry(array_column($service->entries(4,'2027-02-01','2027-02-28'),'orderNumber')===['B'],'Delete just one entry');
$audit=$db->all('SELECT action,before_value,after_value FROM audit WHERE company_id=4 ORDER BY id');
verifyEntry(count($audit)===8&&$audit[6]['before_value']&&$audit[6]['after_value']&&$audit[7]['before_value']&&$audit[7]['after_value']===null
    &&!preg_match('/Corrected note|FIXED/',json_encode($audit,JSON_THROW_ON_ERROR)),'Audit each change once without notes or order references');
verifyEntry($snapshot()===$before&&$store->state(4,'payout_adjustments')===$unrelated,'Changing the ledger never alters operational records');
$drop=['entryId'=>$input['requestId'],'month'=>'2027-01','revision'=>1,'requestId'=>'51ba283f-f732-4e20-84d5-ba00ad5521d3']+$delete;
verifyEntry($change($drop)===['ok'=>true]&&$change($input)===['ok'=>true]&&count($service->entries(4,'2027-01-01','2027-01-31'))===3,
    'Late create retries cannot reintroduce deleted records');
$db->run("UPDATE finance_sync SET payload='invalid' WHERE company_id=4 AND provider='manual_closing'");
entryError(503,fn()=>$service->entries(4,'2027-01-01','2027-01-31'));
entryError(503,fn()=>$save());
verifyEntry($store->state(4,'manual_closing')['payload']==='invalid','Never overwrite unreadable entries');

// Start with a clean in-memory ledger and compare the actual client endpoint with both admin projections.
$db->run("DELETE FROM finance_sync WHERE company_id=4 AND provider IN ('manual_closing','manual_closing_ops')");
$db->run("INSERT INTO users(id,company_id,email,name,password,role) VALUES(2,4,'client@example.invalid','Example','-','client')");
foreach(['channels'=>['name'=>'Koçtaş','status'=>'active','selected'=>true,'hidden'=>false],
    'sync_koctas'=>['startDate'=>'2026-12-31T21:00:00Z','watermark'=>'2027-01-02T22:00:00Z']] as $kind=>$data){
    $db->run('INSERT INTO records(company_id,kind,payload,updated) VALUES(4,?,?,?)',[$kind,json_encode($data,JSON_THROW_ON_ERROR),$stamp]);
}
$compareWeb=static function(int $cents)use($db,$admin,$client,$clock):void{
    $manager=(new AdminMonthClosing($db))->report($admin,4,'2027-01',true,$clock);
    $report=(new MonthlyClosingReport($db))->report($client,4,'2027-01',$clock);
    $expected=['Koçtaş'=>0,FiestaWebOrders::LABEL=>$cents];
    foreach([$manager,AdminMonthClosing::forStore($manager)] as $view){
        verifyEntry(count($view['rows'])===2&&array_column($view['rows'],'revenue','channel')===$expected
            &&$view['stats']['revenue']===$cents,'Admin closing includes each channel once');
    }
    verifyEntry(count($report['rows'])===2&&array_column($report['rows'],'policyRevenueCents','channel')===$expected
        &&$report['totals']['policyRevenueCents']===$cents,'Customer closing matches Fiesta Web revenue and total');
    verifyEntry(!preg_match('/"(manualEntries|panel|panelCancellationCents|entryId|orderNumber|note|requestId)":/',
        json_encode($report,JSON_THROW_ON_ERROR)),'No manual closing fields in customer response');
};
$compareWeb(5000);
$save();$save();
$compareWeb(6200);
$save($matched);
$compareWeb(6200);
$save(['action'=>'update','entryId'=>$input['requestId'],'revision'=>1,'requestId'=>$edit['requestId'],'amountCents'=>1800]);
$compareWeb(6800);
$save(['revision'=>2]+$drop);
$compareWeb(5000);
$db->run("DELETE FROM records WHERE company_id=4 AND kind='sync_koctas'");
$waiting=(new MonthlyClosingReport($db))->report($client,4,'2027-01',$clock);
$manager=(new AdminMonthClosing($db))->report($admin,4,'2027-01',true,$clock);
verifyEntry($waiting['partial']&&$waiting['totals']['policyRevenueCents']===null&&$manager['stats']['revenue']===null
    &&array_column($waiting['rows'],'policyRevenueCents','channel')===['Koçtaş'=>null,FiestaWebOrders::LABEL=>5000],
    'Missing coverage preserves available rows without reporting a false total');
echo "Manual month closing entries OK\n";

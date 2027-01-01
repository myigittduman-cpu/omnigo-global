<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{AutonomyHealth,CustomerSetupSelection,Database,Repository,SystemHealth,TransferSnapshot};
function expectSnapshot(bool $value,string $message): void {
    if (!$value) throw new RuntimeException($message);
}
$status = new ReflectionMethod(TransferSnapshot::class,'status');
foreach (['seller_panel','unused','updating'] as $state) {
    expectSnapshot($status->invoke(null,$state)===$state,'Known service state must survive the snapshot');
}
expectSnapshot($status->invoke(null,'untrusted')==='unknown','Reject unrecognized service states');
$db = new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
$db->run('CREATE TABLE inventory_catalog_jobs(company_id INTEGER,provider TEXT,last_success INTEGER,error TEXT,attempts INTEGER)');
$repository = new Repository($db);
$first = $repository->createCompany('PRIVATE');
for ($i=1;$i<=20;$i++) $last = $repository->createCompany('PRIVATE '.$i);
$now = time();
foreach ([$first,$last] as $id) {
    foreach (['integration_pazarama'=>['token'=>'PRIVATE'],'sync_pazarama'=>['lastSuccessAt'=>gmdate('c',$now),'revenue'=>454545]] as $kind=>$payload) {
        $db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(?,?,?,?)",
            [$id,$kind,json_encode($payload,JSON_THROW_ON_ERROR),gmdate('c')]);
    }
}
$db->run('INSERT INTO inventory_catalog_jobs VALUES(?,?,?,?,?)',[$first,'pazarama',$now,'PRIVATE',1]);
foreach ([
    [$first,'Yaklaşan: Pazarama','pending',2,$now+300,'PRIVATE MER-2'],
    [$first,'idefix Sorular','pending',1,$now+300,'PRIVATE'],
    [$first,'PRIVATE','failed',1,$now,'PRIVATE'],
    [$first,'n11 Hakediş','blocked',0,$now,null],
    [$last,'Pazarama','running',1,$now,null],
] as $job) {
    $db->run("INSERT INTO jobs(company_id,provider,state,attempts,next_run,error,lease_until) VALUES(?,?,?,?,?,?,?)",[...$job,$now+300]);
}
$scoped = $first + 1;
foreach ([
    'Amazon Türkiye İptal Talepleri','Amazon Türkiye İade Raporu','Amazon Türkiye Depo İadeleri',
    'hepsiburada Sorular','Pazarama Sorular','n11','Trendyol İade Talepleri',
    'Amazon Türkiye Sipariş Mutabakatı','Pazarama Sorular Arşiv',
] as $name) {
    $db->run("INSERT INTO jobs(company_id,provider,state,attempts,next_run,error) VALUES(?,?,'pending',2,?,'PRIVATE')",
        [$scoped,$name,$now+300]);
}
$db->run('PRAGMA query_only=ON');
$db->pdo->beginTransaction();
$result = TransferSnapshot::collect($db);
expectSnapshot($db->pdo->inTransaction(),'Caller transaction must be retained');
$db->pdo->rollBack();
expectSnapshot($result['complete'] && count($result['stores']) === 21,'Pages');
$a = $result['stores'][$first];
$b = $result['stores'][$last];
expectSnapshot($a['skippedLegacy'] === 1 && count($a['queueErrors']) === 3,'Legacy jobs excluded');
$questions=array_values(array_filter($a['queueErrors'],fn($job)=>$job['provider']==='idefix'));
expectSnapshot(count($questions)===1 && $questions[0]['service']==='questions','Identify the failed question job separately from orders');
expectSnapshot($a['channels']['pazarama']['mer2'] && !$b['channels']['pazarama']['mer2'],'MER-2 isolation');
expectSnapshot($a['channels']['pazarama']['catalogFailure'] && !$b['channels']['pazarama']['catalogFailure'],'Catalog failure isolation');
expectSnapshot($a['channels']['pazarama']['orders']['lastSuccessAt'] === gmdate('c',$now),'Observation time');
expectSnapshot(!$b['queueErrors'],'Active lease is not a failed job');
$jobs = $result['stores'][$scoped]['queueErrors'];
expectSnapshot(array_column($jobs,'service') === ['requests','requests','requests','questions','questions','orders','requests'],
    'Only exact service job names receive a scope');
expectSnapshot($jobs[3]['provider']==='hepsiburada','Question job uses the adapter casing');
expectSnapshot(!isset($jobs[7]['service']) && !isset($jobs[8]['service']),'Independent jobs retain their queue warning');
$snapshot = ['complete'=>true,'capturedAt'=>$now,'stores'=>[$scoped=>[
    'channels'=>['amazontr'=>['requests'=>'retry'],'pazarama'=>['questions'=>'retry']],
    'queueErrors'=>[$jobs[0],$jobs[1],$jobs[2],$jobs[4]],
]]];
$firstCheck = AutonomyHealth::inspect($snapshot, [], $now);
$snapshot['capturedAt'] += 600;
$issues = AutonomyHealth::inspect($snapshot, $firstCheck, $now+600)['stores'][$scoped]['issues'];
expectSnapshot(count($issues)===2 && !str_contains(implode(' ', $issues),'kuyruğunda'),
    'A failed service and its retries must not generate two warnings');
expectSnapshot(!preg_match('/PRIVATE|454545|token|revenue/',json_encode($result,JSON_THROW_ON_ERROR)),'Restricted data disclosed');
// A committed warehouse migration disables only the read jobs, not orders or outbound writes.
$warehouse = new Database(['dsn'=>'sqlite::memory:']);
$warehouse->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
$warehouse->run("INSERT INTO companies VALUES(4,'Warehouse'),(6,'Other')");
$warehouse->run('INSERT INTO application_preferences VALUES(?,?,1,?)',[hash('sha256','fiesta-parasut-archive:v1'),'fixture',$now]);
$catalogJobs = [
    'Amazon Türkiye Stok'=>'blocked', 'MediaMarkt Türkiye Stok'=>'failed', 'Çiçeksepeti Stok'=>'pending',
    'Teknosa Stok'=>'running', 'Shopify Ürün Okuması'=>'pending',
];
foreach ($catalogJobs as $name=>$state) {
    expectSnapshot(!CustomerSetupSelection::jobEnabled($warehouse,4,$name),'Job must be disabled by warehouse policy');
    $warehouse->run('INSERT INTO jobs(company_id,provider,state,next_run,lease_until) VALUES(4,?,?,0,0)',[$name,$state]);
}
$health = new SystemHealth($warehouse,__DIR__);
$transfers = static fn(): array => array_column($health->inspect($now)['checks'],null,'id')['transfers'];
expectSnapshot($transfers()['state']==='healthy','Disabled reads should not fail the health check');
$warehouse->run("INSERT INTO jobs(company_id,provider,state,next_run) VALUES
    (4,'Amazon Türkiye','failed',1),(4,'Amazon Türkiye Stok Gönderimi','blocked',2),(6,'Amazon Türkiye Stok','failed',3)");
$warehouse->run('PRAGMA query_only=ON');
$report = TransferSnapshot::collect($warehouse);
expectSnapshot($report['complete'] && $report['stores'][4]['skippedCatalogReads']===5
    && count($report['stores'][4]['queueErrors'])===2 && count($report['stores'][6]['queueErrors'])===1,
    'Exclude only warehouse-controlled catalog read jobs');
expectSnapshot(array_column($transfers()['details'],'job')===['Amazon Türkiye','Amazon Türkiye Stok Gönderimi','Amazon Türkiye Stok'],
    'Retain actual order, write and other-tenant failures');
echo "Transfer snapshot OK\n";

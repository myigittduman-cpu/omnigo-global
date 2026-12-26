<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{Database,Repository,TransferSnapshot};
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
expectSnapshot(!preg_match('/PRIVATE|454545|token|revenue/',json_encode($result,JSON_THROW_ON_ERROR)),'Restricted data disclosed');
echo "Transfer snapshot OK\n";

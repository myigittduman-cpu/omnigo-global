<?php
declare(strict_types=1);

use Omnigo\{Database,DirectMarketplaceSyncAdapter,FinanceSchema,IntegrationImportSchema,InventoryWorkspaceRevision,NewRecordRun};

require dirname(__DIR__).'/bootstrap.php';

$db=new Database(['dsn'=>'sqlite::memory:']);
$read=static fn():?string=>InventoryWorkspaceRevision::transfers($db,1);
function verifyTransfer(bool $ok,string $message):void
{
    if(!$ok)throw new RuntimeException($message);
}
verifyTransfer($read()===null,'Empty legacy database');
$schema=file_get_contents(__DIR__.'/schema.sqlite.sql');
if($schema===false)throw new RuntimeException('Missing test schema');
$db->pdo->exec($schema);
$db->run("INSERT INTO companies(id,name) VALUES(1,'A'),(2,'B')");
$db->run("INSERT INTO jobs(company_id,provider,next_run) VALUES(1,'n11',0)");
$legacy=$read();
verifyTransfer(is_string($legacy)&&strlen($legacy)===64,'Legacy installation');
$db->run("UPDATE jobs SET next_run=500,lease_token='lock',lease_until=100,state='running',attempts=1");
verifyTransfer($read()===$legacy,'Lease must not refresh the screen');
$db->run("UPDATE jobs SET next_run=600,lease_token=NULL,lease_until=NULL,state='pending',attempts=0");
verifyTransfer($read()===$legacy,'Idle scheduler');
FinanceSchema::install($db);
NewRecordRun::install($db);
IntegrationImportSchema::install($db);
$baseline=$read();
$db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(1,'order_n11','{}','x'),(2,'sync_n11','{}','x')");
$db->run("INSERT INTO finance_sync(company_id,provider,payload) VALUES(2,'n11','{}')");
$db->run("INSERT INTO table_sync_checkpoints VALUES(2,'orders','n11',1)");
$key=static fn(int $company):string=>DirectMarketplaceSyncAdapter::stateKey($company,'amazontr','amazonReturns');
$db->run("INSERT INTO application_preferences VALUES(?,'{}',1,0)",[$key(2)]);
verifyTransfer($read()===$baseline,'Other stores and individual order rows are not scanned');
$updates=[
    ["INSERT INTO records(company_id,kind,payload,updated) VALUES(1,'sync_n11','{}','x')",[]],
    ["UPDATE records SET version=version+1 WHERE company_id=1 AND kind='sync_n11'",[]],
    ["INSERT INTO records(company_id,kind,payload,updated) VALUES(1,'sync_idefix_questions','{}','x')",[]],
    ["INSERT INTO finance_sync(company_id,provider,payload) VALUES(1,'n11','{}')",[]],
    ["UPDATE finance_sync SET version=version+1 WHERE company_id=1",[]],
    ["INSERT INTO table_sync_checkpoints VALUES(1,'orders','n11',1)",[]],
    ["INSERT INTO application_preferences VALUES(?,'{}',1,0)",[$key(1)]],
    ["UPDATE application_preferences SET version=version+1 WHERE preference_key=?",[$key(1)]],
    ["INSERT INTO integration_import_runs(run_id,company_id,provider,credential_version,credential_revision,state,started_at,updated_at,finished_at,baseline,report)
        VALUES('run',1,'n11',1,'test','complete','a','b','b','{}','{}')",[]],
];
foreach($updates as [$sql,$args]){
    $db->run($sql,$args);
    $next=$read();
    verifyTransfer($next!==null&&$next!==$baseline,'Missing transfer checkpoint '.$sql);
    $baseline=$next;
}
$db->run('PRAGMA query_only=ON');
verifyTransfer($read()===$baseline&&$read()!==InventoryWorkspaceRevision::transfers($db,2),'Stable read-only tenant revision');
echo "workspace transfer revision OK\n";

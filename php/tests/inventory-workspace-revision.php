<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database, InventorySchema, InventoryWorkspaceRevision, ManagementSchema};

$db=new Database(['dsn'=>'sqlite::memory:']);
$read=static fn(int $company=1)=>InventoryWorkspaceRevision::read($db,$company);
if ($read()!==null) throw new RuntimeException('Expected legacy schema fallback.');
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
ManagementSchema::install($db);
$db->run("INSERT INTO inventory_jobs(company_id) VALUES(1),(2)");
$db->run("INSERT INTO inventory_catalog_jobs(company_id,provider) VALUES(1,'n11')");
$db->run("INSERT INTO inventory_metadata_jobs(company_id,provider) VALUES(1,'hepsiburada')");
$db->run("INSERT INTO company_profiles(company_id,payload) VALUES(1,'{}')");
$previous=$read();
$other=$read(2);
if (!$previous || !$other) throw new RuntimeException('Missing inventory revision.');
foreach ([
    "UPDATE inventory_jobs SET cursor_id=41 WHERE company_id=1",
    "UPDATE inventory_jobs SET last_success='2026-12-20T14:11:05Z',cursor_id=0 WHERE company_id=1",
    "UPDATE inventory_catalog_jobs SET last_success='2026-12-20T14:11:05Z' WHERE company_id=1",
    "UPDATE inventory_metadata_jobs SET last_success='2026-12-20T14:11:05Z' WHERE company_id=1",
    "UPDATE company_profiles SET version=version+1 WHERE company_id=1"
] as $statement) {
    $db->run($statement);
    $next=$read();
    if (!$next || $next===$previous || $next!==$read() || $other!==$read(2))
        throw new RuntimeException('Checkpoint was missed or leaked between stores.');
    $previous=$next;
}
echo "Inventory workspace revision OK\n";

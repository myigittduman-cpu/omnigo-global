<?php
declare(strict_types=1);
namespace Omnigo {
    // The signed grant is tested separately. Do not use the live vault in queue tests.
    final class IdefixStockGrant
    {
        public static bool $enabled=false;
        public static function approved(Database $db,int $company):bool{return self::$enabled&&$company===2;}
        public static function automatic(string $request):bool{return str_starts_with($request,'pilot:idefix:init-');}
    }
}
namespace {
use Omnigo\{IdefixStockGrant,IdefixStockReconcile,MarketplaceStockSchema,MarketplaceListingTransfers,RecentOrderSchema};
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/support/MarketplaceStockPilotFixture.php';
function check55(bool $ok,string $description):void{if(!$ok)throw new RuntimeException($description);}
$fixture=new MarketplaceStockPilotFixture();
$db=$fixture->db;
$db->run("UPDATE companies SET name='FIESTA ANKASTRE' WHERE id=2");
MarketplaceStockSchema::installAccess($db);
$db->run('INSERT INTO marketplace_model_access VALUES(2,1)');
MarketplaceListingTransfers::install($db);
RecentOrderSchema::install($db);
$now=time();
$db->run("INSERT INTO records(company_id,kind,payload,version,updated) VALUES(2,'integration_idefix','{}',1,?)",[gmdate('c',$now-1800)]);
$db->run("INSERT INTO inventory_catalog_jobs(company_id,provider,last_success) VALUES(2,'idefix',?)",[gmdate('c',$now-10)]);
$db->run("INSERT INTO inventory_catalog_progress(company_id,provider,state,started_at,completed_at) VALUES(2,'idefix','complete',?,?)",[$now-150,$now-10]);
$key=$fixture->inputs['n11']['productKey'];
$fixture->addListing('idefix','code-1','SKU-32',$key);
$run=fn()=>IdefixStockReconcile::run($db,2);
$change=fn(int $n)=>$db->run("UPDATE inventory_listings SET source_quantity=? WHERE provider='idefix'",[$n]);
$change(8);
$db->run("UPDATE inventory_listings SET evidence=json_set(evidence,'$.saleActive',1)");
check55($run()['state']==='approval_required','Approval required');
IdefixStockGrant::$enabled=true;
check55(IdefixStockReconcile::run($db,1)['state']==='disabled','Other company denied');
$db->run("UPDATE inventory_listings SET evidence=? WHERE provider='idefix'",['{"saleActive":0}']);
check55($run()['skipped']===1,'Closed listing');
$db->run("UPDATE inventory_listings SET evidence=? WHERE provider='idefix'",['{"saleActive":1}']);
$db->run("UPDATE inventory_catalog_jobs SET last_success=? WHERE provider='n11'",[gmdate('c',$now-3600)]);
check55($run()['review']===1,'Stale peer');
$db->run("UPDATE inventory_catalog_jobs SET last_success=? WHERE provider='n11'",[gmdate('c',$now-10)]);
$change(5);
$aligned=$run();
check55($aligned['aligned']===1&&$aligned['state']==='aligned'&&$aligned['verified']===0,'Already aligned without a write');
$change(8);
$fixture->addListing('trendyol','test-other','SKU-32',$key);
$db->run("UPDATE inventory_listings SET source_quantity=2, evidence=json_set(evidence,'$.saleActive',1) WHERE provider='Trendyol'");
check55($run()['review']===1,'Conflicting peers');
$db->run("UPDATE inventory_listings SET source_quantity=5 WHERE provider='Trendyol'");
check55($run()['queued']===1,'Single stock only change');
$job=$db->one('SELECT * FROM marketplace_stock_requests');
check55($job['quantity']===5&&$job['source_quantity']===8&&IdefixStockReconcile::currentWrite($db,2,$job),'Revalidated');
check55($run()['pending']===1,'No duplicate');
$change(7);
check55(!IdefixStockReconcile::currentWrite($db,2,$job),'Target changed');
$change(8);
IdefixStockGrant::$enabled=false;
check55(!IdefixStockReconcile::currentWrite($db,2,$job),'Revoked');
IdefixStockGrant::$enabled=true;
$gateway=$fixture->gateways['idefix']=new PilotTestGateway('idefix','code-1');
$gateway->quantity=8;
$fixture->tick();
check55($gateway->posts===1&&$gateway->quantity===5,'Only the confirmed stock quantity submitted');
$gateway->receiptStatus='done';
$fixture->tick();
check55($gateway->posts===1&&$gateway->reads>=2&&$db->one('SELECT state FROM marketplace_stock_requests')['state']==='succeeded','Worker readback');
$change(8);
check55($run()['review']===1,'Mismatched readback');
$change(5);
$testReceipt=fn(int $quantity)=>\Omnigo\StockGatewayReceipt::make('test-batch','42','code-1',$quantity);
foreach([[null,null],[null,$testReceipt(5)],[$now,null],[$now,'invalid'],[$now,$testReceipt(4)]] as [$submitted,$receipt]){
    $db->run('UPDATE marketplace_stock_requests SET submitted_at=?,receipt_id=?',[$submitted,$receipt]);
    $aligned=$run();
    check55($aligned['state']==='aligned'&&$aligned['verified']===0,'No verification without matching evidence');
}
$db->run('UPDATE marketplace_stock_requests SET submitted_at=?,receipt_id=?',[$now,$testReceipt(5)]);
$confirmed=$run();
check55($confirmed['state']==='verified'&&$confirmed['verified']===1&&$gateway->posts===1,'Confirmed without repeat');
check55(count($db->all('SELECT * FROM marketplace_stock_requests'))===1,'No other channel');
// This isolated SQLite fixture also covers workers without a submission column.
$db->run('ALTER TABLE marketplace_stock_requests DROP COLUMN submitted_at');
check55($run()['verified']===1,'Legacy successful readback with a matching batch receipt');
foreach([null,'invalid',$testReceipt(4)] as $receipt){
    $db->run('UPDATE marketplace_stock_requests SET receipt_id=?',[$receipt]);
    check55($run()['verified']===0,'Legacy alignment without valid batch evidence');
}
$db->run('UPDATE marketplace_stock_requests SET receipt_id=?',[$testReceipt(5)]);
check55($gateway->posts===1,'Reporting must not submit stock');
for($i=0;$i<7;$i++){
    $peer=$fixture->addListing('n11','peer-'.$i,'SKU-'.$i);
    $fixture->addListing('idefix','target-'.$i,'SKU-'.$i,$peer['productKey']);
}
$db->run("UPDATE inventory_listings SET evidence=json_set(evidence,'$.saleActive',1),
    source_quantity=CASE WHEN provider='idefix' THEN 3 ELSE 0 END WHERE sku LIKE 'SKU-_'");
$bounded=$run();
check55($bounded['queued']===5&&$bounded['pending']===2,'Queue cap');
$zero=$db->one("SELECT * FROM marketplace_stock_requests WHERE state='queued' LIMIT 1");
check55($zero['quantity']===0&&IdefixStockReconcile::currentWrite($db,2,$zero),'Zero peer stock');
$db->run("UPDATE inventory_listings SET source_quantity=2 WHERE provider='n11' AND product_key=?",[$zero['product_key']]);
check55(!IdefixStockReconcile::currentWrite($db,2,$zero),'Peer changed before sending');
echo "OK\n";
}

<?php
declare(strict_types=1);

require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/support/MarketplaceStockPilotFixture.php';

use Omnigo\{IntegrationVault,InventoryCommonStock,InventoryCommonStockDispatch,InventoryProjection,MarketplaceListingTransfers,MarketplaceListingTransferWorker,MarketplaceStockJob,MarketplaceStockPilot,MarketplaceStockPolicy,MarketplaceStockSchema};

function requireRecovery(bool $condition,string $message):void
{
    if(!$condition)throw new RuntimeException($message);
}

// A queued request predates registration. Matching names must not transfer ownership.
$pinned=new MarketplaceStockPilotFixture();
$ownerDb=$pinned->db;
MarketplaceStockSchema::installAccess($ownerDb);
$ownerDb->run('INSERT INTO marketplace_model_access VALUES (1,1),(2,1)');
$queuedId=$pinned->submit('trendyol')['requestId'];
$ownerDb->run("UPDATE companies SET name='VİZYONA' WHERE id=2");
$ownerDb->run("INSERT INTO application_preferences(preference_key,preference_value,version,updated)
    VALUES('stock_owner:entegra:2','1',1,?)",[time()]);
$ownerDb->run("UPDATE companies SET name='Renamed store' WHERE id IN (1,2)");
$pilot=MarketplaceStockPilot::load();
$policy=new MarketplaceStockPolicy($ownerDb);
requireRecovery(!MarketplaceStockJob::allowed($ownerDb,$pilot,2)&&$policy->option(2)===null
    &&!(new InventoryCommonStock($ownerDb))->enabled(2),'Registered Entegra owner remains inbound-only after rename.');
requireRecovery(MarketplaceStockJob::allowed($ownerDb,$pilot,1)&&$policy->option(1)!==null,
    'Another company with the same display name retains its own permissions.');
$pinned->tick();
requireRecovery($pinned->status($queuedId)==='failed'&&$pinned->gateways['trendyol']->posts===0,
    'A request queued before registration must not reach the marketplace.');

$fixture=new MarketplaceStockPilotFixture();
$db=$fixture->db;
$now=time();
$card=$fixture->inputs['hepsiburada']['productKey'];
$db->run("UPDATE companies SET name='FIESTA ANKASTRE' WHERE id=2");
MarketplaceStockSchema::installAccess($db);
$db->run('INSERT INTO marketplace_model_access VALUES(2,1)');
MarketplaceListingTransfers::install($db);
$db->run('UPDATE inventory_listings SET product_key=? WHERE company_id=2',[$card]);
$db->run('INSERT INTO inventory_tracking(company_id,started_at) VALUES(2,?)',[gmdate('c',$now-3*86400)]);
$key=tempnam(sys_get_temp_dir(),'common-recovery-');
if($key===false)throw new RuntimeException('Fixture key unavailable.');
try{
    if(file_put_contents($key,random_bytes(32))!==32)throw new RuntimeException('Fixture key could not be saved.');
    $vault=new IntegrationVault($db,$key);
    foreach($fixture->gateways as $provider=>$gateway){
        $gateway->receiptStatus='done';
        $vault->save(2,['enabled'=>true],$provider);
    }
    $db->run("UPDATE records SET updated=? WHERE company_id=2 AND kind LIKE 'integration_%'",[gmdate('c',$now-200)]);
    $projection=new InventoryProjection($db);
    $common=new InventoryCommonStock($db);
    $dispatch=new InventoryCommonStockDispatch($db,$vault);
    $worker=new MarketplaceListingTransferWorker($db,MarketplaceStockPilot::load());
    $transfers=new MarketplaceListingTransfers($db,$vault);
    $sale=['provider'=>'n11','lineKey'=>str_repeat('a',64),'productKey'=>$card,'orderNumber'=>'DELAYED',
        'placedAt'=>gmdate('c',$now-125*60),'ordered'=>1,'cancelled'=>0,'returned'=>0];
    $projection->apply(2,[...$sale,'lineKey'=>str_repeat('b',64),'placedAt'=>gmdate('c',$now-4*86400)],1);
    requireRecovery($common->pending(2,$card)===null,'Historical imports must not create a movement.');
    $projection->apply(2,$sale,2);
    $late=$common->pending(2,$card);
    requireRecovery($late&&(int)$late['movement']===-1,'The sale first seen after 125 minutes is tracked.');
    $projection->apply(2,$sale,3);
    requireRecovery($common->pending(2,$card)===$late,'The same scan must not duplicate the delayed sale.');

    // Age the pending movement independently of the first-sighting delay.
    $stale=$now-24*3600-600;
    $db->run('UPDATE '.InventoryCommonStock::TABLE.' SET observed_after=?,next_run=0',[$stale]);
    $db->run("UPDATE companies SET name='VİZYONA' WHERE id=2");
    $before=$common->pending(2,$card);
    $projection->apply(2,[...$sale,'lineKey'=>str_repeat('c',64)],4);
    requireRecovery(!$dispatch->tick()&&$common->pending(2,$card)===$before,'No dispatch or new common stock event for Vizyona.');
    $db->run("UPDATE companies SET name='FIESTA ANKASTRE' WHERE id=2");
    requireRecovery($dispatch->tick()&&$transfers->latest(2,$card)['requestId']===null,'Old movement without evidence cannot be sent.');
    $db->run("UPDATE inventory_listings SET source_quantity=4,observed_at=? WHERE provider='n11'",[gmdate('c',$now-25)]);
    $fixture->gateways['n11']->quantity=4;
    $proof=['listing'=>'source-n11','changes'=>['quantity'=>['before'=>5,'after'=>4]]];
    $db->run("INSERT INTO audit(company_id,action,after_value,created) VALUES(2,'catalog_observed:n11',?,?)",
        [json_encode($proof,JSON_THROW_ON_ERROR),gmdate('c',$now-25)]);
    $db->run('UPDATE '.InventoryCommonStock::TABLE.' SET next_run=0');
    requireRecovery($dispatch->tick(),'A pending movement remains due beyond 24 hours.');
    $plan=$transfers->latest(2,$card);
    requireRecovery(array_column($plan['changes'],'quantity')===[4,4]&&!isset($plan['changes']['n11']),
        'Only the two matched peers receive the confirmed balance.');
    $db->run('UPDATE marketplace_listing_transfers SET created=?',[$stale*1000000]);
    requireRecovery($worker->tick(),'The aged transfer is revalidated and produces the durable children.');
    $db->run('UPDATE marketplace_stock_requests SET created=?,next_run=0',[gmdate('c',$stale)]);
    $db->run("UPDATE inventory_catalog_jobs SET last_success=? WHERE provider='n11'",[gmdate('c',$stale)]);
    $fixture->tick();
    requireRecovery(count($db->all("SELECT 1 FROM marketplace_stock_requests WHERE state='queued'"))===2
        &&array_sum(array_column($fixture->gateways,'posts'))===0,'Stale source pauses both writes without expiring them.');
    $db->run("UPDATE inventory_catalog_jobs SET last_success=? WHERE provider='n11'",[gmdate('c',$now-10)]);
    $db->run("UPDATE inventory_listings SET source_quantity=2 WHERE provider='n11'");
    $fixture->tick();
    requireRecovery(array_sum(array_column($fixture->gateways,'posts'))===0,'A conflicting source cannot be overwritten by cached evidence.');
    $db->run("UPDATE inventory_listings SET source_quantity=4 WHERE provider='n11'");
    for($attempt=0;$attempt<4;$attempt++)$fixture->tick();
    requireRecovery(count($db->all("SELECT 1 FROM marketplace_stock_requests WHERE state='succeeded'"))===2
        &&$fixture->gateways['hepsiburada']->posts===1&&$fixture->gateways['trendyol']->posts===1
        &&$fixture->gateways['n11']->posts===0,'Recovery verifies both peers once without touching the source.');
    $db->run('UPDATE marketplace_listing_transfers SET due=0');
    $worker->tick();
    $db->run('UPDATE '.InventoryCommonStock::TABLE.' SET next_run=0');
    requireRecovery($dispatch->tick()&&!$dispatch->tick()&&count($db->all('SELECT 1 FROM marketplace_listing_transfers'))===1,
        'Settled old transfers are not recycled.');
    $settled=$common->pending(2,$card);
    $projection->apply(2,[...$sale,'lineKey'=>str_repeat('d',64),'placedAt'=>gmdate('c',$stale-300)],5);
    requireRecovery($common->pending(2,$card)===$settled,'An older sale cannot supersede settled stock.');
    $db->run('UPDATE marketplace_stock_requests SET created=?',[gmdate('c',$stale-10)]);
    $projection->apply(2,[...$sale,'lineKey'=>str_repeat('e',64),'placedAt'=>gmdate('c',$now-100)],6);
    $db->run('UPDATE '.InventoryCommonStock::TABLE.' SET observed_after=?,next_run=0',[$stale]);
    $projection->apply(2,[...$sale,'lineKey'=>str_repeat('f',64),'placedAt'=>gmdate('c',$now-80)],7);
    requireRecovery((int)$common->pending(2,$card)['movement']===-2,'New orders retain unfinished movements after a long outage.');
    $db->run('UPDATE '.InventoryCommonStock::TABLE.' SET observed_after=?,next_run=0',[$stale]);
    $db->run("UPDATE marketplace_stock_requests SET created=?,request_id=? WHERE request_id LIKE 'pilot:trendyol:%'",
        [gmdate('c',$now-60),'pilot:trendyol:edit-'.str_repeat('1',24).'-'.str_repeat('2',16)]);
    requireRecovery($dispatch->tick()&&!$dispatch->tick()&&(int)$common->pending(2,$card)['next_run']===PHP_INT_MAX,
        'A later confirmed manual stock edit retires the old automatic revision.');
    $manual=$common->pending(2,$card);
    $projection->apply(2,[...$sale,'lineKey'=>str_repeat('1',64),'placedAt'=>gmdate('c',$now-8400)],8);
    requireRecovery($common->pending(2,$card)===$manual,'A delayed sale cannot overwrite a later manual edit.');

    // A seller clock three hours ahead must not move the proof window beyond the actual order import.
    $future=gmdate('c',time()+10800);
    $projection->apply(2,[...$sale,'lineKey'=>str_repeat('2',64),'placedAt'=>$future],9);
    $fresh=$common->pending(2,$card);
    requireRecovery((int)$fresh['event_from']===(int)$fresh['observed_after']
        &&$fresh['movements']['n11']['from']===(int)$fresh['observed_after'],'Cap both persisted evidence timestamps.');
    requireRecovery($db->one('SELECT placed_at FROM inventory_balances WHERE company_id=2 AND line_key=?',
        [str_repeat('2',64)])['placed_at']===$future,'Preserve original seller order timestamps.');
    $observed=time()-30;
    $db->run("UPDATE inventory_listings SET source_quantity=3,observed_at=? WHERE company_id=2 AND provider='n11'",[gmdate('c',$observed+15)]);
    $legacy=$fresh;
    $legacy['observed_after']=$observed;
    $legacy['event_from']=strtotime($future);
    $legacy['movements']['n11']['from']=strtotime($future);
    unset($legacy['detail_version']);
    $record=static function(array $changes,int $at)use($db):void{
        $db->run("INSERT INTO audit(company_id,action,after_value,created) VALUES(2,'catalog_observed:n11',?,?)",
            [json_encode(['listing'=>'source-n11','changes'=>$changes],JSON_THROW_ON_ERROR),gmdate('c',$at)]);
    };
    $record(['quantity'=>['before'=>4,'after'=>3]],$observed-1);
    requireRecovery($common->sourceQuantity(2,$legacy)===null,'A change before order observation is not valid proof for a skewed order.');
    $record(['quantity'=>['before'=>4,'after'=>3]],$observed+5);
    for($i=0;$i<25;$i++)$record(['title'=>['before'=>'A','after'=>'B']],$observed+10);
    requireRecovery($common->sourceQuantity(2,$legacy)===3,'Unrelated content changes must not hide a verified stock movement.');
    unset($legacy['movements']);
    requireRecovery($common->sourceQuantity(2,$legacy)===3,'Recover older single-source rows without detail records.');
    $record(['quantity'=>['before'=>6,'after'=>3]],$observed+15);
    requireRecovery($common->sourceQuantity(2,$legacy)===null,'A newer conflicting quantity must still block automatic writes.');
}finally{
    unlink($key);
}
echo "Gecikmiş satış, uzun kesinti, kanıt kontrolü ve tek seferlik stok aktarımı doğrulandı.\n";

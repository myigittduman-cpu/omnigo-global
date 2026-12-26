<?php
declare(strict_types=1);

require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/support/MarketplaceStockPilotFixture.php';

use Omnigo\{DirectMarketplaceOrderStock,IntegrationVault,InventoryCommands,InventoryCommonStock,InventoryCommonStockDispatch,InventoryProjection,InventoryRead,MarketplaceListingTransfers,MarketplaceListingTransferWorker,MarketplaceStockJob,MarketplaceStockPilot,MarketplaceStockSchema,ProductStockTransfer,RecentOrderSchema};

function check(bool $condition,string $message): void
{
    if(!$condition)throw new RuntimeException($message);
}

$fixture=new MarketplaceStockPilotFixture();
$db=$fixture->db;
$db->run("UPDATE companies SET name='FIESTA ANKASTRE' WHERE id=2");
MarketplaceStockSchema::installAccess($db);
$db->run('INSERT INTO marketplace_model_access VALUES(2,1)');
MarketplaceListingTransfers::install($db);
RecentOrderSchema::install($db);
$card=$fixture->inputs['hepsiburada']['productKey'];
$db->run('UPDATE inventory_listings SET product_key=? WHERE company_id=2',[$card]);
$key=tempnam(sys_get_temp_dir(),'shared-stock-vault-');
try{
    file_put_contents($key,random_bytes(32));
    $vault=new IntegrationVault($db,$key);
    foreach(['hepsiburada','n11','trendyol'] as $provider)$vault->save(2,['enabled'=>true],$provider);
    $db->run("UPDATE records SET updated=? WHERE company_id=2 AND kind LIKE 'integration_%'",[gmdate('c',time()-200)]);
    $projection=new InventoryProjection($db);
    $transfers=new MarketplaceListingTransfers($db,$vault);
    $worker=new MarketplaceListingTransferWorker($db,MarketplaceStockPilot::load());
    foreach($fixture->gateways as $gateway)$gateway->receiptStatus='done';
    $common=new InventoryCommonStock($db);
    $dispatch=new InventoryCommonStockDispatch($db,$vault);
    $db->run("UPDATE inventory_listings SET source_quantity=5,observed_at=? WHERE company_id=2",[gmdate('c')]);
    $db->run("UPDATE inventory_listings SET evidence=? WHERE provider='n11'",['{"saleActive":1}']);
    $line=['provider'=>'n11','lineKey'=>hash('sha256','release-test'),'productKey'=>$card,'orderNumber'=>'test',
        'placedAt'=>gmdate('c',time()-3600),'ordered'=>3,'cancelled'=>0,'returned'=>0];
    $projection->apply(2,$line,1);
    $sale=$common->pending(2,$card);
    check($common->confirmReference(2,$card,5,$sale['revision']),'Verify the post-sale balance.');
    $product=['sku'=>'sku','quantity'=>3,'netQuantity'=>3,'lineId'=>'a','shippingState'=>'delivered'];
    $claim=['id'=>'one','orderNumber'=>'test','orderLineId'=>'a','status'=>'APPROVED','quantity'=>2];
    $normalize=static function(array $claim)use($product):array{
        return Omnigo\InventoryOrderLines::normalize('n11',['externalId'=>'test','createdAt'=>gmdate('c'),'products'=>[$product]],
            [['orderNumber'=>'test','products'=>[$product]]],new Omnigo\ApprovedReturnIndex('n11',[$claim,$claim]))[0];
    };
    check(empty($normalize([...$claim,'status'=>'MANUAL_REFUND'])['confirmedReturn']),'A financial adjustment is not a receipt.');
    check(empty($normalize([...$claim,'status'=>'PENDING'])['confirmedReturn']),'A pending claim cannot restore stock.');
    $approved=$normalize($claim);
    check($approved['confirmedReturn']===2&&$approved['returned']===2,'Deduplicate the approved line.');
    $update=[...$line,'returned'=>$approved['returned'],'confirmedReturn'=>$approved['confirmedReturn']];
    $projection->apply(2,$update,2);
    $revision=$common->pending(2,$card)['revision'];
    $projection->apply(2,$update,3);
    check($common->pending(2,$card)['revision']===$revision,'Do not add twice.');
    $db->run('UPDATE '.InventoryCommonStock::TABLE.' SET observed_after=? WHERE company_id=2',[time()-3]);
    $pending=$common->pending(2,$card);
    check($common->sourceQuantity(2,$pending)===7,'Two confirmed units restore exactly two.');
    $db->run("UPDATE inventory_listings SET source_quantity=7 WHERE provider='n11'");
    check($common->sourceQuantity(2,$pending)===7,'Already restored at source.');
    $db->run("UPDATE inventory_listings SET source_quantity=8 WHERE provider='n11'");
    check($common->sourceQuantity(2,$pending)===null,'Unrelated changes block the write.');
    $db->run("UPDATE inventory_listings SET source_quantity=5 WHERE provider='n11'");
    check($dispatch->tick(),'Dispatch the return.');
    $plan=$transfers->latest(2,$card);
    check(count($plan['changes'])===3&&isset($plan['changes']['n11']),'The source is also a target when it has not restored stock.');
    foreach($plan['changes'] as $change)check($change===['quantity'=>7,'priceCents'=>null],'Only stock may change.');
    $worker->tick();
    // The marketplace returns the units after enqueue but before the worker's live check.
    $fixture->gateways['n11']->quantity=7;
    for($i=0;$i<5;$i++)$fixture->tick();
    check($fixture->gateways['n11']->posts===0,'An already restored quantity must not be posted.');
    check((int)$db->one("SELECT COUNT(*) n FROM marketplace_stock_requests WHERE state='succeeded'")['n']===3,
        'The live source acknowledgement and both peers must all succeed.');
    foreach(['n11','hepsiburada','trendyol'] as $channel)
        check($fixture->gateways[$channel]->quantity===7,'Verify the simulated readback for '.$channel);
    $db->run("UPDATE inventory_listings SET source_quantity=7 WHERE company_id=2");
    check($common->confirmReference(2,$card,7,$revision),'Confirm readbacks.');
    $projection->apply(2,[...$update,'cancelled'=>1],4);
    $db->run('UPDATE '.InventoryCommonStock::TABLE.' SET observed_after=? WHERE company_id=2',[time()-3]);
    check($common->sourceQuantity(2,$common->pending(2,$card))===8,'Release the remaining cancelled unit only.');
}finally{
    if(is_file($key))unlink($key);
}
echo "Confirmed returns and cancellation stock checks passed.\n";

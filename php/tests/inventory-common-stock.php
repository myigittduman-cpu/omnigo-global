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
Omnigo\OrderNotificationSchema::install($db);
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
    $content=new Omnigo\InventoryProductContent($db,new Omnigo\InventoryImageFile(sys_get_temp_dir()));
    $schema=$content->configuration(2,$card)['sellerFieldSchema'];
    $channels=array_diff_key(MarketplaceStockJob::CHANNELS,['shopify'=>true]);
    check(count($schema)===11&&!array_diff_key($channels,$schema),'Only the eleven publication channels receive the Fiesta manual options.');
    $drafts=[];
    foreach($channels as $provider=>$label){
        $flags=['stockOnly'=>true,'priceOnly'=>true];
        check($schema[$provider]['stockOnly']['type']==='flag'&&$schema[$provider]['priceOnly']['type']==='flag','Both choices must be checkboxes.');
        $drafts[$provider]=['provider'=>$provider,'sellerFields'=>Omnigo\ListingDraftFields::values($provider,$flags,$schema)];
    }
    $db->run('INSERT INTO inventory_product_content(company_id,product_key,payload,version) VALUES(2,?,?,1)',
        [$card,json_encode(['listingDrafts'=>$drafts],JSON_THROW_ON_ERROR)]);
    $blocks=$transfers->manualBlocks(2,$card);
    foreach($channels as $label)check($blocks[$label]===['priceCents'=>true,'quantity'=>true],'Every selected channel must enforce both saved choices.');
    $db->run('DELETE FROM inventory_product_content WHERE company_id=2 AND product_key=?',[$card]);
    $saved=$content->configure(2,$card,['version'=>0,'section'=>'newListingDrafts','drafts'=>[
        ['provider'=>'n11','sellerFields'=>['priceOnly'=>true]],['provider'=>'trendyol','sellerFields'=>['stockOnly'=>true]]
    ]]);
    $blocks=$transfers->manualBlocks(2,$card);
    check(count($blocks)===2&&!empty($blocks['n11']['quantity'])&&!empty($blocks['Trendyol']['priceCents']),
        'The saved choices on two different channels must not affect each other.');
    $content->configure(2,$card,['version'=>$saved['version'],'section'=>'listingDraft',
        'draft'=>['provider'=>'trendyol','sellerFields'=>['stockOnly'=>false]]]);
    check($transfers->manualBlocks(2,$card)===['n11'=>['quantity'=>true]],'Clearing a checkbox must release only its own channel.');
    $preferences=static function(bool $stockOnly,bool $priceOnly)use($db,$card):void{
        $draft=['provider'=>'hepsiburada','sellerFields'=>compact('stockOnly','priceOnly')];
        $payload=['images'=>[],'descriptions'=>array_fill(0,6,''),'listingDrafts'=>['hepsiburada'=>$draft]];
        $db->run('INSERT OR REPLACE INTO inventory_product_content(company_id,product_key,payload,version) VALUES(2,?,?,1)',[$card,json_encode($payload,JSON_THROW_ON_ERROR)]);
    };
    $preferences(false,false);
    check($transfers->manualBlocks(2,$card)===[],'Unchecked preferences must not restrict a manual edit.');
    $preferences(true,true);
    $restricted=array_column($transfers->editor(2,$card,manual:true)['lines'],null,'provider');
    check($restricted['Hepsiburada']['manualBlocks']===['priceCents'=>true,'quantity'=>true]
        &&!isset($restricted['n11']['manualBlocks'])&&!array_column($transfers->editor(2,$card)['lines'],'manualBlocks'),
        'Only the selected provider and the manual editor may expose these restrictions.');
    foreach([['priceCents'=>10000],['quantity'=>0]] as $change){
        try{
            $transfers->submit(2,['cardKey'=>$card,'confirmed'=>true,'requestId'=>'test-manual-guard-001',
                'changes'=>[['provider'=>'Hepsiburada',...$change]]],$fixture->actor,commonEdit:true);
            throw new RuntimeException('A blocked manual field reached the queue.');
        }catch(DomainException $error){check(str_contains($error->getMessage(),'manuel gönderim'),'The saved preference must reject the manual field.');}
    }
    $preferences(false,true);
    check($transfers->manualBlocks(2,$card)===['Hepsiburada'=>['quantity'=>true]],'Price only must still allow a manual price.');
    $line=['provider'=>'n11','lineKey'=>str_repeat('a',64),'productKey'=>$card,'orderNumber'=>'N11-ORDER',
        'placedAt'=>gmdate('c',time()-100),'ordered'=>1,'cancelled'=>0,'returned'=>0];

    $projection->apply(2,$line,1);
    $sale=$common->pending(2,$card);
    $projection->apply(2,$line,2);
    check($common->pending(2,$card)===$sale&&!$common->enabled(1),'Repeated scans and separate stores must not enqueue a second stock movement.');
    check($dispatch->tick()&&$transfers->latest(2,$card)['requestId']===null,'An order must wait for a fresh source catalogue observation.');

    $observe=function(int $before,int $after)use($db,$card,$fixture){
        $now=gmdate('c',time()-1);
        $db->run('UPDATE '.InventoryCommonStock::TABLE.' SET observed_after=?,next_run=0 WHERE product_key=?',[time()-2,$card]);
        $db->run("UPDATE inventory_listings SET source_quantity=?,observed_at=? WHERE provider='n11'",[$after,$now]);
        $fixture->gateways['n11']->quantity=$after;
        $evidence=['listing'=>'source-n11','changes'=>['quantity'=>['before'=>$before,'after'=>$after]]];
        $db->run('INSERT INTO audit(company_id,action,after_value,created) VALUES(?,?,?,?)',[2,'catalog_observed:n11',json_encode($evidence,JSON_THROW_ON_ERROR),$now]);
    };
    $db->pdo->beginTransaction();
    $observe(1,0);
    $db->run("INSERT INTO inventory_listings SELECT company_id,provider,?, ?,product_key,sku,evidence,1,observed_at FROM inventory_listings WHERE company_id=2 AND provider='n11'",[str_repeat('9',64),'retired']);
    check($common->sourceQuantity(2,$common->pending(2,$card))===null,'Two current offers must block automatic updates');
    $db->run("INSERT OR REPLACE INTO inventory_catalog_verified_passes VALUES(2,'n11',?,?)",[time()-45,time()]);
    $db->run("UPDATE inventory_listings SET observed_at=? WHERE remote_id='retired'",[gmdate('c',time()-86400)]);
    $db->run("UPDATE audit SET after_value=replace(after_value,'source-n11','retired') WHERE action='catalog_observed:n11'");
    check($common->sourceQuantity(2,$common->pending(2,$card))===null,'Archived audit cannot authorize a stock movement');
    $db->run("UPDATE audit SET after_value=replace(after_value,'retired','source-n11') WHERE action='catalog_observed:n11'");
    check($common->sourceQuantity(2,$common->pending(2,$card))===0,'Last sale on the current offer must survive an archived SKU duplicate');
    $db->pdo->rollBack();
    $observe(5,4);
    $db->run("UPDATE inventory_listings SET source_quantity=8 WHERE provider='Trendyol'");
    check($dispatch->tick(),'The verified sale is ready for the compatible peer.');
    $plan=$transfers->latest(2,$card);
    check($plan['changes']===['Hepsiburada'=>['quantity'=>4,'priceCents'=>null]],
        'An unexplained difference cannot stop the compatible peer.');
    $worker->tick();
    $fixture->tick();
    $fixture->tick();
    $db->run('UPDATE marketplace_listing_transfers SET due=0');
    $worker->tick();

    $db->run("UPDATE inventory_listings SET source_quantity=5 WHERE provider='Trendyol'");
    $db->run('UPDATE '.InventoryCommonStock::TABLE.' SET next_run=0,observed_after=?',[time()-10800]);
    check($dispatch->tick(),'A later catalogue read lets the second peer catch up after an interruption.');
    $plan=$transfers->latest(2,$card);
    check(array_keys($plan['changes'])===['Trendyol']&&$plan['changes']['Trendyol']['quantity']===4,
        'The second peer receives the verified quantity without repeating the first send.');
    check($worker->tick(),'The durable transfer creates the remaining stock request.');
    $fixture->tick();
    $fixture->tick();
    $rows=$db->all('SELECT request_id,quantity FROM marketplace_stock_requests ORDER BY request_id');
    check(count($rows)===2&&(int)$rows[0]['quantity']===4&&(int)$rows[1]['quantity']===4,'Exact peer quantities are queued once.');
    check($fixture->gateways['n11']->posts===0&&$fixture->gateways['hepsiburada']->quantity===4
        &&$fixture->gateways['trendyol']->quantity===4,'The source order is not deducted again. Both peers confirm 4.');
    $db->run("UPDATE inventory_listings SET source_quantity=4 WHERE provider IN ('Hepsiburada','Trendyol')");
    $db->run('UPDATE marketplace_listing_transfers SET due=0');
    $worker->tick();
    check($common->completed(2,$common->pending(2,$card)),'Peer readback closes the transfer.');

    $projection->apply(2,[...$line,'returned'=>1],3);
    $observe(4,5);
    $dispatch->tick();
    $return=$transfers->latest(2,$card);
    check(array_column($return['changes'],'quantity')===[5,5]&&!isset($return['changes']['n11']),'A confirmed restock fans out the source value.');
    $worker->tick();
    for($attempt=0;$attempt<4;$attempt++)$fixture->tick();
    $db->run("UPDATE inventory_listings SET source_quantity=5 WHERE provider IN ('Hepsiburada','Trendyol')");
    $db->run('UPDATE marketplace_listing_transfers SET due=0 WHERE done=0');
    $worker->tick();
    check($fixture->gateways['hepsiburada']->quantity===5&&$fixture->gateways['trendyol']->quantity===5,'Verified return reaches both peers.');

    $projection->apply(2,[...$line,'lineKey'=>str_repeat('b',64),'placedAt'=>gmdate('c',time()-86400)],4);
    check($common->pending(2,$card)['transfer_id']===$return['requestId'],'Historical sales are not reprocessed.');

    $manual=['productKey'=>$card,'amount'=>7,'requestId'=>'test-stock-absolute-001'];
    $service=new ProductStockTransfer($db,$vault);
    $filtered=$service->submit(2,[...$manual,'requestId'=>'test-manual-guard-002'],$fixture->actor);
    check(!isset($filtered['changes']['Hepsiburada'])&&count($filtered['changes'])===2,'Manual stock must skip price-only offers without disturbing automatic stock.');
    $db->run('DELETE FROM marketplace_listing_transfers WHERE company_id=2 AND request_id=?',[$filtered['requestId']]);
    $preferences(false,false);
    $edit=$service->submit(2,$manual,$fixture->actor);
    $preferences(false,true);
    check(array_column($edit['changes'],'quantity')===[7,7,7]&&$service->submit(2,$manual,$fixture->actor)===$edit,
        'A shared edit queues one identical amount for all eligible channels and is idempotent.');
    $detail=(new InventoryRead($db))->productDetail(2,$card)['items'][0];
    check($detail['quantity']===5&&$detail['storeQuantity']===null,'Requested stock must not become the local stock before marketplace readback.');
    try{
        (new InventoryCommands($db))->submit(2,[],10);
        throw new RuntimeException('An independent manual adjustment was accepted.');
    }catch(DomainException){}
    check(!$db->one('SELECT * FROM inventory_shared_stock WHERE company_id=2'),'There is no separate stock balance.');

    $worker->tick();
    for($attempt=0;$attempt<6;$attempt++)$fixture->tick();
    check($fixture->gateways['n11']->quantity===7&&$fixture->gateways['hepsiburada']->quantity===7
        &&$fixture->gateways['trendyol']->quantity===7,'A common edit is read back from each of the three marketplaces.');
    $db->run('UPDATE inventory_listings SET source_quantity=7');
    $db->run('UPDATE marketplace_listing_transfers SET due=0 WHERE done=0');
    $worker->tick();
    check((new InventoryRead($db))->productDetail(2,$card)['items'][0]['quantity']===7,'Omnigo displays the verified marketplace count.');

    $preferences(false,false);
    $service->submit(2,[...$manual,'amount'=>8,'requestId'=>'test-stock-absolute-002'],$fixture->actor);
    $worker->tick();
    $projection->apply(2,[...$line,'lineKey'=>str_repeat('c',64)],5);
    $fixture->tick();
    $fixture->tick();
    $fixture->tick();
    check($fixture->gateways['n11']->quantity===7&&$fixture->gateways['hepsiburada']->quantity===7
        &&$fixture->gateways['trendyol']->quantity===7,'A new order invalidates a quantity left waiting in the outbox.');

    $db->run("INSERT INTO inventory_listings VALUES(2,'Amazon Türkiye',?,'amz-source',?,'SKU-32',?,5,?)",
        [hash('sha256','amz-source'),$card,'{"saleActive":1}',gmdate('c')]);
    $direct=new DirectMarketplaceOrderStock($db);
    $amazon=['externalId'=>'403-0000000-0000000','createdAt'=>gmdate('c',time()-100),'state'=>'SHIPPING',
        'stockFulfillment'=>'AMAZON','products'=>[['lineId'=>'amz-line','sku'=>'SKU-32','quantity'=>1]]];
    $previous=$common->pending(2,$card);
    $db->transaction(fn()=>$direct->apply(2,'amazontr',$amazon,[]));
    check($common->pending(2,$card)===$previous,'Amazon fulfilled orders do not affect merchant stock.');

    $db->run("UPDATE companies SET name='VİZYONA' WHERE id=2");
    check($content->configuration(2,$card)['sellerFieldSchema']===[],'Vizyona must not acquire the Fiesta options.');
    $prior=$common->pending(2,$card);
    $projection->apply(2,[...$line,'lineKey'=>str_repeat('d',64)],6);
    check(!$common->enabled(2)&&!MarketplaceStockJob::allowed($db,MarketplaceStockPilot::load(),2)
        &&!(new Omnigo\MarketplaceStockPolicy($db))->option(2)&&!$dispatch->tick()&&$common->pending(2,$card)===$prior,
        'Vizyona reads its own catalogue without enqueuing common stock sends.');
    $db->run("UPDATE companies SET name='TERZİOĞLU SHOP' WHERE id=2");
    $preferences(true,true);
    check($transfers->manualBlocks(2,$card)===[],'A different tenant with the same settings remains unaffected.');
    $db->run('DELETE FROM inventory_product_content WHERE company_id=2 AND product_key=?',[$card]);
    $shopStock=(new InventoryRead($db))->productDetail(2,$card);
    $shopEditor=$transfers->editor(2,$card);
    check($content->configuration(2,$card)['sellerFieldSchema']===Omnigo\ListingDraftFields::CHANNELS,
        'The other store retains its original field schema.');
    try{
        $content->configure(2,$card,['version'=>0,'section'=>'listingDraft','draft'=>['provider'=>'n11','sellerFields'=>['priceOnly'=>true]]]);
        throw new RuntimeException('A Fiesta-only option was accepted in a different store.');
    }catch(InvalidArgumentException $error){check(str_contains($error->getMessage(),'taslak alanları'),'Another store must enforce its original schema.');}
    check($shopStock['settings']['marketplaceStockReadOnly']===true&&$shopEditor['commonStockOnly']&&$shopEditor['broadcastListings'],
        'Terzioğlu can send common stock and broadcast listing changes while displaying marketplace stock.');
    check($content->configuration(2,$card)['batchPublicationEnabled']&&!Omnigo\InventoryWorkflow::enabled($db,1),
        'Terzioğlu uses the detailed publication workflow without enabling it for another store.');
    // Two marketplaces take their own orders before either transfer starts.
    $db->run('UPDATE '.InventoryCommonStock::TABLE.' SET next_run=? WHERE company_id=2',[PHP_INT_MAX]);
    $db->run('UPDATE marketplace_listing_transfers SET done=1 WHERE company_id=2');
    $projection->apply(2,[...$line,'lineKey'=>str_repeat('e',64)],7);
    $projection->apply(2,[...$line,'provider'=>'Hepsiburada','ordered'=>2,'lineKey'=>str_repeat('f',64)],8);
    $observe(7,6);
    $now=gmdate('c',time()-1);
    $db->run("UPDATE inventory_listings SET source_quantity=5,observed_at=? WHERE provider='Hepsiburada'",[$now]);
    $db->run('INSERT INTO audit(company_id,action,after_value,created) VALUES(?,?,?,?)',
        [2,'catalog_observed:Hepsiburada',json_encode(['listing'=>'source-hepsiburada','changes'=>['quantity'=>['before'=>8,'after'=>5]]],JSON_THROW_ON_ERROR),$now]);
    check($common->sourceQuantity(2,$common->pending(2,$card))===null,'Inconsistent starting quantities must not produce a stock write.');
    $db->run("UPDATE audit SET after_value=? WHERE action='catalog_observed:Hepsiburada'",
        [json_encode(['listing'=>'source-hepsiburada','changes'=>['quantity'=>['before'=>7,'after'=>5]]],JSON_THROW_ON_ERROR)]);
    $db->run("UPDATE inventory_listings SET source_quantity=7 WHERE provider='Trendyol'");
    $pending=$common->pending(2,$card);
    check($common->sourceQuantity(2,$pending)===4,'Both confirmed movements must be applied to the same starting quantity.');
    check($dispatch->tick(),'Simultaneous sales schedule a verified common quantity.');
    $plan=$transfers->latest(2,$card);
    check(count($plan['changes'])===3&&array_unique(array_column($plan['changes'],'quantity'))===[4],
        'Both order sources and every compatible peer receive the correct common quantity.');
}finally{
    unlink($key);
}
echo "Pazaryeri kaynaklı satış, iade, stok gönderimi ve kuyruk doğrulandı.\n";

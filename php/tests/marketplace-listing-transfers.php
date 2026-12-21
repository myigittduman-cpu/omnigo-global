<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/support/MarketplaceStockPilotFixture.php';

use Omnigo\{BackupArchive,IntegrationVault,MarketplaceListingTransfers,MarketplaceListingTransferWorker,MarketplaceStockPilot,MarketplaceStockSchema};

function assertTransfer(bool $result,string $reason):void{
    if(!$result)throw new RuntimeException($reason);
}
$fixture=new MarketplaceStockPilotFixture();
$db=$fixture->db;
MarketplaceStockSchema::installAccess($db);
$db->run('INSERT INTO marketplace_model_access(company_id,enabled) VALUES(2,1)');
$card=$fixture->inputs['hepsiburada']['productKey'];
foreach(['n11','trendyol'] as $provider){
    $db->run('UPDATE inventory_listings SET product_key=? WHERE company_id=2 AND product_key=?',[$card,$fixture->inputs[$provider]['productKey']]);
}
$key=tempnam(sys_get_temp_dir(),'listing-transfer-vault-');
try{
    file_put_contents($key,random_bytes(32));
    $vault=new IntegrationVault($db,$key);
    foreach(['hepsiburada','n11','trendyol'] as $provider)$vault->save(2,['enabled'=>true],$provider);
    $db->run("UPDATE records SET updated=? WHERE company_id=2 AND kind LIKE 'integration_%'",[gmdate('c',time()-200)]);
    $transfers=new MarketplaceListingTransfers($db,$vault);
    $worker=new MarketplaceListingTransferWorker($db,MarketplaceStockPilot::load());
    $input=['cardKey'=>$card,'quantity'=>3,'priceCents'=>99900,'confirmed'=>true,'requestId'=>'test-transfer-sequence-0001'];
    $first=$transfers->submit(2,$input,$fixture->actor);
    assertTransfer(count($first['lines'])===7&&!$first['done']&&$transfers->submit(2,$input,$fixture->actor)===$first,'Yedi pazaryeri görünür, tekrar aynı işi kullanır.');
    $report=$transfers->status(2,$card,0);
    assertTransfer($report['pending']===1&&$report['items'][0]['requestId']===$first['requestId']
        &&$report['items'][0]['lines'][0]['quantity']===3&&$report['items'][0]['lines'][0]['priceCents']===99900,
        'Aktarım durumu bekleyen isteği ve gönderilen değerleri göstermeli.');
    assertTransfer($transfers->status(1,null,0)['items']===[],'Dosya Merkezi başka mağazanın aktarımını göstermemeli.');
    assertTransfer($transfers->status(2,$card,0,'completed')===['pending'=>1,'page'=>0,'pages'=>1,'items'=>[]]
        &&$transfers->status(2,$card,0,'incomplete')===$report,'Henüz tamamlanmayan satırlar yalnız kendi grubunda gösterilmeli.');
    try{
        $transfers->status(2,null,0,'unknown');
        throw new RuntimeException('Geçersiz aktarım grubu kabul edildi.');
    }catch(InvalidArgumentException){}
    $table=MarketplaceListingTransfers::TABLE;
    $restored=BackupArchive::restoredRow($table,$db->one('SELECT * FROM marketplace_listing_transfers'));
    assertTransfer(in_array($table,BackupArchive::TABLES,true)&&$restored['done']===1
        &&json_decode($restored['payload'],true)['lines'][0]['state']==='uncertain','Yedekten dönen bekleyen aktarım otomatik devam etmez.');
    assertTransfer($worker->tick(),'İlk pazaryeri sıradadır.');
    $stock=fn()=>$db->all('SELECT request_id FROM marketplace_stock_requests ORDER BY request_id');
    $prices=fn()=>$db->all('SELECT provider FROM marketplace_price_jobs ORDER BY provider');
    $next=function()use($db,$worker){
        $db->run('UPDATE marketplace_listing_transfers SET due=0 WHERE done=0');
        assertTransfer($worker->tick(),'Bekleyen aktarım bulunmalı.');
    };
    assertTransfer(count($stock())===1&&str_starts_with($stock()[0]['request_id'],'pilot:hepsiburada:')&&$prices()===[['provider'=>'hepsiburada']],
        'İlk adımda yalnızca ilk pazaryerinin stok ve fiyat işlemleri başlar.');
    $db->run("UPDATE marketplace_stock_requests SET state='succeeded'");
    $next();
    assertTransfer(count($stock())===1,'Fiyat kesinleşmeden ikinci pazaryeri başlamaz.');
    $db->run("UPDATE marketplace_price_jobs SET state='failed',message='Test reddi'");
    $next();$next();
    assertTransfer(count($stock())===2&&$prices()===[['provider'=>'hepsiburada'],['provider'=>'n11']],'İlk pazaryerinin hatası ikinciyi engellemez.');
    $db->run("UPDATE marketplace_stock_requests SET state='succeeded'");
    $db->run("UPDATE marketplace_price_jobs SET state='succeeded' WHERE provider='n11'");
    $next();
    // A changed connection after the click must never send the approved values to a new store.
    $db->run("UPDATE records SET version=version+1 WHERE company_id=2 AND kind='integration_trendyol'");
    $next();
    $last=$transfers->latest(2,$card);
    $states=array_column($last['lines'],'state','provider');
    assertTransfer($last['done']&&$states['Hepsiburada']==='failed'&&$states['n11']==='succeeded'
        &&$states['Trendyol']==='failed'&&count($stock())===2&&$states['PTT AVM']==='unconnected','Son durum kalıcıdır; bağlantı değişirse üçüncü kanal çağrılmaz.');
    try{
        $transfers->retry(2,['previousId'=>$last['requestId'],'provider'=>'Hepsiburada','requestId'=>'verify-only-test-0001',
            'confirmed'=>true,'verifyOnly'=>true],$fixture->actor);
        throw new RuntimeException('Yalnız doğrulama seçeneği tekrar gönderime dönüştü.');
    }catch(DomainException){}
    assertTransfer(count($stock())===2&&count($prices())===2,'Yalnız doğrulama başarısız fiyatı tekrar göndermemeli.');
    assertTransfer($transfers->latest(1,$card)['requestId']===null,'Başka mağaza önceki sonucu göremez.');
    assertTransfer($transfers->status(2,$card,null)['pending']===0,'Sonuçlanan aktarım bekleyen rozette kalmamalı.');
    $completed=$transfers->status(2,null,0,'completed');
    $incomplete=$transfers->status(2,null,0,'incomplete');
    assertTransfer(count($completed['items'])===1&&$completed['items'][0]['lines'][0]['provider']==='n11'
        &&$completed['items'][0]['requestId']===$first['requestId'],'Karma istekte yalnız başarılı satır tamamlananlar arasında olmalı.');
    assertTransfer(array_merge($incomplete['items'],$completed['items'])===$transfers->status(2,null,0)['items']
        &&$incomplete['items'][0]['lines'][0]['state']==='failed','Sonuçlanan isteğin başarısız satırları kaybolmamalı.');
    $editor=$transfers->editor(2,$card);
    assertTransfer(count($editor['lines'])===7&&$editor['product']['sku']!=='','Düzenleme penceresi stok kartı ve yedi pazaryerini döndürmeli.');
    $changes=['cardKey'=>$card,'confirmed'=>true,'requestId'=>'test-transfer-selected-0002','changes'=>[
        ['provider'=>'Hepsiburada','quantity'=>0],['provider'=>'n11','priceCents'=>84200],
    ]];
    assertTransfer(!$editor['broadcastListings'],'Broadcast must be off for other companies.');
    $bulk=[...$changes,'broadcastListings'=>true];
    $reject=function(array $input)use($transfers,$fixture){
        try{$transfers->submit(2,$input,$fixture->actor);}
        catch(\InvalidArgumentException){return;}
        throw new RuntimeException('Unexpected broadcast accepted.');
    };
    $reject($bulk);
    $db->run("UPDATE companies SET name='FIESTA ANKASTRE' WHERE id=2");
    assertTransfer($transfers->editor(2,$card)['broadcastListings'],'Fiesta broadcast enabled.');
    $reject([...$bulk,'changes'=>[['provider'=>'Shopify','quantity'=>0]]]);
    $reject([...$bulk,'changes'=>[['provider'=>'n11','quantity'=>0],['provider'=>'Trendyol','quantity'=>1]]]);
    $db->run("UPDATE companies SET name='Örnek B' WHERE id=2");
    $started=$transfers->submit(2,$changes,$fixture->actor);
    $reordered=[...$changes,'changes'=>array_reverse($changes['changes'])];
    assertTransfer($transfers->submit(2,$reordered,$fixture->actor)===$started,'Alan sırası değişse de aynı iş tekrar üretilmemeli.');
    $next();
    assertTransfer(count($stock())===3&&count($prices())===3,'Bir turda yalnızca iki seçili pazaryerinin değişen alanları kuyruğa alınmalı.');
    $result=$transfers->latest(2,$card,$changes['requestId']);
    $states=array_column($result['lines'],'state','provider');
    assertTransfer($states['Trendyol']==='skipped'&&$states['Hepsiburada']!=='skipped'&&$states['n11']!=='skipped',
        'Güncellenmeyen kanala iş açılmamalı ve seçili kanallar aynı turda ilerlemeli.');
    $second=[...$changes,'requestId'=>'test-transfer-selected-0003','changes'=>[['provider'=>'Hepsiburada','quantity'=>7],['provider'=>'n11','priceCents'=>84300]]];
    $transfers->submit(2,$second,$fixture->actor);
    $third=[...$second,'requestId'=>'test-transfer-selected-0004','changes'=>[['provider'=>'Hepsiburada','quantity'=>8]]];
    $transfers->submit(2,$third,$fixture->actor);
    $pending=$transfers->editor(2,$card)['pending'];
    assertTransfer(count($pending)===3&&$pending[1]['changes']['Hepsiburada']['quantity']===7,'Other sessions must see the ordered queue.');
    $db->run('UPDATE marketplace_listing_transfers SET due=? WHERE request_id=?',[time()+60,$changes['requestId']]);
    assertTransfer(!$worker->tick(),'A later job cannot bypass an outstanding receipt.');
    $db->run("UPDATE marketplace_stock_requests SET state='succeeded'");
    $db->run("UPDATE inventory_listings SET source_quantity=0 WHERE company_id=2 AND provider='Hepsiburada'");
    $db->run("UPDATE marketplace_price_jobs SET state='succeeded'");
    $next();$next();
    assertTransfer(count($stock())===4,'Next stock must use the confirmed quantity including zero.');
    assertTransfer(count($prices())===4,'A queued price must start after the earlier price settles.');
    $db->run("UPDATE marketplace_price_jobs SET state='succeeded'");
    $db->run("UPDATE marketplace_stock_requests SET state='succeeded'");
    $db->run("UPDATE inventory_listings SET source_quantity=6 WHERE company_id=2 AND provider='Hepsiburada'");
    $next();$next();
    assertTransfer(count($stock())===4&&$transfers->editor(2,$card)['pending']===[],'An intervening sale must stop a stale write.');
    assertTransfer(array_column($transfers->latest(2,$card)['lines'],'state','provider')['Hepsiburada']==='failed','The blocked write must be visible.');

    $newCard=$fixture->addListing('n11','closed-editor-offer','EDITOR-CARD');
    $keyForEditor=$newCard['productKey'];
    $db->run('UPDATE inventory_listings SET source_quantity=0,evidence=? WHERE listing_key=?',
        ['{"saleActive":0,"offerPriceCents":25000}',$newCard['listingKey']]);
    $db->run("INSERT INTO inventory_listings VALUES(2,'Hepsiburada',?,'order-sku:EDITOR-CARD',?,'EDITOR-CARD','{}',NULL,?)",
        [hash('sha256','editor-order-only'),$keyForEditor,gmdate('c')]);
    $editorLines=fn()=>array_column($transfers->editor(2,$keyForEditor)['lines'],null,'provider');
    $lines=$editorLines();
    assertTransfer($lines['Hepsiburada']['listingPresence']==='missing'&&$lines['Hepsiburada']['quantity']===null,
        'A verified catalogue with only an order placeholder has no offer for the stock card.');
    assertTransfer($lines['n11']['listingPresence']==='present'&&$lines['n11']['closed']&&$lines['n11']['quantity']===0,
        'A closed zero-stock offer is still present.');
    assertTransfer($lines['PTT AVM']['listingPresence']==='unverified','A disconnected provider cannot verify that an offer is missing.');
    $db->run('UPDATE inventory_products SET barcode=? WHERE company_id=2 AND product_key=?',['4006381333931',$keyForEditor]);
    $candidate=$fixture->addListing('hepsiburada','editor-gtin-candidate','OTHER-SELLER-CODE');
    $db->run('UPDATE inventory_listings SET evidence=? WHERE company_id=2 AND listing_key=?',
        ['{"saleActive":1,"sourceBarcode":"04006381333931","sourceCatalogId":"HB-verified-candidate"}',$candidate['listingKey']]);
    $line=$editorLines()['Hepsiburada'];
    assertTransfer($line['listingPresence']==='unmatched'&&$line['state']==='unverified'&&!$line['hasListing']&&$line['quantity']===null,
        'GTIN of a different stock card is a candidate and cannot become a writable target.');
    $closedResult=$transfers->submit(2,['cardKey'=>$keyForEditor,'confirmed'=>true,'requestId'=>'test-closed-editor-offer',
        'changes'=>[['provider'=>'n11','priceCents'=>3600000]]],$fixture->actor);
    $closedLine=array_column($closedResult['lines'],null,'provider')['n11'];
    assertTransfer($closedResult['done']&&$closedLine['state']==='missing'&&$closedLine['closed']
        &&$closedResult['changes']['n11']['priceCents']===3600000&&count($prices())===4,
        'A request records the desired price and closed offer reason even when nothing is sent.');
    $fixture->addListing('hepsiburada','new-editor-offer','EDITOR-CARD',$keyForEditor);
    $lines=$editorLines();
    assertTransfer($lines['Hepsiburada']['listingPresence']==='present'&&$lines['Hepsiburada']['state']==='waiting'&&$lines['Hepsiburada']['quantity']===5,
        'The next catalogue import exposes the matched offer as editable.');
    $firstPrice=$transfers->submit(2,['cardKey'=>$keyForEditor,'confirmed'=>true,'requestId'=>'retry-fixture-original-price',
        'changes'=>[['provider'=>'Hepsiburada','priceCents'=>3600000]]],$fixture->actor);
    $next();
    $db->run("UPDATE marketplace_price_jobs SET state='failed',message='Geçici gönderim hatası' WHERE state NOT IN ('succeeded','failed')");
    $next();
    $failed=$transfers->status(2,$keyForEditor,0)['items'][0];
    assertTransfer($failed['requestId']===$firstPrice['requestId']&&$failed['lines'][0]['retryable'],'A definite failure exposes the retry action.');
    assertTransfer($transfers->status(2,$keyForEditor,0,'incomplete')['items'][0]===$failed,'Filtre tekrar gönderim bilgilerini değiştirmemeli.');
    $retry=['previousId'=>$firstPrice['requestId'],'provider'=>'Hepsiburada','requestId'=>'retry-fixture-second-price','confirmed'=>true];
    $db->run("UPDATE companies SET name='FIESTA ANKASTRE' WHERE id=2");
    $drafts=['hepsiburada'=>['sellerFields'=>['stockOnly'=>true]]];
    $db->run('INSERT INTO inventory_product_content(company_id,product_key,payload,version) VALUES(2,?,?,1)',
        [$keyForEditor,json_encode(['listingDrafts'=>$drafts],JSON_THROW_ON_ERROR)]);
    try{
        $transfers->retry(2,$retry,$fixture->actor);
        throw new RuntimeException('A manual retry ignored the saved stock-only preference.');
    }catch(DomainException $error){assertTransfer(str_contains($error->getMessage(),'manuel gönderim'),'Retry must explain the manual restriction.');}
    $db->run('DELETE FROM inventory_product_content WHERE company_id=2 AND product_key=?',[$keyForEditor]);
    $db->run("UPDATE companies SET name='Örnek B' WHERE id=2");
    $retried=$transfers->retry(2,$retry,$fixture->actor);
    assertTransfer(!$retried['done']&&$retried===$transfers->retry(2,$retry,$fixture->actor),'A lost retry response resumes the same request.');
    $next();
    $db->run("UPDATE marketplace_price_jobs SET state='succeeded' WHERE state NOT IN ('succeeded','failed')");
    $next();
    assertTransfer($transfers->latest(2,$keyForEditor,$retry['requestId'])['lines'][0]['state']==='succeeded','Retry reaches the outbox and records the result.');
    $unknown=$transfers->submit(2,['cardKey'=>$keyForEditor,'confirmed'=>true,'requestId'=>'retry-fixture-uncertain-stock',
        'changes'=>[['provider'=>'Hepsiburada','quantity'=>6]]],$fixture->actor);
    $next();
    $db->run("UPDATE marketplace_stock_requests SET state='uncertain' WHERE product_key=? AND state='queued'",[$keyForEditor]);
    $next();
    $count=count($stock());
    $issues=array_column($transfers->status(2,$keyForEditor,0,'incomplete')['items'],null,'requestId');
    $uncertain=$issues[$unknown['requestId']]['lines'][0];
    assertTransfer($uncertain['details'][0]['state']==='uncertain'&&$uncertain['retryMode']==='verify','Belirsiz stok satırı doğrulama seçeneğiyle kalmalı.');
    $readbackInput=['previousId'=>$unknown['requestId'],'provider'=>'Hepsiburada','requestId'=>'retry-fixture-only-readback','confirmed'=>true];
    $readback=$transfers->retry(2,$readbackInput,$fixture->actor);
    assertTransfer($readback['readback']&&!$readback['done']&&$readback['requestId']===$unknown['requestId']
        &&count($stock())===$count&&$transfers->retry(2,$readbackInput,$fixture->actor)===$readback,
        'An uncertain submission resumes readback of the original request and never creates a duplicate write.');
    $db->run("UPDATE marketplace_stock_requests SET state='succeeded' WHERE product_key=? AND state='sending'",[$keyForEditor]);
    $next();
    assertTransfer($transfers->latest(2,$keyForEditor,$unknown['requestId'])['lines'][0]['state']==='succeeded',
        'Recovered receipts update the original displayed result.');

    foreach(['failed','succeeded'] as $priceState){
        $id='late-receipt-price-'.$priceState;
        $transfers->submit(2,['cardKey'=>$keyForEditor,'confirmed'=>true,'requestId'=>$id,
            'changes'=>[['provider'=>'Hepsiburada','quantity'=>4,'priceCents'=>120000]]],$fixture->actor);
        $next();
        $db->run("UPDATE marketplace_stock_requests SET state='uncertain',error='Waiting' WHERE product_key=? AND state='queued'",[$keyForEditor]);
        $db->run("UPDATE marketplace_price_jobs SET state='uncertain',message='Waiting' WHERE product_key=? AND state='queued'",[$keyForEditor]);
        $next();
        $counts=[count($stock()),count($prices())];
        $view=fn()=>$transfers->latest(2,$keyForEditor,$id)['lines'][0];
        $recheck=function()use($db,$worker,$id){
            $db->run('UPDATE marketplace_listing_transfers SET due=? WHERE done=1 AND due>0 AND request_id=?',[time(),$id]);
            assertTransfer($worker->tick(),'The original receipts remain scheduled without blocking the next transfer.');
        };
        $recheck();
        assertTransfer($view()['state']==='failed','An inconclusive response must not be reported as successful.');
        $db->run("UPDATE marketplace_stock_requests SET state='succeeded',error=NULL WHERE product_key=? AND state='uncertain'",[$keyForEditor]);
        if($priceState==='succeeded'){
            $db->run('UPDATE marketplace_listing_transfers SET due=0 WHERE request_id=?',[$id]);
            assertTransfer(!$worker->reconcileCompleted(1,$id)&&$view()['details'][0]['state']==='uncertain','Receipt lookup is tenant-scoped.');
            assertTransfer($worker->reconcileCompleted(2,$id),'Read back a legacy record without reopening the queue.');
        }else $recheck();
        assertTransfer($view()['details'][0]['state']==='succeeded'&&$view()['details'][1]['state']==='uncertain',
            'A late stock receipt must not validate the companion price.');
        $db->run("UPDATE marketplace_price_jobs SET state=?,message=? WHERE product_key=? AND state='uncertain'",
            [$priceState,$priceState==='failed'?'Rejected':null,$keyForEditor]);
        $recheck();
        assertTransfer($view()['state']===$priceState&&$view()['details'][1]['state']===$priceState,
            'Only a matching, successful price and stock may complete a line.');
        assertTransfer(!$worker->tick()&&[count($stock()),count($prices())]===$counts,'No duplicate writes or endless polling after settlement.');
    }
    $expired='expired-manual-request';
    $transfers->submit(2,['cardKey'=>$keyForEditor,'confirmed'=>true,'requestId'=>$expired,
        'changes'=>[['provider'=>'Hepsiburada','quantity'=>4]]],$fixture->actor);
    $db->run('UPDATE marketplace_listing_transfers SET created=? WHERE request_id=?',[(time()-90000)*1000000,$expired]);
    $next();
    assertTransfer($transfers->latest(2,$keyForEditor,$expired)['lines'][0]['state']==='failed'&&count($stock())===$counts[0],
        'An expired manual command cannot bypass confirmation during automatic recovery.');

    // Lose the marketplace POST response. The first read still returns five, the next one returns four.
    $fixture=new MarketplaceStockPilotFixture();
    $db=$fixture->db;
    MarketplaceStockSchema::installAccess($db);
    $db->run('INSERT INTO marketplace_model_access(company_id,enabled) VALUES(2,1)');
    $card=$fixture->inputs['hepsiburada']['productKey'];
    $vault=new IntegrationVault($db,$key);
    foreach(array_keys($fixture->gateways) as $channel)$vault->save(2,['enabled'=>true],$channel);
    $db->run("UPDATE records SET updated=? WHERE company_id=2 AND kind='integration_hepsiburada'",[gmdate('c',time()-200)]);
    $transfers=new MarketplaceListingTransfers($db,$vault);
    $worker=new MarketplaceListingTransferWorker($db,MarketplaceStockPilot::load());
    $delayed='delayed-stock-approval';
    $gateway=$fixture->gateways['hepsiburada'];
    $gateway->uncertain=true;
    $transfers->submit(2,['cardKey'=>$card,'confirmed'=>true,'requestId'=>$delayed,
        'changes'=>[['provider'=>'Hepsiburada','quantity'=>4]]],$fixture->actor);
    assertTransfer($worker->tick(),'A single stock write is queued.');
    $fixture->tick();
    $fixture->tick();
    $db->run('UPDATE marketplace_listing_transfers SET due=0 WHERE done=0');
    assertTransfer($worker->tick(),'The transfer first sees the uncertain receipt.');
    assertTransfer($gateway->posts===1&&$transfers->latest(2,$card,$delayed)['lines'][0]['details'][0]['state']==='uncertain',
        'A lost response must wait for the original marketplace result.');
    $gateway->quantity=4;
    $db->run("UPDATE marketplace_stock_requests SET next_run=? WHERE state='uncertain'",[time()-1]);
    assertTransfer($fixture->worker->tick(time()+30)&&$worker->tick(),'The background workers recover without a manual retry.');
    assertTransfer($gateway->posts===1&&$transfers->latest(2,$card,$delayed)['lines'][0]['state']==='succeeded'&&!$worker->tick(),
        'The original transfer is confirmed after just one marketplace write.');
}finally{
    unlink($key);
}

// The same request can span the two groups even before the worker finishes it.
$fixture=new MarketplaceStockPilotFixture();
$db=$fixture->db;
MarketplaceListingTransfers::install($db);
$transfers=new MarketplaceListingTransfers($db);
$card=$fixture->inputs['n11']['productKey'];
$alias=$fixture->inputs['hepsiburada']['productKey'];
$db->run('INSERT INTO company_profiles(company_id,payload) VALUES (2,?)',
    [json_encode(['inventoryStockCodeIdentity'=>['members'=>[$alias=>$card]]],JSON_THROW_ON_ERROR)]);
$insert=function(string $id,string $key,array $lines,int $created,int $done=1)use($db):void{
    $db->run('INSERT INTO marketplace_listing_transfers (company_id,request_id,card_key,actor_id,payload,done,due,created)
        VALUES (2,?,?,10,?,?,0,?)',[$id,$key,json_encode(['lines'=>$lines],JSON_THROW_ON_ERROR),$done,$created]);
};
for($i=1;$i<=21;$i++){
    $insert('grouped-transfer-'.$i,$i%2?$alias:$card,[
        ['provider'=>'n11','state'=>'succeeded','hasListing'=>true],
        ['provider'=>'Hepsiburada','state'=>'succeeded','hasListing'=>true],
        ['provider'=>'Trendyol','state'=>$i===1?'checking':'failed','hasListing'=>true],
        ['provider'=>'Pazarama','state'=>'skipped','hasListing'=>true],
        ['provider'=>'PTT AVM','state'=>'unconnected','hasListing'=>false],
    ],$i*1000,$i===1?0:1);
}
$insert('empty-transfer-record',$card,[],22000);
$insert('other-card-transfer',$fixture->inputs['trendyol']['productKey'],[['provider'=>'n11','state'=>'waiting','hasListing'=>true]],23000,0);
foreach(['completed'=>[3,42],'incomplete'=>[2,21]] as $group=>[$pages,$count]){
    $items=[];
    for($page=0;$page<$pages;$page++){
        $report=$transfers->status(2,$alias,$page,$group);
        assertTransfer($report['page']===$page&&$report['pages']===$pages&&$report['pending']===1,'Gruplama sayfalama öncesinde ve tek stok kartı kapsamında yapılmalı.');
        $items=array_merge($items,$report['items']);
    }
    foreach([50,100] as $size)assertTransfer($transfers->status(2,$alias,0,$group,$size)['items']===$items,'Aktarım boyutu satır sırası veya grubunu değiştirmemeli.');
    assertTransfer(count($items)===$count&&$transfers->status(2,$card,99,$group)===$report,'Son sayfa ve bağlı stok kartları aynı olmalı.');
    assertTransfer(count(array_unique(array_map(static fn($item)=>$item['requestId'].':'.$item['lines'][0]['provider'],$items)))===$count,'Sayfalar arasında satır tekrarlanmamalı.');
    if($group==='incomplete')assertTransfer($items[0]['lines'][0]['state']==='checking'&&!$items[0]['done'],'Bekleyen satırın önceliği ve durumu korunmalı.');
    foreach($items as $item){
        assertTransfer($item['productKey']===$card&&(($item['lines'][0]['state']==='succeeded')===($group==='completed')),'Her satır yalnız kendi grubunda görünmeli.');
    }
    assertTransfer($transfers->status(2,null,null,$group)===['pending'=>2]&&$transfers->status(1,null,0,$group)['items']===[],'Genel bekleme rozeti filtreden bağımsız ve mağaza ile sınırlı olmalı.');
}
echo "Sıralı ve kalıcı stok kartı aktarımı doğrulandı.\n";

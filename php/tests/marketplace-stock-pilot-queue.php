<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/support/MarketplaceStockPilotFixture.php';

use Omnigo\{HttpError,MarketplaceStockJob};

$checks=0;
function pilotCheck(bool $condition,string $message):void
{
    global $checks;
    if(!$condition)throw new RuntimeException($message);
    $checks++;
}
function pilotRejects(callable $action,string $message):void
{
    try {$action();} catch(DomainException|HttpError|OutOfBoundsException|InvalidArgumentException) {
        pilotCheck(true,$message);
        return;
    }
    throw new RuntimeException($message);
}

foreach(array_intersect_key(MarketplaceStockJob::CHANNELS,array_flip(['hepsiburada','n11','trendyol'])) as $channel=>$label){
    $f=new MarketplaceStockPilotFixture();
    $gateway=$f->gateways[$channel];
    $result=$f->submit($channel);
    $id=$result['requestId'];
    pilotCheck($result['provider']===$label&&$result['state']==='queued'&&!$result['complete'],"$label sıfır gönderim onayı bekliyor");
    pilotCheck($f->submit($channel)===$result,"$label ikinci tıklama aynı işlemi döndürür");
    $f->tick();
    pilotCheck($f->status($id)==='accepted'&&$gateway->posts===1&&$gateway->quantity===0&&$gateway->reads===1,"$label tek stok gönderimi kabul edildi");
    $f->tick();
    pilotCheck($f->status($id)==='accepted'&&$gateway->polls===1&&$gateway->posts===1,"$label ara durum başarıya dönüştürülmedi");
    // A zero-stock listing may disappear from the active catalog while its write is being confirmed.
    $f->db->run("UPDATE inventory_listings SET evidence=JSON_SET(evidence,'$.saleActive',0),source_quantity=0 WHERE company_id=2 AND provider=?",[$label]);
    $gateway->receiptStatus='done';
    $f->tick();
    pilotCheck($f->status($id)==='succeeded'&&$gateway->posts===1&&$gateway->reads===2,"$label satış kapanınca nihai adet yine kaynaktan okunur");
    pilotCheck((int)$f->db->one('SELECT COUNT(*) n FROM audit WHERE company_id=2')['n']===1,"$label tek doğrulama kaydı");
    pilotCheck($f->submit($channel)['state']==='succeeded',"$label satıştan kalkan ilan için aynı kimlikle tekrar okunan talep değişmez");
    foreach($f->gateways as $other=>$unrelated)if($other!==$channel)pilotCheck($unrelated->posts===0&&$unrelated->reads===0,"$label diğer kanala ulaşmadı");
    pilotCheck($f->legacy->posts===0&&$f->legacy->reads===0,"$label önceki stok entegrasyonuna ulaşmadı");
}

$f=new MarketplaceStockPilotFixture();
$input=$f->inputs['n11'];
pilotRejects(fn()=>$f->queue->submit(2,[...$input,'provider'=>'Pazarama'],$f->actor),'Genel mağaza izni Pazarama manuel gönderimini açmaz');
pilotRejects(fn()=>$f->queue->submit(1,$input,$f->actor),'Pilot dışındaki mağaza stok yazamaz');
pilotRejects(fn()=>$f->queue->submit(2,$input,['role'=>'client','id'=>20]),'Mağaza kullanıcısı stok yazamaz');
pilotRejects(fn()=>$f->queue->submit(2,array_replace($input,['sourceQuantity'=>4]),$f->actor),'Eski kaynak adedine verilen onay geçersiz');
pilotRejects(fn()=>$f->queue->submit(2,array_replace($input,['confirmed'=>false]),$f->actor),'Açık stok gönderimi onayı gerekir');
pilotRejects(fn()=>$f->queue->submit(2,array_replace($input,['provider'=>'Trendyol']),$f->actor),'Bir pazaryerine ait hedef diğerine kullanılamaz');
$f->db->run("UPDATE inventory_listings SET evidence='{\"saleActive\":false}' WHERE company_id=2 AND provider='n11'");
pilotRejects(fn()=>$f->submit('n11'),'Pasif ilana baştan stok gönderilemez');
pilotCheck((int)$f->db->one('SELECT COUNT(*) n FROM marketplace_stock_requests')['n']===0,'Reddedilen gönderimler kuyruğa girmedi');

$f=new MarketplaceStockPilotFixture();
$input=$f->inputs['hepsiburada'];
$f->db->run('DELETE FROM inventory_listings WHERE company_id=2 AND provider=?',['n11']);
$f->inputs['n11']=$f->addListing('n11','source-hepsiburada','SKU-32',$input['productKey']);
$listings=new Omnigo\ActiveMarketplaceListings($f->db);
pilotCheck($listings->writableTarget(2,$input['productKey'],$input['listingKey'])===null,'Unscoped ambiguous targets stay blocked.');
$hb=$f->submit('hepsiburada');
$n11=$f->submit('n11');
pilotCheck($hb['requestId']!==$n11['requestId']&&count($f->db->all('SELECT request_id FROM marketplace_stock_requests'))===2,'Explicit channels keep distinct jobs for the same listing key.');
pilotRejects(fn()=>$f->queue->submit(2,[...$input,'requestId'=>'another-hb-request-1234'],$f->actor),'A pending job still blocks its own channel.');

// Different sellers and marketplaces can use the same barcode as the remote listing ID.
foreach([
    ['trendyol',2,'pilot:pazarama:later',true],
    ['n11',1,'pilot:n11:later',true],
    ['n11',2,'pilot:n11:later',false],
    ['hepsiburada',2,'legacy-hb-later-0001',false],
    ['trendyol',2,'legacy-hb-later-0001',true],
] as [$channel,$company,$later,$shouldRead]){
    $f=new MarketplaceStockPilotFixture();
    $gateway=$f->gateways[$channel];
    $id=$f->submit($channel)['requestId'];
    $gateway->uncertain=true;
    $f->tick();
    $f->tick();
    pilotCheck($f->status($id)==='uncertain'&&$gateway->posts===1,'The initial write remains unconfirmed.');
    $f->db->run('UPDATE marketplace_stock_requests SET next_run=1,created=? WHERE request_id=?',[gmdate('c',time()-60),$id]);
    $f->db->run("INSERT INTO marketplace_stock_requests
        (company_id,request_id,product_key,listing_key,sku,remote_id,quantity,source_quantity,connection_version,request_hash,state,actor_id,created,updated)
        SELECT ?,?,product_key,listing_key,sku,remote_id,1,source_quantity,connection_version,request_hash,'succeeded',actor_id,?,updated
        FROM marketplace_stock_requests WHERE request_id=?",[$company,$later,gmdate('c'),$id]);
    $gateway->quantity=0;
    $reads=$gateway->reads;
    pilotCheck($f->worker->tick(time()+30)===$shouldRead&&$gateway->reads===$reads+(int)$shouldRead
        &&$f->status($id)===($shouldRead?'succeeded':'uncertain'),"Readback scope for $channel and $company/$later");
    pilotCheck($gateway->posts===1&&$gateway->polls===0,'Automatic reconciliation must never repeat the write.');
}

foreach(['adet','uzak kimlik','uzak satış kapalı','bağlantı','ikinci okuma sırasında bağlantı','yetki'] as $change){
    $f=new MarketplaceStockPilotFixture();
    $id=$f->submit('trendyol')['requestId'];
    $gateway=$f->gateways['trendyol'];
    $rotate=fn()=>$f->db->run("UPDATE records SET version=version+1 WHERE company_id=2 AND kind='integration_trendyol'");
    match($change){
        'adet'=>$gateway->quantity=3,
        'uzak kimlik'=>$gateway->remoteId='another-item',
        'uzak satış kapalı'=>$gateway->saleActive=false,
        'bağlantı'=>$rotate(),
        'ikinci okuma sırasında bağlantı'=>$gateway->afterRead=$rotate,
        'yetki'=>$f->db->run('INSERT INTO account_controls VALUES(10,0)'),
    };
    $f->tick();
    pilotCheck($gateway->posts===0&&$f->status($id)==='failed',"Onaydan sonra $change değişikliği gönderim öncesinde engellendi");
}

$f=new MarketplaceStockPilotFixture();
$id=$f->submit('n11')['requestId'];
$gateway=$f->gateways['n11'];
$gateway->uncertain=true;
$f->tick();
pilotCheck($f->status($id)==='sending'&&$gateway->posts===1,'Kesinleşmeyen POST için yalnız uzlaştırma başlatılır');
$f->tick();
pilotCheck($gateway->posts===1&&$f->status($id)==='uncertain','Eski adet görülünce tekrar yazılmaz');
pilotRejects(fn()=>$f->queue->submit(2,array_replace($f->inputs['n11'],['requestId'=>'request-pilot-second-00002']),$f->actor),'Belirsiz gönderim aynı ilanın yeni işlemini engeller');
$gateway->quantity=0;
$gateway->saleActive=false;
$f->queue->retry(2,$id,$f->actor);
$f->tick();
pilotCheck($gateway->posts===1&&$f->status($id)==='succeeded','Tekrar kontrol daha sonra ulaşılan sıfırı ikinci POST olmadan doğrular');
pilotRejects(fn()=>$f->queue->get(1,$id,$f->actor),'Stok gönderim durumu başka mağazadan okunamaz');
pilotRejects(fn()=>$f->queue->get(2,$id,['role'=>'client','id'=>20]),'Stok gönderim durumu müşteri rolüne kapalı');

foreach(['kapalı ilan','aynı kanalda ikinci ilan','kaynak tarama eskidi'] as $change){
    $f=new MarketplaceStockPilotFixture();
    $id=$f->submit('trendyol')['requestId'];
    $gateway=$f->gateways['trendyol'];
    $gateway->afterRead=function()use($f,$change){
        match($change){
            'kapalı ilan'=>$f->db->run("UPDATE inventory_listings SET evidence='{\"saleActive\":false}' WHERE company_id=2 AND provider='Trendyol'"),
            'aynı kanalda ikinci ilan'=>$f->addListing('trendyol','another-trendyol-id','SKU-32'),
            'kaynak tarama eskidi'=>$f->db->run("UPDATE inventory_catalog_jobs SET last_success=? WHERE company_id=2 AND provider='trendyol'",[gmdate('c',time()-86400)]),
        };
    };
    $f->tick();
    pilotCheck($gateway->posts===0&&$f->status($id)==='failed',"Canlı okuma sırasında $change oluştuğunda güncel onay hedefi korunur");
}

$f=new MarketplaceStockPilotFixture();
$id=$f->submit('n11')['requestId'];
$other=array_replace($f->inputs['trendyol'],['requestId'=>$f->inputs['n11']['requestId']]);
pilotRejects(fn()=>$f->queue->submit(2,$other,$f->actor),'İşlem kimliği diğer pazaryerinde tekrar kullanılamaz');
pilotCheck((int)$f->db->one('SELECT COUNT(*) n FROM marketplace_stock_requests')['n']===1,'İkinci pazaryerinde işlem oluşturulmadı');

foreach([true,false] as $eventuallyConfirmed){
    $f=new MarketplaceStockPilotFixture();
    $id=$f->submit('hepsiburada')['requestId'];
    $gateway=$f->gateways['hepsiburada'];
    $f->tick();
    $gateway->receiptStatus='done';
    $gateway->quantity=5;
    $f->tick();
    pilotCheck($f->status($id)==='accepted'&&$gateway->posts===1,'İşlem tamamlandığı halde geciken katalog ikinci gönderim oluşturmaz');
    if($eventuallyConfirmed)$gateway->quantity=0;
    else $f->db->run('UPDATE marketplace_stock_requests SET submitted_at=?',[time()-910]);
    $f->tick();
    pilotCheck($f->status($id)===($eventuallyConfirmed?'succeeded':'uncertain')&&$gateway->posts===1,'Katalog sürede yetişirse başarı, aksi halde belirsizlik');
}

foreach([0,1] as $quantity){
    $f=new MarketplaceStockPilotFixture();
    $id=$f->submit('trendyol')['requestId'];
    $gateway=$f->gateways['trendyol'];
    $f->tick();
    $f->db->run("UPDATE marketplace_stock_requests SET state='uncertain',submitted_at=? WHERE request_id=?",[time()-14401,$id]);
    $gateway->quantity=$quantity;
    $f->queue->retry(2,$id,$f->actor);
    $f->tick();
    pilotCheck($gateway->posts===1&&$gateway->polls===0&&$f->status($id)===($quantity===0?'succeeded':'uncertain'),
        'After the Trendyol receipt expires, read the same variant without another write.');
}

foreach(['kaynak ürün değişti','kaynak ilan değişti','katalog ürünü değişti'] as $change){
    $f=new MarketplaceStockPilotFixture();
    $id=$f->submit('hepsiburada')['requestId'];
    $gateway=$f->gateways['hepsiburada'];
    match($change){
        'kaynak ürün değişti'=>$gateway->catalogSku='HB-another-product',
        'kaynak ilan değişti'=>$gateway->remoteId='another-offer',
        'katalog ürünü değişti'=>$gateway->afterRead=fn()=>$f->db->run("UPDATE inventory_listings SET evidence=JSON_SET(evidence,'$.sourceCatalogId','HB-another-product') WHERE provider='Hepsiburada'"),
    };
    $f->tick();
    pilotCheck($gateway->posts===0&&$f->status($id)==='failed',"Hepsiburada iki ayrı kimlikten biri değişince gönderim durur: $change");
}
$f=new MarketplaceStockPilotFixture();
$f->db->run("UPDATE inventory_listings SET evidence=JSON_SET(evidence,'$.sourceCatalogId','HB-another-product') WHERE provider='Hepsiburada'");
pilotRejects(fn()=>$f->submit('hepsiburada'),'Onay penceresi açıkken değişen Hepsiburada ürün eşleşmesi gönderilemez');
$f->db->run("UPDATE inventory_listings SET evidence='{\"saleActive\":1}' WHERE provider='Hepsiburada'");
$input=$f->inputs['hepsiburada'];
pilotCheck((new \Omnigo\ActiveMarketplaceListings($f->db))->writableTarget(2,$input['productKey'],$input['listingKey'])===null,'HB ürün kodu bilinmeyen ilan yalnız okunabilir');
$f=new MarketplaceStockPilotFixture();
$id=$f->submit('hepsiburada')['requestId'];
$gateway=$f->gateways['hepsiburada'];
$f->tick();
$gateway->receiptStatus='done';
$gateway->catalogSku='HB-changed-after-post';
$f->tick();
pilotCheck($f->status($id)==='uncertain'&&$gateway->posts===1,'Hepsiburada aynı stokta farklı ürünü başarı olarak doğrulamaz');
$f->db->run("UPDATE inventory_listings SET evidence=JSON_SET(evidence,'$.sourceCatalogId','HB-changed-after-post') WHERE provider='Hepsiburada'");
$input=$f->inputs['hepsiburada'];
pilotCheck((new \Omnigo\ActiveMarketplaceListings($f->db))->writableTarget(2,$input['productKey'],$input['listingKey'])['requestId']===$id,'İlanın ürün eşleşmesi değişse de bekleyen önceki işlem görünür');

$f=new MarketplaceStockPilotFixture();
$keyFile=tempnam(sys_get_temp_dir(),'qa-n11-');
try{
    file_put_contents($keyFile,random_bytes(32));
    $vault=new \Omnigo\IntegrationVault($f->db,$keyFile);
    $vault->save(2,['enabled'=>true],'n11');
    $f->db->run("INSERT INTO records(company_id,kind,payload,version,updated) VALUES(2,'sync_n11',?,1,?)",['{"preview":{"sellerId":"123"}}',gmdate('c')]);
    try{
        MarketplaceStockJob::configuration($f->db,$vault,2,'n11');
        throw new RuntimeException('n11 önizlemesindeki satıcı kimliğiyle stok işleme alındı');
    }catch(DomainException $error){pilotCheck(str_contains($error->getMessage(),'n11 satıcı kimliği'),'Doğrulanmamış n11 kimliği için yöneticiye gerekçe gösterilir');}
    $f->db->run("UPDATE records SET payload=? WHERE company_id=2 AND kind='sync_n11'",['{"sellerId":"123"}']);
    pilotCheck(MarketplaceStockJob::configuration($f->db,$vault,2,'n11')['sellerId']==='123','Doğrulanan n11 satıcı kimliği seçili mağazadan alınır');
}finally{unlink($keyFile);}
$f=new MarketplaceStockPilotFixture();
$first=$f->submit('n11')['requestId'];
$gateway=$f->gateways['n11'];
$gateway->writeDeferred=true;
for($n=0;$n<7;$n++)$f->tick();
$queued=$f->db->one('SELECT attempts,state FROM marketplace_stock_requests WHERE request_id=?',[$first]);
pilotCheck((int)$queued['attempts']===0&&$queued['state']==='queued'&&$gateway->posts===0,
    'Gönderim aralığını beklemek bir deneme veya belirsiz gönderim sayılmaz.');
$gateway->writeDeferred=false;
$f->tick();
pilotCheck($f->status($first)==='accepted'&&$gateway->posts===1,'Gönderim aralığı açıldığında plan güvenli biçimde devam eder.');

$f=new MarketplaceStockPilotFixture();
Omnigo\ProviderRequestGate::install($f->db);
$id=$f->submit('n11')['requestId'];
$now=time();
$f->db->run("UPDATE marketplace_stock_requests SET request_id='pilot:pazarama:fixture',next_run=? WHERE request_id=?",[$now+3,$id]);
$f->db->run("INSERT INTO provider_request_gates(company_id,provider,retry_until) VALUES(2,'pazarama',?)",[$now+6]);
$delay=$f->worker->pazaramaWait($now+30);
pilotCheck($delay!==null&&$delay>0&&$delay<=6,'İşleyici boş kaldığında gönderim aralığının açılmasını süresi içinde bekler.');
pilotCheck($f->worker->pazaramaWait($now+7)===null,'Pazaryeri isteğine yeterli süre kalmayınca işleyici beklemez.');

// Check both write and receipt phases without spending a retry during local throttling.
foreach(['koctas','pttavm','idefix','teknosa','mediamarkt','amazontr','ciceksepeti','pazarama'] as $provider){
    $f=new MarketplaceStockPilotFixture();
    Omnigo\ProviderRequestGate::install($f->db);
    $id=$f->submit('n11')['requestId'];
    $blockedId='pilot:'.$provider.':fixture';
    $f->db->run('UPDATE marketplace_stock_requests SET request_id=?,next_run=0 WHERE request_id=?',[$blockedId,$id]);
    $f->db->run('INSERT INTO provider_request_gates(company_id,provider,retry_until) VALUES(2,?,?)',[$provider,time()+120]);
    pilotCheck(!$f->worker->tick(time()+30),'A busy channel must not claim a stock write: '.$provider);
    $other=$f->submit('trendyol')['requestId'];
    pilotCheck($f->worker->tick(time()+30)&&$f->status($other)==='accepted','Other channels continue: '.$provider);
    $f->db->run('UPDATE marketplace_stock_requests SET next_run=? WHERE request_id=?',[time()+300,$other]);
    $f->db->run('UPDATE provider_request_gates SET retry_until=0,lease_until=? WHERE company_id=2',[time()+45]);
    if($provider!=='pazarama')$f->db->run("UPDATE marketplace_stock_requests SET state='accepted' WHERE request_id=?",[$blockedId]);
    pilotCheck(!$f->worker->tick(time()+30),'An active provider lease must defer the job: '.$provider);
    $row=$f->db->one('SELECT attempts,lease_until,lease_token FROM marketplace_stock_requests WHERE request_id=?',[$blockedId]);
    pilotCheck((int)$row['attempts']===0&&(int)$row['lease_until']===0&&$row['lease_token']===null,'No retry or lease consumed: '.$provider);
    $f->db->run('UPDATE provider_request_gates SET company_id=1 WHERE company_id=2');
    pilotCheck($f->worker->tick(time()+30),'A different store must not be blocked: '.$provider);
}

$f=new MarketplaceStockPilotFixture();
Omnigo\ProviderRequestGate::install($f->db);
$receipt=$f->submit('n11')['requestId'];
$f->tick();
$f->gateways['n11']->receiptStatus='done';
$f->db->run('UPDATE marketplace_stock_requests SET next_run=? WHERE request_id=?',[time()-1,$receipt]);
$later=$f->submit('trendyol')['requestId'];
$f->db->run("UPDATE marketplace_stock_requests SET request_id='pilot:koctas:fixture',next_run=0 WHERE request_id=?",[$later]);
pilotCheck($f->worker->tick(time()+30)&&$f->status($receipt)==='succeeded','Due receipts precede a fresh write cooldown.');

// An older queue can still submit and reconcile across an additive migration.
$f=new MarketplaceStockPilotFixture();
$f->db->run('DROP INDEX marketplace_stock_lease');
$f->db->run('ALTER TABLE marketplace_stock_requests DROP COLUMN submitted_at');
$id=$f->submit('trendyol')['requestId'];
$f->tick();
pilotCheck($f->status($id)==='accepted','Legacy queue must remain operational.');
Omnigo\MarketplaceStockSchema::installSubmissionTiming($f->db);
Omnigo\MarketplaceStockSchema::installSubmissionTiming($f->db);
pilotCheck(Omnigo\MarketplaceStockSchema::hasSubmissionTiming($f->db)
    &&$f->db->one('SELECT submitted_at FROM marketplace_stock_requests')['submitted_at']===null
    &&$f->db->one("SELECT name FROM sqlite_master WHERE type='index' AND name='marketplace_stock_lease'"),
    'Migration is idempotent and preserves unknown legacy timestamps.');
$f->gateways['trendyol']->receiptStatus='done';
$f->tick();
pilotCheck($f->status($id)==='succeeded'&&$f->gateways['trendyol']->posts===1,'Legacy receipt is reconciled once.');

// A submission on the legacy schema survives an eight-day backlog and a lost receipt.
$f=new MarketplaceStockPilotFixture();
$f->db->run('ALTER TABLE marketplace_stock_requests DROP COLUMN submitted_at');
$id=$f->submit('trendyol')['requestId'];
$gateway=$f->gateways['trendyol'];
$f->tick();
$key='stock_sent:'.substr(hash('sha256','2:'.$id),0,52);
$other='stock_sent:'.substr(hash('sha256','1:'.$id),0,52);
$f->db->run("INSERT INTO application_preferences VALUES(?,'1',1,?)",[$other,time()-9*86400]);
$marker=static fn()=> $f->db->one('SELECT updated FROM application_preferences WHERE preference_key=?',[$key]);
pilotCheck(abs(time()-(int)$marker()['updated'])<10,'Legacy timestamp is scoped by company and request.');
$f->db->run('UPDATE marketplace_stock_requests SET created=?',[gmdate('c',time()-8*86400)]);
$f->tick();
pilotCheck($gateway->polls===1&&$f->status($id)==='accepted','Legacy receipt does not expire during queue delay.');
$f->db->run("UPDATE marketplace_stock_requests SET state='sending',receipt_id=NULL");
$gateway->quantity=5;
$f->tick();
pilotCheck($f->status($id)==='uncertain'&&$gateway->posts===1&&$marker()!==null,'Legacy interruption retains submission time.');
$f->db->run("UPDATE marketplace_stock_requests SET next_run=1");
$f->db->run('UPDATE application_preferences SET updated=? WHERE preference_key=?',[time()-7*86400-1,$key]);
pilotCheck(!$f->worker->tick(time()+30),'Legacy readback stops after seven days.');
$f->db->run('UPDATE application_preferences SET updated=? WHERE preference_key=?',[time()-60,$key]);
$gateway->quantity=0;
pilotCheck($f->worker->tick(time()+30)&&$f->status($id)==='succeeded'&&$gateway->posts===1
    &&$marker()===null&&$f->db->one('SELECT updated FROM application_preferences WHERE preference_key=?',[$other])!==null,
    'Readback reconciles once and clears only the matching legacy marker.');

// A failed marker write must roll back the leased state change as well.
$f=new MarketplaceStockPilotFixture();
$f->db->run('ALTER TABLE marketplace_stock_requests DROP COLUMN submitted_at');
$id=$f->submit('trendyol')['requestId'];
$f->db->run("UPDATE marketplace_stock_requests SET lease_token='owned'");
$key='stock_sent:'.substr(hash('sha256','2:'.$id),0,52);
$leased=$f->db->one('SELECT * FROM marketplace_stock_requests');
$transition=new ReflectionMethod($f->worker,'update');
$f->db->run("CREATE TRIGGER reject_marker BEFORE INSERT ON application_preferences
    BEGIN SELECT RAISE(ABORT,'marker rejected'); END");
try{
    $transition->invoke($f->worker,$leased,['state'=>'sending','submitted_at'=>time()]);
    throw new RuntimeException('Marker insertion was expected to fail.');
}catch(PDOException $error){
    pilotCheck(str_contains($error->getMessage(),'marker rejected')&&$f->status($id)==='queued'
        &&!$f->db->pdo->inTransaction(),'Marker failure rolls back the sending transition.');
}
$f->db->run('DROP TRIGGER reject_marker');
$f->db->pdo->beginTransaction();
try{
    $transition->invoke($f->worker,$leased,['state'=>'sending','submitted_at'=>time()]);
    pilotCheck($f->db->pdo->inTransaction()&&$f->status($id)==='sending'
        &&$f->db->one('SELECT updated FROM application_preferences WHERE preference_key=?',[$key])!==null,
        'Both writes join an existing transaction.');
}finally{
    $f->db->pdo->rollBack();
}
pilotCheck($f->status($id)==='queued'&&!$f->db->one('SELECT updated FROM application_preferences WHERE preference_key=?',[$key]),
    'Caller rollback restores both records.');
$f->tick();
$f->gateways['trendyol']->receiptStatus='failed';
$f->tick();
pilotCheck($f->status($id)==='failed'&&$f->gateways['trendyol']->posts===1
    &&!$f->db->one('SELECT updated FROM application_preferences WHERE preference_key=?',[$key]),
    'A confirmed failure clears the legacy marker.');

// Earlier due jobs for leased tenants cannot starve a ready tenant.
$f=new MarketplaceStockPilotFixture();
$id=$f->submit('trendyol')['requestId'];
$f->db->run('UPDATE marketplace_stock_requests SET next_run=1');
$f->db->run("WITH RECURSIVE tenants(n) AS (SELECT 3 UNION ALL SELECT n+1 FROM tenants WHERE n<202),
    jobs(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM jobs WHERE i<20)
    INSERT INTO marketplace_stock_requests(company_id,request_id,product_key,listing_key,sku,remote_id,quantity,
        source_quantity,connection_version,request_hash,state,actor_id,created,updated,lease_until)
    SELECT n,'job-'||i,product_key,listing_key,sku,remote_id,quantity,source_quantity,connection_version,request_hash,
        state,actor_id,created,updated,CASE WHEN i=1 THEN ? ELSE 0 END
    FROM marketplace_stock_requests CROSS JOIN tenants CROSS JOIN jobs WHERE company_id=2",[time()+120]);
pilotCheck($f->worker->tick(time()+30)&&$f->status($id)==='accepted'
    &&(int)$f->db->one("SELECT COUNT(*) AS n FROM marketplace_stock_requests WHERE company_id<>2 AND state='queued'")['n']===4000,
    'One ready tenant progresses across 200 leased queues without touching their 4000 jobs.');
$gateway=$f->gateways['trendyol'];
$sent=$f->db->one('SELECT submitted_at FROM marketplace_stock_requests WHERE company_id=2')['submitted_at'];
pilotCheck(abs(time()-(int)$sent)<10,'Submission time was persisted.');
$f->db->run('UPDATE marketplace_stock_requests SET created=? WHERE company_id=2',[gmdate('c',time()-8*86400)]);
$f->tick();
pilotCheck($gateway->polls===1&&$f->status($id)==='accepted','Pending receipt uses submission time even after an eight day queue delay.');
$f->db->run("UPDATE marketplace_stock_requests SET state='sending',receipt_id=NULL WHERE company_id=2");
$gateway->quantity=5;
$f->tick();
pilotCheck($f->status($id)==='uncertain'&&$gateway->posts===1,'Interrupted submission reads back without a second write.');
$gateway->quantity=0;
$f->db->run('UPDATE marketplace_stock_requests SET next_run=1 WHERE company_id=2');
pilotCheck($f->worker->tick(time()+30)&&$f->status($id)==='succeeded'&&$gateway->posts===1,'Seven day reconciliation starts at submission.');

foreach(['authorized','moved','revoked','inactive'] as $case){
    $f=new MarketplaceStockPilotFixture();
    \Omnigo\MarketplaceStockSchema::installAccess($f->db);
    $f->db->run('INSERT OR REPLACE INTO marketplace_model_access(company_id,enabled) VALUES(2,1)');
    $user=['id'=>20,'role'=>'client','company_id'=>2];
    $f->db->run("UPDATE companies SET name='TERZİOĞLU SHOP' WHERE id=2");
    $all=\Omnigo\CustomerPermissionCatalog::pages()['inventory']['actions'];
    $template=['storeAccessTemplate'=>true,'workspacePolicy'=>['inventory'=>['mode'=>'horoz'],'pages'=>['inventory'=>'shown'],
        'users'=>[20=>['inventory'=>array_fill_keys($all,true)]]]];
    $save=fn(array $settings)=>$f->db->run('INSERT OR REPLACE INTO company_profiles(company_id,payload) VALUES(2,?)',[json_encode($settings,JSON_THROW_ON_ERROR)]);
    $save($template);
    pilotRejects(fn()=>$f->queue->submit(1,$f->inputs['n11'],$user),'Customer scope excludes other companies.');
    $submitted=$f->queue->submit(2,$f->inputs['n11'],$user);
    $record=$f->db->one('SELECT actor_id FROM marketplace_stock_requests WHERE company_id=2 AND request_id=?',[$submitted['requestId']]);
    pilotCheck((int)$record['actor_id']===20,'Keep original client identity.');
    if($case==='moved')$f->db->run('UPDATE users SET company_id=1 WHERE id=20');
    if($case==='inactive')$f->db->run('INSERT OR REPLACE INTO account_controls(user_id,active) VALUES(20,0)');
    if($case==='revoked'){
        $template['workspacePolicy']['users'][20]['inventory']['editStock']=false;
        $save($template);
    }
    $f->tick();
    $result=$f->queue->get(2,$submitted['requestId'],$f->actor);
    $expected=$case==='authorized'?'Kaynak pazaryeri stoğu yeniden doğrulanacak.':'İşlemi onaylayan hesap artık yetkili değil.';
    pilotCheck($result['error']===$expected&&$f->gateways['n11']->posts===0,'Recheck original actor before enforcing common stock: '.$case);
}

echo "Pilot stok kuyruğu için $checks kontrol geçti.\n";

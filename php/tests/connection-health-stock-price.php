<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,Repository,ConnectionHealth};
function check(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);}
$db=new Database(['dsn'=>'sqlite::memory:']);$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
$repository=new Repository($db);$one=$repository->createCompany('Birinci müşteri');$two=$repository->createCompany('İkinci müşteri');
$health=new ConnectionHealth($db);
$now=time();
$db->run('CREATE TABLE marketplace_price_jobs(company_id INTEGER,provider TEXT,created INTEGER,state TEXT,receipt TEXT,message TEXT)');
$db->run('CREATE TABLE marketplace_stock_requests(company_id INTEGER,request_id TEXT,created TEXT,state TEXT,receipt_id TEXT)');
$read=new ReflectionMethod(ConnectionHealth::class,'latestUpdates');
foreach([['pending',null,null],['succeeded',null,null],['succeeded','price-1','price_only'],['running',null,'price_only'],['failed',null,'error'],['queued',null,'updating']] as [$state,$receipt,$expected]){
    $db->run('INSERT INTO marketplace_price_jobs VALUES(?,?,?,?,?,NULL)',[$one,'n11',++$now,$state,$receipt]);
    check(($read->invoke($health,$one)['n11']??null)===$expected,'Kuyrukta son kesin fiyat sonucu: '.$state);
}
$db->run('INSERT INTO marketplace_stock_requests VALUES(?,?,?,?,?)',[$one,'pilot:n11:fixture',gmdate('c',++$now),'succeeded','stock-1']);
check($read->invoke($health,$one)['n11']==='updating','Yeni fiyat gönderimi tamamlanana kadar güncelleme sürer');
$db->run('INSERT INTO marketplace_price_jobs VALUES(?,?,?,?,?,NULL)',[$one,'n11',++$now,'succeeded','price-2']);
check($read->invoke($health,$one)['n11']==='ready','Her iki gönderimin de doğrulanması gerekir');
$db->run('INSERT INTO marketplace_stock_requests VALUES(?,?,?,?,?)',[$one,'pilot:n11:second',gmdate('c',++$now),'uncertain','stock-2']);
check($read->invoke($health,$one)['n11']==='error','Sonucu belirsiz stok gönderimi yeşil görünmez');
check($read->invoke($health,$two)===[],'Kuyruk sonucu müşteri bazında ayrılır');
$db->run('INSERT INTO marketplace_price_jobs VALUES(?,?,?,?,?,?)',[$one,'amazontr',++$now,'failed','price-3',\Omnigo\MarketplacePriceWorker::AMAZON_CLOSED]);
check($read->invoke($health,$one)['amazontr']==='price_closed','Satışa kapalı Amazon ilanı doğrulanmış fiyat göstermez');
$db->run("UPDATE marketplace_price_jobs SET message=? WHERE provider='amazontr'",[\Omnigo\MarketplacePriceWorker::AMAZON_CLOSED.' Stok 1 adetten 0 adede değişti.']);
check($read->invoke($health,$one)['amazontr']==='price_closed','Stok uyarısı Amazon kapanış sonucunu değiştirmemeli.');

\Omnigo\InventorySchema::install($db);
foreach(['listing_key TEXT','product_key TEXT','sku TEXT','remote_id TEXT','connection_version INTEGER'] as $column){
    $db->run('ALTER TABLE marketplace_stock_requests ADD COLUMN '.$column);
    $db->run('ALTER TABLE marketplace_price_jobs ADD COLUMN '.$column);
}
$db->run('ALTER TABLE marketplace_stock_requests ADD COLUMN quantity INTEGER');
$db->run('ALTER TABLE marketplace_price_jobs ADD COLUMN price INTEGER');
$product=str_repeat('a',64);$listing=str_repeat('b',64);$sent=time()-90;$observed=gmdate('c',time()-30);
$db->run("INSERT INTO records(company_id,kind,payload,version,updated) VALUES(?,'integration_koctas','{}',1,?)",[$one,gmdate('c',$sent-30)]);
$db->run("INSERT INTO inventory_catalog_jobs(company_id,provider,last_success) VALUES(?,'koctas',?)",[$one,$observed]);
$db->run("INSERT INTO inventory_listings VALUES(?,'Koçtaş',?,'SOURCE1',?,'SKU1',?,4,?)",
    [$one,$listing,$product,'{"saleActive":1,"offerPriceCents":3500}',$observed]);
$db->run("INSERT INTO marketplace_stock_requests(company_id,request_id,created,state,listing_key,product_key,sku,remote_id,connection_version,quantity)
    VALUES(?,'pilot:koctas:missed-response',?,'uncertain',?,?,'SKU1','SOURCE1',1,4)",[$one,gmdate('c',$sent),$listing,$product]);
$db->run("INSERT INTO marketplace_price_jobs(company_id,provider,created,state,listing_key,product_key,sku,remote_id,connection_version,price)
    VALUES(?,'koctas',?,'failed',?,?,'SKU1','SOURCE1',1,3500)",[$one,$sent,$listing,$product]);
check($read->invoke($health,$one)['koctas']==='ready','A later confirmed catalogue read supersedes stale unknown stock and price responses.');
$db->run("UPDATE inventory_listings SET observed_at=? WHERE company_id=? AND listing_key=?",[gmdate('c',$sent-1),$one,$listing]);
check($read->invoke($health,$one)['koctas']==='error','An older catalogue row cannot clear a current transfer problem.');
$db->run("UPDATE inventory_listings SET observed_at=? WHERE company_id=? AND listing_key=?",[$observed,$one,$listing]);
$db->run("UPDATE records SET version=2 WHERE company_id=? AND kind='integration_koctas'",[$one]);
check($read->invoke($health,$one)['koctas']==='error','A different connection cannot verify a previous request.');

$grace=new \Omnigo\ConnectionHealthGrace($db);
$start=time();
$stamp=gmdate('c',$start);
$ok=['channel'=>'Hepsiburada','active'=>true,'status'=>'ready','catalogRead'=>['last_success'=>$stamp],
    'updatesEnabled'=>true,'updateResult'=>'ready','reconciliation'=>['state'=>'healthy','total'=>0],
    'services'=>array_fill_keys(['questions','requests','payouts'],['status'=>'ready','lastSuccessAt'=>$stamp])];
$issue=[...$ok,'status'=>'retry','catalogRead'=>['last_success'=>$stamp,'error'=>'Geçici kaynak hatası'],
    'updateResult'=>'error','reconciliation'=>['state'=>'issue','total'=>1],
    'services'=>array_fill_keys(['questions','requests','payouts'],['status'=>'error','lastSuccessAt'=>$stamp])];
$grace->observe($one,[$ok],$start);
$grace->observe($one,[[...$ok,'status'=>'running']],$start+20);
$first=$grace->observe($one,[$issue],$start+60)[0]['healthGrace'];
check(count($first)===6&&array_unique(array_column($first,'until'))===[$start+1860],'Altı hizmet için timer yalnız ilk hatada başlar');
$continued=$grace->observe($one,[$issue],$start+1859)[0]['healthGrace'];
check($continued===$first,'Tekrarlar sayaç süresini uzatmaz');
check(!isset($grace->observe($two,[$issue],$start+1859)[0]['healthGrace']),'Mağazalar doğrulama geçmişini paylaşmaz');
$fresh=[...$ok,'catalogRead'=>['last_success'=>gmdate('c',$start+1859)]];
$grace->observe($one,[$fresh],$start+1859);
$again=$grace->observe($one,[$issue],$start+1860)[0]['healthGrace'];
check($again['orders']['until']===$start+3660,'Doğrulanmış iyileşme yeni sorun için yeni pencere açar');

\Omnigo\FinanceSchema::install($db);
$vizyona=$repository->createCompany('VİZYONA');
$service=new \Omnigo\MarketplaceServiceHealth($db);
$finance=new \Omnigo\FinanceStore($db);
foreach(['pttavm','idefix'] as $provider){
    $db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(?,?,?,?)",[$vizyona,'integration_'.$provider,'{}',gmdate('c')]);
    $connection=(new \Omnigo\UpcomingPayoutStore($db))->connection($vizyona,$provider);
    $key=\Omnigo\UpcomingPayoutAdapter::stateKey($provider);
    $finance->writeState($vizyona,$key,['published'=>['connection'=>$connection,'checkedAt'=>time(),'days'=>['2027-01-01'=>10000]]],null);
    $readPayout=static fn()=> $service->channel($vizyona,$provider,[],[],true,true)['payouts'];
    check($readPayout()['status']==='probe'&&$readPayout()['count']===1,'Panel tahmininin kapsamı ayrı gösterilir');
    $db->run('UPDATE records SET version=version+1 WHERE company_id=? AND kind=?',[$vizyona,'integration_'.$provider]);
    check(!isset($readPayout()['count']),'Değişen bağlantının eski ödeme okuması geçerli sayılmaz');
}

echo "Stok ve fiyat doğrulamaları ayrı çalışıyor.\n";

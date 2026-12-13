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

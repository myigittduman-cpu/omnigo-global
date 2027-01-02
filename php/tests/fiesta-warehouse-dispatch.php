<?php
declare(strict_types=1);
namespace Omnigo;

if(PHP_SAPI!=='cli')exit(1);
require __DIR__.'/../bootstrap.php';
putenv('OMNIGO_STORAGE_PROVIDER');
putenv('OMNIGO_STORAGE_KEY_SHA256');
putenv('FIESTA_PARASUT_STOCK_FROM');

final class FiestaParasutCards {public static function trial(int $company):bool{return $company===4;}}
final class FiestaPaytrPayouts {public static function matches(Database $db,int $company):bool{return $company===4;}}
final class FiestaWebStock {
    public static int $held=0;
    public static function local(Database $db,array $bundles,array $blocks):self{return new self();}
    public function reservations(?string $product=null):int{return self::$held;}
}
final class MarketplaceListingTransfers {
    public function __construct(Database $db){}
    public function manualBlocks(int $company,string $key):array{return [];}
}
final class IdefixStockGrant {
    public static bool $stock=false;
    public static function parasutApproved(Database $db,int $company):bool{return $company===4&&self::$stock;}
}
final class MarketplaceProviderWrites {
    public static function idefixApproved(Database $db,int $company):bool{return false;}
}
final class MarketplaceStockPolicy {
    public static string $role='admin';
    public function __construct(Database $db){}
    public function enabled(int $company):bool{return $company===4;}
    public static function activeOperator(Database $db,int $company,int $id):?array{return ['id'=>$id,'role'=>self::$role];}
}
final class MarketplaceStockJob {
    public const CHANNELS=['hepsiburada'=>'Hepsiburada','n11'=>'n11','pttavm'=>'PTT AVM','idefix'=>'idefix','pazarama'=>'Pazarama','amazontr'=>'Amazon Türkiye'];
    public static int $configs=0;
    public static function pazaramaEnabled(Database $db,MarketplaceStockPilot $pilot,int $company):bool{return $company===4;}
    public static TestGateway $mock;
    public static int $version=1;
    public static function allowed(Database $db,MarketplaceStockPilot $pilot,int $company):bool{return $company===4;}
    public static function connectionVersion(Database $db,int $company,string $provider):?int{return self::$version;}
    public static function writeScope(Database $db,int $company,string $provider):bool{return $company===4;}
    public static function configuration(Database $db,IntegrationVault $vault,int $company,string $provider):?array{++self::$configs;return ['enabled'=>true];}
    public static function gateway(string $provider,?Database $db=null,?int $company=null):MarketplaceStockGateway{return self::$mock;}
    public static function read(object $gateway,array $config,string $sku,string $remoteId,int $deadline):array{return $gateway->read($config,$sku,$deadline);}
}
final class TestGateway implements MarketplaceStockGateway,MarketplaceAsyncPriceGateway {
    public int $writes=0;
    public int $prices=0;
    public int $reads=0;
    public bool $lose=false;
    public bool $changeAccount=false;
    public bool $changeRole=false;
    public array $offer=['merchantSku'=>'SKU','quantity'=>5,'saleActive'=>true,'salePriceCents'=>1000,'listPriceCents'=>1600,'remoteIds'=>['99']];
    public function read(array $configuration,string $sku,int $deadline):array{
        ++$this->reads;
        if($this->changeAccount)++MarketplaceStockJob::$version;
        if($this->changeRole)MarketplaceStockPolicy::$role='client';
        return $this->offer;
    }
    public function submit(array $configuration,array $listing,int $quantity,int $deadline):string{
        ++$this->writes;
        $this->offer['quantity']=$quantity;
        if($this->lose)throw new \RuntimeException();
        return 'stock';
    }
    public function submitPrice(array $configuration,array $listing,int $price,int $deadline):string{
        ++$this->prices;
        $this->offer['salePriceCents']=$price;
        if($this->lose)throw new \RuntimeException();
        return 'price';
    }
    public function status(array $configuration,string $receipt,int $deadline):string{return 'done';}
    public function priceStatus(array $configuration,string $receipt,int $price,int $deadline):string{return 'done';}
}

const SCOPE='fiesta:parasut:channel-changes:v1';
function report(bool $ok,string $scenario):void{
    global $failures;
    if(!$ok)++$failures;
    echo ($ok?'PASS ':'FAIL ').$scenario.PHP_EOL;
}
function snapshot(int $quantity=5,int $price=10):array{
    global $key,$cipher,$store;
    $card=['key'=>$key,'parasutId'=>'33','quantity'=>$quantity,'available'=>$quantity,'sku'=>'SKU','barcode'=>'1234',
        'master'=>['saleUnit'=>'TRY','sale'=>$price],'reasons'=>[],'levels'=>[8=>$quantity],'archived'=>false,'inWarehouse'=>true];
    $snap=['multi'=>true,'warehouse'=>'8','rows'=>[$key=>$card],'company'=>4,'time'=>time(),'stats'=>['total'=>1]];
    if(!file_put_contents($store.'/fiesta-parasut-inventory-v2.enc',$cipher->seal(4,FiestaParasutInventory::SCOPE,$snap)))throw new \RuntimeException();
    return $snap;
}
function observe(int $quantity,int $price=10):void{
    global $db;
    $snap=snapshot($quantity,$price);
    $db->transaction(static fn()=>FiestaChannels::observe($db,$snap));
}
function initialize(string $provider='n11'):TestGateway{
    global $db,$key;
    FiestaWebStock::$held=0;
    MarketplaceStockPolicy::$role='admin';
    MarketplaceStockJob::$version=1;
    MarketplaceStockJob::$configs=0;
    $mock=MarketplaceStockJob::$mock=new TestGateway();
    $db=new Database(['dsn'=>'sqlite::memory:']);
    $db->pdo->exec('CREATE TABLE application_preferences(preference_key TEXT PRIMARY KEY,preference_value TEXT,version INTEGER,updated INTEGER);
        CREATE TABLE inventory_listings(company_id INTEGER,provider TEXT,product_key TEXT,listing_key TEXT,remote_id TEXT,sku TEXT,source_quantity INTEGER,evidence TEXT,observed_at TEXT);
        CREATE TABLE marketplace_stock_requests(company_id INTEGER,listing_key TEXT,state TEXT);
        CREATE TABLE marketplace_price_jobs(company_id INTEGER,listing_key TEXT,state TEXT);');
    $e=['identityVerified'=>true,'saleActive'=>true,'skuConfirmed'=>true,'barcode'=>'1234','offerPriceCents'=>1000];
    if($provider==='hepsiburada'){
        $e['sourceCatalogId']='HB123';
        $mock->offer['remoteIds']=['HB123','99'];
        $mock->offer['listingId']='99';
        $mock->offer['hepsiburadaSku']='HB123';
    }
    if($provider==='amazontr')$e['stockWriteEligible']=true;
    $id=match($provider){'amazontr'=>'SKU','pazarama'=>'8691234567890','idefix'=>'1234',default=>'99'};
    if($provider!=='hepsiburada')$mock->offer['remoteIds']=[$id];
    $db->run('INSERT INTO inventory_listings VALUES(4,?,?,?,?,?,?,?,?)',[MarketplaceStockJob::CHANNELS[$provider],$key,
        hash('sha256',$id),$id,'SKU',5,json_encode($e,JSON_THROW_ON_ERROR),gmdate('c')]);
    $db->transaction(static fn()=>FiestaChannels::activate($db,snapshot()));
    return $mock;
}
function record():array{
    global $db,$cipher;
    return $cipher->open(4,SCOPE,$db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',[hash('sha256',SCOPE)])['preference_value']);
}
function persistMock(array $state):void{
    global $db,$cipher;
    $db->run('UPDATE application_preferences SET preference_value=? WHERE preference_key=?',[$cipher->seal(4,SCOPE,$state),hash('sha256',SCOPE)]);
}
function runTask():bool{
    global $db;
    $state=record();
    foreach($state['pending'] as &$channel)foreach($channel as &$jobs)foreach($jobs as &$job)$job['due']=time()-1;
    unset($channel,$jobs,$job);
    persistMock($state);
    return FiestaChannels::tick($db,time()+40);
}
function manualPrice(int $price):void{
    global $db,$key;
    $offer=FiestaChannels::listing($db,snapshot(),[$key])[$key]['n11'];
    FiestaChannels::request($db,['id'=>3,'role'=>'admin'],['provider'=>'n11','key'=>$key,'revision'=>$offer['revision'],'priceCents'=>$price]);
}

$failures=0;
$key=hash('sha256','fiesta:parasut:33');
$root=__DIR__.'/run-'.bin2hex(random_bytes(6));
$store=$root.'/storage';
$src=$root.'/src';
$files=[];
try{
    if(!mkdir($root)||!mkdir($store)||!mkdir($src))throw new \RuntimeException();
    foreach(['FiestaChannels','FiestaDepotCatalog','FiestaParasutInventory','FiestaParasutStockSync','FiestaChannelPrice'] as $name){
        $path=__DIR__.'/../src/'.$name.'.php';

        $files[]=$dst=$src.'/'.$name.'.php';
        if(!copy($path,$dst))throw new \RuntimeException('Fixture copy');
        require_once $dst;
    }
    if(!file_put_contents($store.'/backup.key',random_bytes(32)))throw new \RuntimeException();
    $cipher=new DeliveryCipher($store.'/backup.key');
    foreach([[null,true,'Durum doğrulanamadı'],[0,true,'İlan pasif'],[false,true,'İlan pasif'],[1,false,'Gönderime uygun değil']] as [$sale,$eligible,$expected]){
        $mock=initialize();
        $flags=json_decode($db->one('SELECT evidence FROM inventory_listings')['evidence'],true,48,JSON_THROW_ON_ERROR);
        $flags['saleActive']=$sale;
        $flags['stockWriteEligible']=$eligible;
        $db->run('UPDATE inventory_listings SET evidence=?',[json_encode($flags,JSON_THROW_ON_ERROR)]);
        $view=FiestaChannels::listing($db,snapshot(),[$key])[$key]['n11'];
        observe(4,12);
        report($view['status']===$expected&&!$view['editable']&&!runTask()&&!$mock->writes&&!$mock->prices,'protected state '.$expected);
    }
    $mock=initialize();
    report(!runTask()&&!record()['pending'],'activation no batch');
    putenv('FIESTA_PARASUT_STOCK_FROM='.(time()+300));
    observe(4);
    runTask();
    report($mock->writes===0,'explicit future stock gate stops writes');
    putenv('FIESTA_PARASUT_STOCK_FROM='.(time()-10));
    $mock=initialize();
    observe(4,12);
    for($i=0;$i<6;++$i)runTask();
    report($mock->writes===1&&$mock->prices===1&&!record()['pending'],'stock and price exactly once');
    observe(3,14);
    for($i=0;$i<6;++$i)runTask();
    report($mock->writes===2&&$mock->prices===2&&!record()['pending'],'next change starts at last verified values');
    $mock=initialize();
    manualPrice(1200);
    runTask();runTask();observe(5,13);runTask();
    report($mock->prices===1&&$mock->offer['salePriceCents']===1200,'manual override survives general price change');
    $mock=initialize();
    manualPrice(1200);
    MarketplaceStockPolicy::$role='client';
    runTask();
    report($mock->prices===0,'manual admin price stops after downgrade to customer operator');
    $mock=initialize();
    observe(3);
    MarketplaceStockJob::$version=2;
    runTask();
    report(!$mock->writes,'connection version drift');
    $mock=initialize();
    observe(3);
    $mock->changeAccount=true;
    runTask();
    report(!$mock->writes,'connection changed during pre-submit stock read');
    $mock=initialize();
    manualPrice(1200);
    $mock->changeAccount=true;
    runTask();
    report(!$mock->prices,'connection changed during pre-submit price read');
    $mock=initialize();
    manualPrice(1200);
    $mock->changeRole=true;
    runTask();
    report(!$mock->prices,'admin downgraded during price read');
    $mock=initialize('idefix');
    IdefixStockGrant::$stock=true;
    observe(4,12);
    for($i=0;$i<5;++$i)runTask();
    report($mock->writes===1&&$mock->prices===0,'Idefix stock grant never authorizes price');
    $mock=initialize('idefix');
    IdefixStockGrant::$stock=false;
    observe(4,12);
    for($i=0;$i<5;++$i)runTask();
    report(!$mock->writes&&!$mock->prices,'no Idefix grant');
    $mock=initialize();
    observe(3);
    $mock->lose=true;
    runTask();runTask();observe(2);runTask();
    report($mock->writes===1,'uncertain write not retried after change');
    foreach(['quantity','price'] as $field){
        $mock=initialize();
        if($field==='quantity')observe(4);
        else manualPrice(1200);
        runTask();
        $crash=record();
        $crash['pending'][$key]['n11'][$field]['state']='sending';
        unset($crash['pending'][$key]['n11'][$field]['receipt']);
        persistMock($crash);
        runTask();runTask();
        report($mock->writes+$mock->prices===1&&!record()['pending'],'recover '.$field.' checkpoint with readback only');
    }
    $mock=initialize();
    observe(4);
    $mock->offer['quantity']=4;
    runTask();
    report(!$mock->writes&&!record()['pending'],'skip equal stock after other writer');
    $mock=initialize();
    $db->run("INSERT INTO inventory_listings SELECT 5,provider,product_key,listing_key,remote_id,sku,source_quantity,evidence,observed_at FROM inventory_listings");
    $db->run("INSERT INTO marketplace_stock_requests VALUES(5,?,'queued')",[hash('sha256','99')]);
    observe(4);runTask();runTask();
    report($mock->writes===1&&!record()['pending'],'other store cannot interfere');
    $mock=initialize();
    $other=hash('sha256','fiesta:parasut:44');
    $db->run('UPDATE inventory_listings SET product_key=?',[$other]);
    $snap=snapshot(4);
    $snap['rows'][$other]=array_replace($snap['rows'][$key],['key'=>$other,'parasutId'=>'44','sku'=>'OTHER']);
    $snap['stats']['total']=2;
    $db->transaction(static fn()=>FiestaChannels::observe($db,$snap));
    report(!record()['pending'],'conflicting active native product key');
    $mock=initialize();
    $db->run('UPDATE inventory_listings SET product_key=?',[hash('sha256','retired')]);
    observe(4);runTask();runTask();
    report($mock->writes===1&&isset(record()['offers'][$key]),'exact unique SKU address belongs to current card only');
    $mock=initialize();
    $snap=snapshot(4);
    $other=hash('sha256','fiesta:parasut:44');
    $snap['rows'][$other]=array_replace($snap['rows'][$key],['key'=>$other,'parasutId'=>'44','sku'=>'sku']);
    $snap['stats']['total']=2;
    $db->transaction(static fn()=>FiestaChannels::observe($db,$snap));
    report(!record()['pending'],'duplicate normalized SKU in warehouse');
    $mock=initialize();
    $snap=snapshot(4);
    $snap['rows'][$key]['quantity']=null;
    $snap['rows'][$key]['available']=0;
    $snap['rows'][$key]['inWarehouse']=false;
    $db->transaction(static fn()=>FiestaChannels::observe($db,$snap));
    report(!record()['pending'],'unknown stock is never zero');
    $mock=initialize();
    observe(0);runTask();runTask();
    report($mock->writes===1&&$mock->offer['quantity']===0&&!record()['pending'],'confirmed zero transmitted once');
    $mock=initialize('hepsiburada');
    observe(3);
    $mock->offer['remoteIds']=['HB123','other'];
    $mock->offer['listingId']='other';
    runTask();
    report(!$mock->writes,'HB different listing under same catalog SKU');
    $mock=initialize('pttavm');
    observe(3);
    $mock->offer['barcode']='wrong';
    runTask();
    report(!$mock->writes,'warehouse barcode mismatch');
    report(MarketplaceStockJob::$configs<=1,'single configuration per stock task');
    $mock=initialize('pazarama');
    observe(3);
    runTask();
    report(!$mock->writes,'Pazarama remoteIds barcode mismatch');
    $mock=initialize('amazontr');
    $mock->offer['configuredQuantity']=2;
    observe(3);
    runTask();
    report(!$mock->writes,'Amazon conflicting configured quantity');
    $mock=initialize();
    observe(3);
    $mock->offer['quantity']=1;
    runTask();
    report(!$mock->writes,'third quantity at destination');
    $mock=initialize();
    $db->run("INSERT INTO marketplace_price_jobs VALUES(4,?,'queued')",[hash('sha256','99')]);
    observe(3);
    runTask();
    report(!$mock->writes,'no write during existing price job');
    $db->run("UPDATE marketplace_price_jobs SET state='succeeded'");
    observe(3);runTask();
    report($mock->writes===1,'stock change resumes after busy clears');
    $mock=initialize();
    observe(4);runTask();observe(3);runTask();runTask();runTask();runTask();
    report($mock->writes===2&&$mock->offer['quantity']===3,'new change during accepted write');
    $mock=initialize();
    FiestaWebStock::$held=1;
    observe(4);runTask();
    report($mock->writes===0,'reservation blocks physical stock overwrite');
    FiestaWebStock::$held=0;
    runTask();
    report($mock->writes===1,'released hold permits dispatch');
    $mock=initialize();
    $db->run("INSERT INTO inventory_listings SELECT * FROM inventory_listings");
    observe(4);runTask();
    report(!$mock->writes,'duplicate identity');
}finally{
    foreach([...$files,$store.'/backup.key',$store.'/fiesta-parasut-inventory-v2.enc',$store.'/fiesta-parasut-inventory-v2.enc.lock',$store.'/fiesta-orders.lock'] as $file){
        if(is_file($file))unlink($file);
    }
    foreach([$src,$store,$root] as $folder)if(is_dir($folder))rmdir($folder);
}
exit($failures?1:0);

<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{ConnectionHealth,Database,DeliveryCipher,FiestaParasutInventory,FiestaWarehouseHealth,FiestaWebReservations,HttpError,Repository};

function verifyWarehouse(bool $condition,string $message):void
{
    if(!$condition)throw new RuntimeException($message);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$schema=file_get_contents(__DIR__.'/schema.sqlite.sql');
if(!$schema)throw new RuntimeException('Missing fixture schema.');
$db->pdo->exec($schema);
$repo=new Repository($db);
foreach(['A','B','C','FIESTA ANKASTRE'] as $name)$repo->createCompany($name);
$admin=['id'=>1,'role'=>'admin'];
$report=new ConnectionHealth($db);
$now=time();
$dir=sys_get_temp_dir().'/fiesta-health-'.bin2hex(random_bytes(8));
if(!mkdir($dir,0700))throw new RuntimeException('Test storage unavailable.');
try{
    $health=new FiestaWarehouseHealth($db,$dir);
    $labels=['Hepsiburada','n11','idefix','Pazarama','Trendyol','Koçtaş','PTT AVM'];
    verifyWarehouse($health->report(4,$labels)===null,'Unexpected opt-in before the migration.');
    $db->run('INSERT INTO application_preferences VALUES(?,?,1,?)',[hash('sha256','fiesta-parasut-archive:v1'),'{}',$now-7200]);
    $db->run('CREATE TABLE website_projects(company_id INTEGER,project_key TEXT,published_payload TEXT)');
    $db->run('CREATE TABLE marketplace_model_access(company_id INTEGER PRIMARY KEY,enabled INTEGER)');
    $db->run('INSERT INTO marketplace_model_access VALUES(4,1)');
    $db->run('CREATE TABLE marketplace_price_jobs(company_id INTEGER,provider TEXT,created INTEGER,state TEXT,receipt TEXT,message TEXT)');
    $db->run("INSERT INTO marketplace_price_jobs VALUES(4,'n11',?,'succeeded','fixture',NULL)",[$now-6]);
    $db->run("INSERT INTO marketplace_price_jobs VALUES(1,'n11',?,'succeeded','fixture',NULL)",[$now]);
    verifyWarehouse($health->report(2,$labels)===null,'Tenant boundary.');
    verifyWarehouse(!isset($report->report($admin,0,1)['mainWarehouse']),'Other store received warehouse status.');
    verifyWarehouse(!isset($report->report($admin+['websiteOnly'=>true],0,4)['mainWarehouse']),'Restricted session received warehouse status.');
    try{
        $report->report(['id'=>2,'role'=>'client','company_id'=>4],0,4);
        throw new RuntimeException('Expected admin-only report.');
    }catch(HttpError $e){verifyWarehouse($e->getCode()===403,'Unexpected access response.');}
    $actual=$report->report($admin,0,4);
    verifyWarehouse($actual['mainWarehouse']['state']==='unavailable'&&$actual['mainWarehouse']['active']===null,'Lost warehouse must not fall back to the catalog.');
    verifyWarehouse(count(array_column($actual['items'],'provider'))===count($actual['items']),'Provider keys missing.');
    verifyWarehouse(array_column($actual['items'],'priceOperationAt','provider')['n11']===$now-6,'Wrong price operation timestamp.');
    verifyWarehouse($actual['mainWarehouse']['modelEnabled']===true&&$actual['mainWarehouse']['channels']['n11']['permitted']===true&&
        $actual['mainWarehouse']['channels']['idefix']['permitted']===false,'Wrong channel approval.');
    if(file_put_contents($dir.'/backup.key',random_bytes(32))!==32)throw new RuntimeException('Fixture unavailable.');
    $cipher=new DeliveryCipher($dir.'/backup.key');
    $db->run('CREATE TABLE inventory_products(company_id INTEGER,product_key TEXT,sku TEXT,quantity INTEGER)');
    $db->run('CREATE TABLE inventory_removed_products(company_id INTEGER,product_key TEXT)');
    $db->run('CREATE TABLE inventory_listings(company_id INTEGER,provider TEXT,sku TEXT,listing_key TEXT,remote_id TEXT,evidence TEXT)');
    $stock=['company'=>4,'time'=>$now-120,'stats'=>['total'=>3],'rows'=>[]];
    foreach(['20','25','30'] as $id){
        $key=hash('sha256','fiesta:parasut:'.$id);
        $sku='PRIVATE-'.$id;
        $qty=$id==='25'?null:8;
        $stock['rows'][$key]=['key'=>$key,'parasutId'=>$id,'quantity'=>$qty,'available'=>$qty??0,'sku'=>$sku,'archived'=>$id==='30',
            'inWarehouse'=>true,'reasons'=>[],'barcode'=>'12345'];
        $db->run('INSERT INTO inventory_products VALUES(4,?,?,?)',[$key,$sku,$qty]);
        foreach($labels as $label){
            $evidence=['identityVerified'=>true,'skuConfirmed'=>true,'barcode'=>$label==='PTT AVM'?'000':'12345'];
            $db->run('INSERT INTO inventory_listings VALUES(4,?,?,?,?,?)',[$label,$sku,'listing','remote',json_encode($evidence,JSON_THROW_ON_ERROR)]);
        }
    }
    $db->run("INSERT INTO inventory_listings SELECT * FROM inventory_listings WHERE provider='Koçtaş'");
    $db->run('INSERT INTO inventory_listings SELECT 2,provider,sku,listing_key,remote_id,evidence FROM inventory_listings WHERE company_id=4');
    $writeStock=static function(array $snapshot)use($dir,$cipher):void{
        if(!file_put_contents($dir.'/fiesta-parasut-inventory-v2.enc',$cipher->seal(4,FiestaParasutInventory::SCOPE,$snapshot)))
            throw new RuntimeException('Fixture write failed.');
    };
    $writeStock($stock);
    $out=$health->report(4,$labels);
    verifyWarehouse($out['state']==='ready'&&$out['active']===2&&$out['missing']===1&&$out['review']===1,'Active card projection.');
    verifyWarehouse($out['linked']===2&&$out['channels']['n11']['linked']===2&&$out['channels']['pttavm']['linked']===0&&
        $out['channels']['koctas']['linked']===0,'Invalid, archived or cross-company match.');
    verifyWarehouse($out['reservations']===null&&$out['channels']['n11']['verified']===null,'Missing ledger is not zero.');
    $ledger=new PDO('sqlite:'.$dir.'/fiesta-parasut-orders-v1.sqlite');
    $ledger->exec('CREATE TABLE fiesta_parasut_orders(company_id INTEGER,job_key TEXT PRIMARY KEY,version INTEGER,state TEXT,updated_at INTEGER,payload TEXT)');
    $save=static function(string $key,string $state,array $fields)use($ledger,$cipher,$now):void{
        $job=['key'=>$key,'version'=>1,'updated'=>$now,'state'=>$state]+$fields;
        $sql=$ledger->prepare('INSERT OR REPLACE INTO fiesta_parasut_orders VALUES(4,?,1,?,?,?)');
        $sql->execute([$key,$state,$now,$cipher->seal(4,'fiesta-orders:'.$key,$job)]);
    };
    $save('activation','control',['checked'=>$now]);
    $website=str_repeat('1',24);
    $db->transaction(static function()use($db,$cipher,$website):void{
        (new FiestaWebReservations($db,$cipher,true))->add($website,['20'=>2]);
    });
    $save(FiestaWebReservations::key($website),'offered',['hold'=>['20'=>2]]);
    $offers=new Omnigo\FiestaWebStock($db,$ledger,$cipher,$stock,[],[]);
    $offerKey=hash('sha256','fiesta:parasut:20');
    verifyWarehouse($offers->matchesOfferQuantity($offerKey,'PRIVATE-20','12345',6),'Holds must be subtracted only once.');
    verifyWarehouse(!$offers->matchesOfferQuantity($offerKey,'PRIVATE-20','12345',8),'Stale draft stock.');
    verifyWarehouse(!$offers->matchesOfferQuantity($offerKey,'PRIVATE-20','99999',6),'Wrong barcode.');
    verifyWarehouse(!$offers->matchesOfferQuantity($offerKey,'PRIVATE-25','12345',6),'Wrong SKU.');
    verifyWarehouse(!$offers->matchesOfferQuantity(hash('sha256','fiesta:parasut:25'),'PRIVATE-25','12345',0),'Unknown balance is not zero.');
    $duplicate=$stock;
    $duplicate['rows']['other']=$stock['rows'][$offerKey];
    $duplicate['stats']['total']++;
    $ambiguous=new Omnigo\FiestaWebStock($db,$ledger,$cipher,$duplicate,[],[]);
    verifyWarehouse(!$ambiguous->matchesOfferQuantity($offerKey,'PRIVATE-20','12345',6),'Duplicate SKU.');
    $targets=[];
    foreach(['n11'=>'verified','hepsiburada'=>'accepted','idefix'=>'uncertain','pazarama'=>'blocked','trendyol'=>'verified'] as $provider=>$state){
        $targets[]=['provider'=>$provider,'state'=>$state,'product'=>'20','sku'=>'PRIVATE-20','listing'=>'listing',
            'remote'=>'remote','quantity'=>$provider==='trendyol'?8:6];
    }
    $save('sync','syncing',['sync'=>['at'=>$now-15,'enabled'=>true,'targets'=>$targets]]);
    $db->run('PRAGMA query_only=ON');
    $out=$health->report(4,$labels);
    $channels=$out['channels'];
    verifyWarehouse($out['reservations']===2&&$out['orderCheckedAt']===$now,'Reservation double count.');
    verifyWarehouse($channels['n11']['verified']===1&&$channels['hepsiburada']['pending']===1&&$channels['idefix']['failed']===1&&
        $channels['pazarama']['blocked']===1&&$channels['trendyol']['verified']===0,'Readback verification and transfer outcomes.');
    verifyWarehouse(!str_contains(json_encode($out,JSON_THROW_ON_ERROR),'PRIVATE'),'Card identifier escaped.');
    $stock['time']=$now-3;
    $writeStock($stock);
    verifyWarehouse($health->report(4,$labels)['channels']['n11']['verified']===0,'Prior snapshot cannot confirm a new quantity.');
    $save('activation','control',['checked'=>$now-700]);
    verifyWarehouse($health->report(4,$labels)['reservations']===null,'Expired reservation proof.');
    $db->run('PRAGMA query_only=OFF');
    $db->run("UPDATE inventory_products SET quantity=15 WHERE sku='PRIVATE-20'");
    verifyWarehouse($health->report(4,$labels)['differences']===1,'Warehouse mismatch missed.');
    $stock['time']=$now-10000;
    $writeStock($stock);
    $out=$health->report(4,$labels);
    verifyWarehouse($out['state']==='stale'&&$out['linked']===null&&$out['reservations']===null,'Expired warehouse reused.');
    echo "Fiesta warehouse health OK\n";
}finally{
    unset($save,$ledger);
    foreach(['backup.key','fiesta-parasut-inventory-v2.enc','fiesta-parasut-orders-v1.sqlite'] as $file){
        if(is_file($dir.'/'.$file))unlink($dir.'/'.$file);
    }
    rmdir($dir);
}

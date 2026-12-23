<?php
declare(strict_types=1);

use Omnigo\{Database,Repository,ReportStockInsights,InventorySchema,HttpError};
require dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/fixtures/dashboard-context.php';

function check(bool $value,string $message):void
{
    if(!$value)throw new RuntimeException($message);
}
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
prepareDashboardTestSchema($db);
InventorySchema::install($db);
$repo=new Repository($db);
$company=$repo->createCompany('Test A',['Koçtaş','n11']);
$other=$repo->createCompany('Test B',['Koçtaş']);
$admin=dashboardTestActor($db,'admin');
$client=dashboardTestActor($db,'client',$company);
$today=new DateTimeImmutable('today',new DateTimeZone('Europe/Istanbul'));
$date=static fn(int $n):string=>$today->modify("-$n days")->format(DATE_ATOM);
$stamp=gmdate('c');
$record=static function(int $id,string $kind,array $data)use($db,$stamp):void{
    $db->run('INSERT INTO records(company_id,kind,payload,updated) VALUES(?,?,?,?)',[$id,$kind,json_encode($data,JSON_THROW_ON_ERROR),$stamp]);
};
$key=hash('sha256','sample');
foreach([$company,$other] as $id){
    $record($id,'sync_koctas',['startDate'=>$date(25),'watermark'=>$stamp]);
    foreach([8=>2,1=>7,0=>100] as $days=>$units){
        if($id===$other)$units=99;
        $record($id,'order_koctas',['createdAt'=>$date($days),'orders'=>1,'grossCents'=>12345,'cancelCents'=>0,'returnCents'=>0,
            'products'=>[['sku'=>'SKU-1','title'=>'Test','quantity'=>$units,'netQuantity'=>$units,'grossCents'=>12345,
                'cancelCents'=>0,'returnCents'=>0,'netCents'=>12345]]]);
    }
    $db->run("INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,updated)
        VALUES(?,?,'Test','SKU-1','','',?)",[$id,$key,$stamp]);
    $db->run("INSERT INTO inventory_catalog_jobs(company_id,provider,last_success) VALUES(?,'koctas',?)",[$id,$stamp]);
    $db->run("INSERT INTO inventory_listings(company_id,provider,listing_key,remote_id,product_key,sku,evidence,source_quantity,observed_at)
        VALUES(?,'Koçtaş','key','offer',?,'SKU-1',?,?,?)",[$id,$key,'{"identityVerified":true,"saleActive":1}',$id===$company?3:42,$stamp]);
}
$service=new ReportStockInsights($db);
$db->run('PRAGMA query_only=ON');
$data=$service->report($admin,$company);
check($data['excluded']===['n11'],'missing channel');
check($data['channels']===[['channel'=>'Koçtaş','previous'=>2,'recent'=>7]],'two complete weeks');
check($data['products']===[['sku'=>'SKU-1','title'=>'Test','previous'=>2,'recent'=>7,'stock'=>3]],'verified scoped stock');
check(!str_contains(json_encode($data),'Cents'),'monetary fields');
try{$service->report($client,$other);throw new RuntimeException('cross-company data');}
catch(HttpError $e){check($e->getCode()===403,'company access');}
$db->run('PRAGMA query_only=OFF');
$profile=static function(bool $sales)use($db,$company,$client):void{
    $grants=['analytics'=>['view'=>true],'inventory'=>['view'=>true,'viewSales'=>$sales,'viewMarketplaceStocks'=>true]];
    $policy=['pages'=>['analytics'=>'shown','inventory'=>'shown'],'defaults'=>$grants,'users'=>[$client['id']=>$grants]];
    $db->run('DELETE FROM company_profiles WHERE company_id=?',[$company]);
    $db->run('INSERT INTO company_profiles(company_id,payload) VALUES (?,?)',[$company,json_encode(['workspacePolicy'=>$policy])]);
};
$profile(true);
$customer=$service->report($client,$company);
check($customer['products']===$data['products']&&!str_contains(json_encode($customer),'Cents'),'client projection');
$profile(false);
try{$service->report($client,$company);throw new RuntimeException('denied sales');}
catch(HttpError $e){check($e->getCode()===403,'sales access');}
$db->run('UPDATE inventory_listings SET observed_at=? WHERE company_id=?',[$date(1),$company]);
check($service->report($admin,$company)['products'][0]['stock']===null,'stale stock');
$db->run('UPDATE inventory_listings SET observed_at=?,source_quantity=0 WHERE company_id=?',[$stamp,$company]);
check($service->report($admin,$company)['products'][0]['stock']===0,'verified zero stock');
$db->run("UPDATE inventory_listings SET evidence='{}' WHERE company_id=?",[$company]);
check($service->report($admin,$company)['products'][0]['stock']===null,'unverified stock');
check(array_column($service->report($admin,$company)['alerts'],'kind')===['identity'],'identity alert');
$db->run('UPDATE inventory_listings SET evidence=?,source_quantity=4 WHERE company_id=?',['{"identityVerified":true,"saleActive":0}',$company]);
check(array_column($service->report($admin,$company)['alerts'],'kind')===['closed'],'closed while stocked');
$db->run("UPDATE inventory_products SET sku='SKU-2' WHERE company_id=?",[$other]);
$db->run("UPDATE inventory_listings SET sku='SKU-2' WHERE company_id=?",[$other]);
check(array_column($service->report($admin,$other)['alerts'],'kind')===['idle'],'idle in complete period');
$db->run("INSERT INTO inventory_listings(company_id,provider,listing_key,remote_id,product_key,sku,evidence,source_quantity,observed_at)
    VALUES(?,'Koçtaş','key2','offer2',?,'SKU-2',?,3,?)",[$other,$key,'{"identityVerified":true,"saleActive":1}',$stamp]);
check(array_column($service->report($admin,$other)['alerts'],'kind')===['different'],'conflicting quantities');
check(ReportStockInsights::quantities([['sku'=>'S','netQuantity'=>null]])===null,'unknown quantities');
check(ReportStockInsights::quantities([['sku'=>'','netQuantity'=>1]])===null,'no title matching');
echo "report stock insights OK\n";

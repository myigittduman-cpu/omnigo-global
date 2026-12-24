<?php
declare(strict_types=1);

use Omnigo\{Database,Repository,AssistantInventory,InventorySchema,HttpError};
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
        VALUES(?,'Koçtaş','key','offer',?,'SKU-1',?,?,?)",[$id,$key,'{"identityVerified":true,"saleActive":1,"offerPriceCents":15500}',$id===$company?3:42,$stamp]);
}
$service = new AssistantInventory($db);
$vizyona = $repo->createCompany('VIZYONA',['Koçtaş']);
$viewer = dashboardTestActor($db, 'client', $vizyona);
$profile = static function(int $id, array $actor, bool $sales) use ($db): void {
    $grants=['analytics'=>['view'=>true],'inventory'=>['view'=>true,'viewPurchasePrice'=>false,'viewSales'=>$sales,'viewMarketplaceStocks'=>true]];
    $policy=['pages'=>['analytics'=>'shown','inventory'=>'shown'],'defaults'=>$grants,'users'=>[$actor['id']=>$grants]];
    $db->run('DELETE FROM company_profiles WHERE company_id=?',[$id]);
    $db->run('INSERT INTO company_profiles(company_id,payload) VALUES (?,?)',[$id,json_encode(['workspacePolicy'=>$policy])]);
};
$profile($company, $client, true);
$profile($vizyona, $viewer, true);
$db->run('PRAGMA query_only=ON');
foreach (['summary','stock','price','competitors','price_anomaly'] as $intent) {
    check($service->answer($client,$other,$intent,'SKU-1') === '', 'tenant '.$intent);
}
foreach ([$admin,$client] as $actor) {
    foreach (['stock','summary'] as $intent) {
        $result=$service->answer($actor,$company,$intent,'stok');
        check(str_contains($result,'SKU-1 (3 adet, ~3 gün)') && str_contains($result,'Eksik'), 'forecast '.$result);
    }
}
foreach (['competitors','price_anomaly','price'] as $intent) {
    check($service->answer($viewer,$vizyona,$intent,'SKU-1') === '', 'Vizyona '.$intent);
}
check($service->answer($client,$company,'price','SKU-1') === '', 'cost denied');
$result=$service->answer($admin,$company,'price','SKU-1');
check(str_contains($result,'maliyet'), 'missing cost '.$result);
$db->run('PRAGMA query_only=OFF');
Omnigo\InventoryPurchaseTax::install($db);
$db->run('INSERT INTO inventory_purchase_prices VALUES(?,?,12000,1,1,?)',[$company,$key,$stamp]);
$db->run("INSERT INTO inventory_purchase_tax VALUES(?,?,1,10000,'excluded',2000,12000,10000)",[$company,$key]);
$record($company,'integration_koctas',[]);
$db->run("UPDATE inventory_listings SET listing_key=? WHERE company_id=?", [$key,$company]);
Omnigo\InventoryProgress::recordVerifiedPass($db,$company,'koctas',time()-120,time());
$db->run('PRAGMA query_only=ON');
$result=$service->answer($admin,$company,'price','SKU-1 Koçtaş net kargo 0 net gider 0 KDV %20 komisyon %0 marj %0');
check(str_contains($result,'120,00 TL') && str_contains($result,'155,00 TL'), 'price calculation '.$result);
$directory=sys_get_temp_dir().'/omnigo-ai-'.bin2hex(random_bytes(12));
try {
    $cache=new Omnigo\CompetitorOfferCache($db,$directory);
    $competitors=new AssistantInventory($db,$cache);
    $cache->save($company,'koctas',$cache->revision($company,'koctas'),[$key=>[
        'autoPricingAllowed'=>false,'lowestCompetitorCents'=>10000,
        'offers'=>[['relationship'=>'competitor','priceCents'=>10000]],
    ]], time());
    foreach (['competitors','price_anomaly'] as $intent) {
        $answer=$competitors->answer($client,$company,$intent,'Koçtaş');
        check(str_contains($answer,'SKU-1') && str_contains($answer,'100,00 TL'), $intent.' '.$answer);
    }
} finally {
    if (is_dir($directory)) {
        foreach (glob($directory.'/*') as $file) unlink($file);
        rmdir($directory);
    }
}
$db->run('PRAGMA query_only=OFF');
foreach ([[$company,'ZERO',true],[$company,'UNKNOWN',false],[$other,'PRIVATE',true]] as [$store,$sku,$verified]) {
    $productKey=hash('sha256',$sku);
    $db->run("INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,updated)
        VALUES(?,?,'Test',?,'','',?)",[$store,$productKey,$sku,$stamp]);
    $db->run("INSERT INTO inventory_listings(company_id,provider,listing_key,remote_id,product_key,sku,evidence,source_quantity,observed_at)
        VALUES(?,'Koçtaş',?,?,?,?,?,0,?)",[$store,$sku,$sku,$productKey,$sku,json_encode(['identityVerified'=>$verified,'saleActive'=>false]),$stamp]);
}
$db->run('PRAGMA query_only=ON');
foreach ([$admin,$client] as $actor) {
    $answer=$service->answer($actor,$company,'stock','Kritik stoklar');
    check(str_contains($answer,'ZERO') && !str_contains($answer,'UNKNOWN') && !str_contains($answer,'PRIVATE')
        && str_contains($answer,'SKU-1 (3 adet, ~3 gün)'), 'Verified zero stock '.$answer);
}
check(!array_key_exists('zeroStock',(new Omnigo\ReportStockInsights($db))->report($admin,$company)), 'Original report unchanged');
$db->run('PRAGMA query_only=OFF');
$db->run("DELETE FROM records WHERE company_id=? AND kind IN ('order_koctas','sync_koctas')",[$company]);
$db->run('PRAGMA query_only=ON');
check(str_contains($service->answer($client,$company,'stock','Kritik stoklar'),'ZERO'), 'No sales history');
$db->run('PRAGMA query_only=OFF');
$profile($company,$client,false);
$db->run('UPDATE inventory_listings SET observed_at=? WHERE company_id=?',[$date(1),$company]);
$db->run('PRAGMA query_only=ON');
check($service->answer($admin,$company,'summary','') === '', 'stale quantity');
foreach (['stock','summary','competitors','price_anomaly','price'] as $intent) {
    check($service->answer($client,$company,$intent,'SKU-1') === '', 'no sales '.$intent);
}
echo "assistant inventory OK\n";

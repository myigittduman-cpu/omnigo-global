<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,DirectMarketplaceStore,DirectMarketplaceSyncAdapter,HttpError,InventoryMarketplaceStatus,
    InventoryPanelObservation,InventoryProgress,InventoryRoutes,InventorySchema,InventoryStatusCoverage,Security};

function verify(bool $ok,string $message):void {if(!$ok)throw new RuntimeException($message);}
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
$db->run("INSERT INTO companies VALUES(2,'FIESTA ANKASTRE'),(3,'Other')");
$db->run("INSERT INTO users VALUES(1,'admin@example.test','Admin','x','admin',NULL),(2,'client@example.test','Client','x','client',2)");
$admin=['id'=>1,'role'=>'admin'];
$client=['id'=>2,'role'=>'client','company_id'=>2];
$now=time();$updated=gmdate('c',$now);
foreach(['hepsiburada'=>'Hepsiburada','idefix'=>'idefix','n11'=>'n11'] as $code=>$name){
    $db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(2,'channels',?,?),(2,?,'{}',?)",
        [json_encode(compact('name')+['status'=>'active','selected'=>true]),$updated,'integration_'.$code,gmdate('c',$now-400)]);
    $db->run("INSERT INTO inventory_catalog_jobs(company_id,provider,last_success) VALUES(2,?,?)",[$code,$updated]);
    InventoryProgress::recordVerifiedPass($db,2,$code,$now-120,$now);
}
$add=function(int $id,string $provider,array $extra=[],int $quantity=5,int $age=0,int $company=2,?string $remote=null)use($db,$now):void{
    $proof=$extra+['identityVerified'=>true,'saleActive'=>1,'offerPriceCents'=>10020,'brand'=>'Örnek','sourceTitle'=>'Ürün '.$id,'sourceBarcode'=>'000'.$id];
    $db->run("INSERT INTO inventory_listings(company_id,provider,listing_key,remote_id,product_key,sku,evidence,source_quantity,observed_at) VALUES(?,?,?,?,?,?,?,?,?)",
        [$company,$provider,hash('sha256','listing'.$id),$remote??'000'.$id,hash('sha256','sku'.$id),'SKU-'.$id,json_encode($proof),$quantity,gmdate('c',$now-$age)]);
};
for($i=1;$i<=24;$i++)$add($i,'Hepsiburada');
$add(1,'n11',['offerPriceCents'=>44002],7);
$add(25,'Hepsiburada',['saleActive'=>false]);
$add(26,'Hepsiburada',[],0);
$add(27,'Hepsiburada',['deleted'=>true]);
$add(28,'Hepsiburada',['catalogRemoved'=>true]);
$add(29,'Hepsiburada',['identityVerified'=>false]);
$add(30,'Hepsiburada',[],3,400);
$add(31,'Hepsiburada',[],3,0,3);
$add(32,'Hepsiburada',[],3,0,2,'order-sku:look-up');
$add(33,'Hepsiburada',['offerPriceCents'=>null,'sourceCatalogId'=>'00033']);
$add(34,'Hepsiburada');
$db->run("INSERT INTO inventory_change_events VALUES(2,?,?,1,?,'catalog_review',?)",
    [hash('sha256','review'),hash('sha256','sku34'),json_encode(['provider'=>'hepsiburada']),$updated]);
$add(1,'idefix',['saleActive'=>null]);
$observation=['companyId'=>2,'provider'=>'idefix','listingId'=>'0002','sku'=>'SKU-2','barcode'=>'0002','title'=>'Ürün 2','quantity'=>5];
$panel=InventoryPanelObservation::make($observation,$observation+['observedAt'=>$now,'label'=>'Satışta'],$now);
$add(2,'idefix',['saleActive'=>null,'panelObservation'=>$panel]);
$add(3,'idefix',['saleActive'=>null,'panelObservation'=>$panel]);
$add(4,'idefix',['saleActive'=>false,'panelObservation'=>$panel]);
$read=new InventoryMarketplaceStatus($db);
$before=$db->one('SELECT total_changes() n');
$hb=['provider'=>'Hepsiburada'];
$first=$read->products(2,$hb,true);
$last=$read->products(2,$hb+['page'=>'999'],true);
verify($first['total']===25&&count($first['items'])===20&&$last['page']===1&&count($last['items'])===5,'Only current seller offers across pages');
verify(count(array_unique(array_column([...$first['items'],...$last['items']],'listingKey')))===25,'No paging duplicates');
verify($first['items'][0]['priceCents']===10020&&$first['items'][0]['quantity']===5,'Use the selected seller values');
verify(!array_key_exists('priceCents',$read->products(2,$hb,false)['items'][0]),'Hide prices without viewSales');
$unknown=$read->products(2,$hb+['query'=>'SKU-33'],true)['items'][0];
verify($unknown['priceCents']===null&&$unknown['barcode']===null,'Unknown prices are never zero and catalogue IDs are not seller barcodes');
verify($read->products(2,$hb+['query'=>'00020'],true)['total']===1,'Barcode search preserves leading zeros');
verify($read->products(2,$hb+['query'=>'örnek','pageSize'=>50],true)['total']===25,'Brand search');
verify($read->products(2,$hb+['query'=>'SKU-34'],true)['total']===0,'No unreviewed product');
verify($read->products(2,['provider'=>'n11'],true)['items'][0]['priceCents']===44002,'Same SKU, independent price');
$idefix=$read->products(2,['provider'=>'idefix'],true);
verify($idefix['total']===1&&$idefix['items'][0]['sku']==='SKU-2'&&$idefix['unverifiedCount']===2,'Only a fresh matching panel report proves an unknown offer is for sale');
verify($read->products(2,['provider'=>'idefix','filter'=>'unknown'],true)['total']===2,'Separate unknown sales and explicit closure');
verify($db->one('SELECT total_changes() n')===$before,'Read only');
$db->run("UPDATE inventory_catalog_jobs SET error='failure' WHERE provider='hepsiburada'");
verify(!$read->products(2,$hb,true)['ready']&&!$read->products(2,$hb,true)['items'],'Stale data never displayed as current');
$routes=new InventoryRoutes($db,new Security($db,[]));
foreach([[$client,'GET',['company'=>3],403],[$admin,'POST',[],405],[$admin,'GET',['provider'=>'Shopify'],400],
    [$admin,'GET',['provider'=>'Teknosa'],400],[$admin,'GET',['page'=>-1],400],[$admin,'GET',['provider'=>[]],400],[$admin,'GET',['filter'=>'all'],400],[$admin,'GET',['pageSize'=>1000000],400]] as [$user,$method,$query,$expected]){
    $_GET=$query+['company'=>2]+$hb;
    try{$routes->handle('/api/inventory/marketplace-products',$method,$user);throw new RuntimeException('Expected a rejected request');}
    catch(HttpError $e){verify($e->getCode()===$expected,'HTTP '.$expected.' expected, got '.$e->getCode());}
}
$file=tempnam(sys_get_temp_dir(),'home-coverage-');
if($file===false)throw new RuntimeException('Fixture key unavailable');
try{
    if(file_put_contents($file,random_bytes(32))!==32)throw new RuntimeException('Fixture key could not be written');
    $store=new DirectMarketplaceStore($db,$file);
    $store->save(2,'teknosa',0,['storeName'=>'Fixture','shopId'=>'123'],$admin,'Fixture');
    $db->run("INSERT INTO inventory_catalog_jobs(company_id,provider,last_success) VALUES(2,'teknosa',?)",[$updated]);
    $state=['lastCompletedAt'=>$updated,'catalogPassStartedAt'=>$now-120,'connectionVersion'=>1,'catalogFullCoverage'=>false];
    $db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,?)',
        [DirectMarketplaceSyncAdapter::stateKey(2,'teknosa','stock'),json_encode($state),$now]);
    $add(1,'Teknosa');
    $coverage=new InventoryStatusCoverage($db,$store);
    verify(isset($coverage->homeConnected(2)['teknosa'])&&!isset($coverage->connected(2)['teknosa']),'Read-only home pilot');
    $products=(new InventoryMarketplaceStatus($db,$store))->products(2,['provider'=>'Teknosa'],true);
    verify($products['total']===1&&!$products['complete'],'Partial coverage with a confirmed listing');
    $store->save(2,'teknosa',1,['hidden'=>true],$admin,'Fixture');
    verify(!isset($coverage->homeConnected(2)['teknosa']),'Hidden connections stay hidden');
}finally{unlink($file);}
echo "Home marketplace products passed\n";

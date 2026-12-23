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
$catalog=new \Omnigo\InventoryCatalog($db);
$legacy=['id'=>'OLD-SKU-1','sku'=>'OLD-SKU-1','barcode'=>'OLD-SKU-1','model'=>'model-a','title'=>'Seller product',
    'quantity'=>3,'saleActive'=>null,'offerPriceCents'=>100];
$catalog->observe(2,'idefix',$legacy);
$offer=[...$legacy,'sku'=>'SELLER-1','quantity'=>7,'saleActive'=>true,'offerPriceCents'=>12345];
$catalog->observe(2,'idefix',$offer);
$filter=['provider'=>'idefix','query'=>'SELLER-1'];
$live=$read->products(2,$filter,true);
verify($live['total']===1&&$live['items'][0]['priceCents']===12345&&$live['items'][0]['quantity']===7,
    'A verified seller offer is visible even if matching its legacy stock card needs review');
verify(!isset($read->products(2,$filter,false)['items'][0]['priceCents']),'Seller proof respects price visibility');
verify($db->one("SELECT sku FROM inventory_listings WHERE company_id=2 AND remote_id='OLD-SKU-1'")['sku']==='OLD-SKU-1',
    'Pending card identity is not rewritten');
$db->run("UPDATE inventory_change_events SET created=? WHERE company_id=2 AND payload LIKE '%SELLER-1%'",[gmdate('c',time()+2)]);
verify(!$read->products(2,$filter,true)['total'],'A newer conflict supersedes an earlier seller observation');
$catalog->observe(2,'idefix',[...$offer,'saleActive'=>false]);
verify(!$read->products(2,$filter,true)['total'],'Seller closure expires the retained snapshot');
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
    $db->run("INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,updated) VALUES(2,?,'Fixture','SKU-1','','',?)",[hash('sha256','sku1'),$updated]);
    $analysis=new InventoryMarketplaceStatus($db,$store);
    $history=new Omnigo\InventoryMarketplaceChanges($db,$store);
    $visible=$analysis->listing(2,['provider'=>'Teknosa','filter'=>'active']);
    verify($visible['total']===1&&array_column($visible['providers'],null,'code')['teknosa']['activeCount']===1,'Connected Teknosa in analysis');
    foreach(['0','1'] as $resolve){
        $detail=$analysis->listing(2,['key'=>hash('sha256','sku1'),'resolveAlias'=>$resolve]);
        verify($detail['items'][0]['markets']['Teknosa']['status']==='active','Teknosa card detail');
    }
    verify(isset($history->listing(2,['provider'=>'Teknosa'],false)['items']),'Connected history filter');
    $products=(new InventoryMarketplaceStatus($db,$store))->products(2,['provider'=>'Teknosa'],true);
    verify($products['total']===1&&!$products['complete'],'Partial coverage with a confirmed listing');
    $key=DirectMarketplaceSyncAdapter::stateKey(2,'teknosa','stock');
    $state['catalogStartedAt']=$state['catalogPassStartedAt'];
    $source=['offers'=>[
        ['offer_id'=>'listing1','shop_id'=>'123','shop_sku'=>'SKU-1','product_title'=>'Ürün 1','quantity'=>5,'active'=>true,'price'=>100.20,'currency_iso_code'=>'TRY'],
        ['offer_id'=>'closed','shop_id'=>'123','shop_sku'=>'OTHER','product_title'=>'Kapalı','quantity'=>6,'active'=>false],
    ],'total_count'=>2];
    $record=static function(array &$state,array $source,int $page=0):void{
        $batch=Omnigo\DirectMarketplacePages::catalog('teknosa',$source,$page);
        Omnigo\MiraklActiveOffers::recordPage($state,$source,$batch,$page,'123');
    };
    $record($state,$source);
    $db->run('UPDATE inventory_listings SET remote_id=?,listing_key=? WHERE company_id=2 AND provider=?',
        ['listing1',hash('sha256','listing1'),'Teknosa']);
    $save=static function(array $snapshot)use($db,$key):void{
        $db->run('UPDATE application_preferences SET preference_value=? WHERE preference_key=?',[json_encode($snapshot),$key]);
    };
    $save($state);
    $view=static fn(array $input=[],bool $prices=true)=>(new InventoryMarketplaceStatus($db,$store))->products(2,['provider'=>'Teknosa']+$input,$prices);
    verify($view()['complete']&&$view()['total']===1,'Closed offers must not invalidate a complete active seller list');
    verify(!$view(['filter'=>'unknown'])['complete']&&!$coverage->channels(2,$now,'Teknosa')['Teknosa']['complete'],'No claim for unknown or absent listings');
    verify($view(['query'=>'missing'])['complete']&&$view(['query'=>'missing'])['total']===0,'Completeness is computed before search');
    verify($view([],false)['complete']&&!isset($view([],false)['items'][0]['priceCents']),'Price grants stay in force');
    Omnigo\MarketplaceStockSchema::installAccess($db);
    Omnigo\MarketplaceStockSchema::install($db);
    (new Omnigo\MarketplacePriceQueue($db))->install();
    $db->run("INSERT INTO marketplace_stock_requests(company_id,request_id,product_key,listing_key,sku,remote_id,
        quantity,source_quantity,connection_version,request_hash,state,receipt_id,actor_id,created,updated)
        VALUES(2,'pilot:teknosa:stock','product','listing','sku','remote',4,4,1,'hash','succeeded','stock-1',1,?,?)",
        [$updated,$updated]);
    $health=new Omnigo\ConnectionHealth($db,inventory:$analysis);
    $readHealth=static function()use($health):array{
        $ops=[];
        $results=(new ReflectionMethod($health,'latestUpdates'))->invokeArgs($health,[2,&$ops]);
        return [$results['teknosa'],$ops['teknosa']['priceSource']??null];
    };
    verify($readHealth()===['ready','active_catalog_readback'],'Fresh complete prices verify without a price submission');
    verify(!$analysis->activePricesMatch(3,'teknosa')&&!$analysis->activePricesMatch(2,'n11'),'Scope stays restricted');
    $db->run("INSERT INTO marketplace_price_jobs(company_id,request_id,listing_key,product_key,provider,sku,remote_id,
        price,actor_id,connection_version,state,due,created) VALUES(2,'test','listing','product','teknosa','sku','remote',4900,1,1,'queued',0,?)",[$now]);
    foreach(['queued'=>'updating','checking'=>'updating','uncertain'=>'error','failed'=>'error','cancelled'=>'ready'] as $job=>$expected){
        $db->run("UPDATE marketplace_price_jobs SET state=? WHERE request_id='test'",[$job]);
        verify($readHealth()[0]===$expected,'Preserve the price job outcome: '.$job);
    }
    $noProof=$state;
    unset($noProof['catalogActiveCoverage']);
    $noProof['catalogFullCoverage']=true;
    $save($noProof);
    verify($readHealth()===['stock_only',null],'A full scan alone does not verify prices');
    foreach(['quantity'=>6,'price'=>100.25,'shop_sku'=>'OTHER','offer_id'=>'replaced','active'=>false] as $field=>$value){
        $different=$source;
        $different['offers'][0][$field]=$value;
        $record($state,$different);
        $save($state);
        verify($readHealth()===['stock_only',null],'Mismatch must retain warning: '.$field);
        verify(!$view()['complete'],'A changed field must fail the comparison: '.$field);
    }
    $page1=['total_count'=>51,'offers'=>[]];
    for($i=0;$i<50;$i++)$page1['offers'][]=['offer_id'=>'p'.$i]+$source['offers'][1];
    $page2=['total_count'=>51,'offers'=>[$source['offers'][0]]];
    $record($state,$page1);$record($state,$page2,1);$save($state);
    verify($view()['complete'],'Verify multiple pages including inactive records');
    $stale=$state;
    $stale['catalogActiveCoverage']['startedAt']--;
    $save($stale);
    verify(!$view()['complete'],'A prior scan cannot certify a later scan');
    $duplicates=$page2;
    $duplicates['offers'][0]['offer_id']='p0';
    $record($state,$page1);$record($state,$duplicates,1);
    verify(!isset($state['catalogActiveCoverage']),'Reject duplicate offer IDs across pages');
    $record($state,$page1);$page2['total_count']=52;$page2['offers'][]=$source['offers'][1];$record($state,$page2,1);
    verify(!isset($state['catalogActiveCoverage']),'Reject a changing seller count');
    $source['offers'][0]['shop_id']='124';
    try{$record($state,$source);throw new RuntimeException('Wrong seller');}catch(Omnigo\SyncFailure $error){verify($error->httpStatus===422,'Reject unexpected seller');}
    $store->save(2,'teknosa',1,['hidden'=>true],$admin,'Fixture');
    verify(!isset($coverage->homeConnected(2)['teknosa']),'Hidden connections stay hidden');
    verify(!in_array('teknosa',array_column($analysis->listing(2,[])['providers'],'code'),true),'Hidden Teknosa excluded from analysis');
    try{$history->listing(2,['provider'=>'Teknosa'],true);throw new RuntimeException('Hidden history exposed');}
    catch(InvalidArgumentException $expected){}
}finally{unlink($file);}
echo "Home marketplace products passed\n";

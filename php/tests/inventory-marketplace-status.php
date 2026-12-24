<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,DirectMarketplaceStore,DirectMarketplaceSyncAdapter,HttpError,InventoryMarketplaceStatus,InventoryProgress,
    InventoryRoutes,InventorySchema,MarketplacePublicationQueue,Security};

function check(bool $ok,string $message):void {if(!$ok)throw new RuntimeException($message);}
function keyFor(int $id):string{return hash('sha256','SKU-'.$id);}
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
MarketplacePublicationQueue::install($db);
$db->run("INSERT INTO companies VALUES(2,'Fixture'),(3,'Other')");
$db->run("INSERT INTO users VALUES(1,'admin@example.test','Admin','x','admin',NULL),(2,'client@example.test','Client','x','client',2)");
$now=time();$updated=gmdate('c',$now);
foreach(['hepsiburada'=>'Hepsiburada','n11'=>'n11','idefix'=>'idefix','pazarama'=>'Pazarama'] as $code=>$label){
    $db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(2,'channels',?,?),(2,?,'{}',?)",
        [json_encode(['name'=>$label,'status'=>'active','selected'=>true]),$updated,'integration_'.$code,gmdate('c',$now-400)]);
    $db->run("INSERT INTO inventory_catalog_jobs(company_id,provider,last_success) VALUES(2,?,?)",[$code,$code==='pazarama'?gmdate('c',$now-1900):$updated]);
    if($code!=='idefix')InventoryProgress::recordVerifiedPass($db,2,$code,$now-120,$now);
}
for($i=1;$i<=17;$i++){
    $db->run("INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,updated) VALUES(2,?,?,?,?, '',?)",
        [keyFor($i),'Ürün '.$i,'SKU-'.$i,'84347780295'.sprintf('%02d',$i),$updated]);
}
$db->run("INSERT INTO inventory_removed_products VALUES(2,?,?,1)",[keyFor(15),$updated]);
$db->run("INSERT INTO company_profiles(company_id,payload,version) VALUES(2,?,1)",
    [json_encode(['inventoryStockCodeIdentity'=>['members'=>[keyFor(14)=>keyFor(1)]]])]);
$add=function(int $id,string $label,array $extra=[],int $quantity=4,int $age=0,string $suffix='',int $company=2,?string $sku=null,?string $remote=null)use($db,$now):void{
    $proof=$extra+['identityVerified'=>true,'saleActive'=>1,'offerPriceCents'=>12095];
    $db->run("INSERT INTO inventory_listings(company_id,provider,listing_key,remote_id,product_key,sku,evidence,source_quantity,observed_at) VALUES(?,?,?,?,?,?,?,?,?)",
        [$company,$label,$suffix===''?keyFor($id):hash('sha256','extra-'.$id.$suffix),$remote??'remote-'.$id.$suffix,keyFor($id),$sku??'SKU-'.$id,json_encode($proof),$quantity,gmdate('c',$now-$age)]);
};
$add(1,'Hepsiburada');
$add(1,'Hepsiburada',[],4,0,'b');
$add(2,'Hepsiburada',['saleActive'=>false]);
$add(3,'Hepsiburada',[],0);
$add(4,'Hepsiburada',['saleActive'=>true,'offerPriceCents'=>null]);
$add(5,'Hepsiburada',['identityVerified'=>false]);
$add(6,'Hepsiburada',[],4,140);
$add(7,'Hepsiburada',['catalogRemoved'=>true]);
$add(8,'Hepsiburada',[],4,0,'',2,null,'order-sku:lookup');
$add(9,'Hepsiburada',[],4,0,'',3);
$add(10,'Shopify');
$add(10,'Hepsiburada',['deleted'=>true]);
$add(14,'n11',[],9);
$add(15,'Hepsiburada');
$add(16,'Shopify');
$add(17,'Teknosa');
$add(1,'Pazarama');
$add(1,'idefix');
$add(99,'n11',[],4,0,'',2,'SKU-11');
$add(98,'n11',['sourceBarcode'=>'8434778029512']);
$db->run("INSERT INTO inventory_balances(company_id,provider,line_key,product_key,order_number,sequence_no,source_hash,ordered,cancelled,returned,consumed,invoice_cents,placed_at,updated)
    VALUES(2,'Hepsiburada','old',?,'N1',1,'hash',1,0,0,1,999999,?,?)",[keyFor(4),$updated,$updated]);
$db->run("INSERT INTO inventory_links(company_id,product_key,provider,match_code,state,reason,requested_at) VALUES(2,?,'n11','code','pending','',?)",[keyFor(13),$updated]);
$status=new InventoryMarketplaceStatus($db);
$before=$db->one('SELECT total_changes() n');
$page=$status->listing(2,[]);
$next=$status->listing(2,['page'=>'99']);
foreach([20,50,100] as $size){
    $wide=$status->listing(2,['page'=>'99','pageSize'=>(string)$size]);
    check($wide['page']===0&&$wide['pageSize']===$size&&count($wide['items'])===13,'Market comparison page size and clamping');
}
check($page['total']===13&&$page['cardCount']===13&&count($page['items'])===10&&$next['page']===1&&count($next['items'])===3,'Unique, visible, paginated cards');
$cards=array_column([...$page['items'],...$next['items']],'markets','sku');
$identifiers=array_column([...$page['items'],...$next['items']],'marketplaceIdentifiers','sku');
$byProvider=array_column($identifiers['SKU-1'],'sku','provider');
check($byProvider['n11']==='SKU-14'&&$byProvider['Hepsiburada']==='SKU-1'&&!isset($byProvider['Pazarama']),'Visible channel codes are specific to their seller and current store.');
check(count(array_keys(array_column($identifiers['SKU-1'],'provider'),'Hepsiburada',true))===2,'Both listings remain visible.');
check(!$identifiers['SKU-7']&&!$identifiers['SKU-8']&&!$identifiers['SKU-9']&&!$identifiers['SKU-10'],'Removed, order only, foreign store and storefront rows stay hidden.');
check(count($cards)===13&&!str_contains(json_encode($page),'Shopify'),'No duplicated pages or separate storefront');
$single=$status->listing(2,['key'=>keyFor(13),'page'=>5,'provider'=>'Hepsiburada','filter'=>'active','query'=>'other']);
check($single['total']===1&&$single['items'][0]['key']===keyFor(13)&&$single['page']===0,'Selected detail is independent of the previous page, filter and search');
foreach([14,15,16,17,99] as $id)check(!$status->listing(2,['key'=>keyFor($id)])['items'],'Aliases, hidden and unknown cards stay out of detail');
$resolved=$status->listing(2,['key'=>keyFor(14),'resolveAlias'=>'1']);
check($resolved['resolvedKey']===keyFor(1)&&$resolved['items'][0]['key']===keyFor(1),'Read-only refresh can follow a verified member.');
foreach([15,16,17,99] as $id)check($status->listing(2,['key'=>keyFor($id),'resolveAlias'=>'1'])['resolvedKey']===null,'A hidden card cannot be resolved.');
$channels=array_column($page['providers'],null,'code');
$hb=$channels['hepsiburada'];
check($hb['complete']&&$hb['ready']&&$hb['activeCount']===2&&$hb['totalQuantity']===8&&$hb['checkedAt']===$updated,'Recent pass and distinct active card quantities');
check(!$channels['pazarama']['ready']&&$channels['pazarama']['activeCount']===null&&!$channels['idefix']['complete'],'Stale and partial catalogue distinction');
$market=$cards['SKU-1']['Hepsiburada'];
check($market['status']==='active'&&$market['quantity']===4&&$market['priceCents']===12095&&count($market['offers'])===2&&in_array(keyFor(1),array_column($market['offers'],'listingKey'),true),'Retain both confirmed offers');
check($cards['SKU-2']['Hepsiburada']['status']==='closed'&&$cards['SKU-3']['Hepsiburada']['status']==='out_of_stock','Closed vs depleted');
check($cards['SKU-4']['Hepsiburada']['priceCents']===null,'Do not use last order price');
foreach([5,6,7,8,10] as $id){
    $item=$cards['SKU-'.$id]['Hepsiburada'];
    check($item['status']==='unknown'&&$item['quantity']===null&&$item['priceCents']===null,'Unverified, old, removed, order-only or deleted offer '.$id);
}
check($cards['SKU-9']['Hepsiburada']['status']==='not_found'&&$cards['SKU-9']['idefix']['status']==='unknown','A missing offer needs a tenant-specific full scan');
check($cards['SKU-1']['Pazarama']['quantity']===null&&$cards['SKU-1']['idefix']['quantity']===4,'Fresh partial offer allowed, stale one hidden');
check($cards['SKU-1']['n11']['quantity']===9&&$status->listing(2,['provider'=>'n11'])['total']===1,'Aliases count once on the primary card');
foreach([11,12,13] as $id)check($status->card(2,keyFor($id))['markets']['n11']['status']==='unknown','Possible SKU, barcode or unresolved link prevents creation');
check($status->listing(2,['provider'=>'Hepsiburada','filter'=>'active'])['total']===2&&$status->listing(2,['provider'=>'Hepsiburada','filter'=>'closed'])['total']===2,'Provider and state filters');
check($status->listing(2,['query'=>'sku-14'])['items'][0]['key']===keyFor(1)&&$status->listing(2,['query'=>'8434778029509'])['total']===1,'Search seller code and barcode');
$compare=['presence'=>'all','provider'=>'Hepsiburada','target'=>'n11'];
$presence=$status->listing(2,$compare);
check(!isset($page['presenceCounts'])&&$presence['presenceCounts']===['all'=>4,'missing'=>3,'present'=>1,'review'=>0],
    'Compare real offers including closed and depleted without counting aliases, stale, removed or duplicate listings');
check($presence['provider']==='Hepsiburada'&&$presence['target']==='n11'&&$presence['presence']==='all','Comparison filters round trip');
$listingCounts=array_column($presence['providers'],'listingCount','code');
check($listingCounts['hepsiburada']===4&&$listingCounts['pazarama']===null&&!isset($listingCounts['shopify']),'Per-channel count and visibility');
$cells=array_column($presence['items'],'markets','sku');
check($cells['SKU-1']['n11']['presence']==='present'&&$cells['SKU-1']['idefix']['presence']==='present'
    &&$cells['SKU-1']['Pazarama']['presence']==='unknown'&&$cells['SKU-2']['idefix']['presence']==='unknown'
    &&$cells['SKU-2']['n11']['presence']==='missing','Only verified complete scans can prove absence');
check($status->listing(2,['presence'=>'missing','query'=>'SKU-3']+$compare)['total']===1,'Search combines with absence');
check($status->listing(2,['presence'=>'review','target'=>'idefix']+$compare)['total']===3,'Partial scans are not missing');
check($status->listing(2,['presence'=>'all'])['total']===5,'Exclude unlisted, foreign, removed, deleted, order-only, stale, and storefront-only rows');
check($status->listing(2,['presence'=>'all','provider'=>'Hepsiburada'])['presenceCounts']===['all'=>4,'missing'=>3,'present'=>0,'review'=>4],
    'Across channels an unknown and a missing offer can coexist');
check($before===$db->one('SELECT total_changes() n'),'No changes on reads');
$db->pdo->beginTransaction();
try{
    foreach([8,9,10,11,12,13] as $id)$add($id,'idefix',['saleActive'=>null]);
    $partial=$status->listing(2,['presence'=>'all','provider'=>'idefix','target'=>'n11']);
    $partialCells=array_column($partial['items'],'markets','sku');
    check($partial['total']===7&&$partialCells['SKU-8']['idefix']['presence']==='present'
        &&$partialCells['SKU-8']['idefix']['status']==='unknown','Unknown sale state does not hide an existing listing');
    foreach([11,12,13] as $id)check($partialCells['SKU-'.$id]['n11']['presence']==='review','Ambiguous identity is not missing');
    $paged=$status->listing(2,['presence'=>'all','target'=>'n11','page'=>1]);
    $export=$status->listing(2,['presence'=>'all','target'=>'n11','page'=>1,'export'=>'xlsx']);
    check($export['company']===2&&$export['companyName']==='Fixture'&&count($export['items'])===11
        &&$export['items'][10]['key']===$paged['items'][0]['key'],'Export all filtered pages of one company');
    $exportCells=array_column($export['items'],'markets','sku');
    check($exportCells['SKU-1']['Hepsiburada']['offerCount']===2&&!isset($exportCells['SKU-1']['Hepsiburada']['offers']),
        'Only return the offer summary for Excel');
    $subset=$status->listing(2,['export'=>'xlsx','presence'=>'missing','filter'=>'closed','query'=>'SKU-3']+$compare);
    check($subset['total']===1&&$subset['items'][0]['sku']==='SKU-3'
        &&$subset['items'][0]['markets']['n11']['presence']==='missing','Excel respects all comparison filters');
    check($paged['total']===11&&count($paged['items'])===1&&$paged['presenceCounts']['all']===11,'Counts cover every page');
    $filtered=$status->listing(2,['presence'=>'missing','target'=>'n11','page'=>1]);
    check($filtered['page']===0&&$filtered['total']===7&&count($filtered['items'])===7,'Filter before slicing or clamping');
}finally{$db->pdo->rollBack();}
$db->run("INSERT INTO marketplace_publications VALUES(2,'n11','8434778029504',?,1,1,'{}','pending','',?,?)",[keyFor(5),$now,$now]);
foreach([4,5] as $id)check($status->card(2,keyFor($id))['markets']['n11']['status']==='unknown','Existing publication by barcode or product key');
$db->pdo->beginTransaction();
try{
    InventoryProgress::recordVerifiedPass($db,2,'idefix',$now-120,$now);
    $add(1,'idefix',['saleActive'=>0,'offerPriceCents'=>null,'idefixPoolStatus'=>'vendor_declined'],0,0,'pool',2,'OTHER-SKU');
    $db->run("UPDATE inventory_listings SET source_quantity=NULL WHERE company_id=2 AND provider='idefix' AND sku='OTHER-SKU'");
    $seller=$status->card(2,keyFor(1))['markets']['idefix'];
    check($seller['status']==='active'&&$seller['quantity']===4&&$seller['priceCents']===12095
        &&count($seller['offers'])===1&&$seller['otherOffers'][0]['sku']==='OTHER-SKU','Preserve the separate pool row without hiding a confirmed seller offer');
    $add(1,'idefix',[],5,0,'extra',2,'ANOTHER-SKU');
    check($status->card(2,keyFor(1))['markets']['idefix']['status']==='conflict','Two different seller offers still require review');
}finally{$db->pdo->rollBack();}
$db->run("INSERT INTO inventory_change_events VALUES(2,'review',?,1,?,'catalog_review',?)",[keyFor(1),json_encode(['provider'=>'idefix']),$updated]);
$db->run("INSERT INTO inventory_change_events VALUES(2,'new',?,1,?,'catalog_review',?)",[keyFor(90),json_encode(['provider'=>'n11','sku'=>'SKU-9']),$updated]);
check($status->card(2,keyFor(9))['markets']['n11']['status']==='unknown','Review with a provisional key prevents a duplicate listing');
$review=$status->listing(2,['provider'=>'idefix']);
check($review['items'][0]['markets']['idefix']['status']==='unknown'&&array_column($review['providers'],'activeCount','code')['idefix']===null,'Unresolved identity does not imply zero active products');
$db->pdo->beginTransaction();
try{
    $add(2,'Hepsiburada',['sourceCatalogId'=>'LIVE','barcode'=>'8421152162729'],1,0,'current');
    $market=$status->card(2,keyFor(2))['markets']['Hepsiburada'];
    check($market['status']==='active'&&$market['quantity']===1&&count($market['offers'])===1&&
        count($market['otherOffers'])===1&&$market['otherOffers'][0]['status']==='closed'&&
        $market['offers'][0]['catalogId']==='LIVE','One active listing supplies the displayed price and stock');
    $add(6,'Hepsiburada',['offerPriceCents'=>450000],1,0,'fresh');
    $market=$status->card(2,keyFor(6))['markets']['Hepsiburada'];
    check($market['status']==='active'&&$market['priceCents']===450000&&count($market['offers'])===1&&
        !isset($market['otherOffers']),'An older scan must not shadow a confirmed active offer');
    $add(2,'Hepsiburada',['saleActive'=>false,'barcode'=>'8434778006179'],0,0,'different');
    check(count($status->card(2,keyFor(2))['markets']['Hepsiburada']['offers'])===3,'Keep conflicting barcodes visible');
    $add(3,'Hepsiburada',[],1,0,'another',2,'OTHER-SKU');
    check(count($status->card(2,keyFor(3))['markets']['Hepsiburada']['offers'])===2,'Keep separate seller codes');
    $add(5,'Hepsiburada',[],2,0,'current');
    check(count($status->card(2,keyFor(5))['markets']['Hepsiburada']['offers'])===2,'Unverified current rows remain visible');
    $db->run("INSERT INTO inventory_catalog_progress(company_id,provider,state) VALUES(2,'hepsiburada','incomplete')");
    check(count($status->card(2,keyFor(6))['markets']['Hepsiburada']['offers'])===2,'A partial scan cannot retire previous offers');
}finally{$db->pdo->rollBack();}
$db->run("INSERT INTO inventory_catalog_progress(company_id,provider,state) VALUES(2,'hepsiburada','incomplete')");
check($status->card(2,keyFor(9))['markets']['Hepsiburada']['status']==='unknown','Incomplete scan takes precedence over older pass');
$add(1,'n11',['offerPriceCents'=>9999],7);
$conflict=$status->listing(2,['provider'=>'n11']);
$market=$conflict['items'][0]['markets']['n11'];
check($market['status']==='conflict'&&$market['quantity']===null&&$market['priceCents']===null&&count($market['offers'])===2,'Conflicting offers cannot be collapsed');
check(array_column($conflict['providers'],'totalQuantity','code')['n11']===null,'No total for conflicting quantities');
$db->run("UPDATE inventory_catalog_jobs SET error='failed' WHERE company_id=2 AND provider='hepsiburada'");
check($status->card(2,keyFor(9))['markets']['Hepsiburada']['status']==='unknown','Failed catalogue must not suggest creation');
$routes=new InventoryRoutes($db,new Security($db,[]));
$client=['id'=>2,'role'=>'client','company_id'=>2];$admin=['id'=>1,'role'=>'admin'];
foreach([[$client,'GET',[],403],[$client,'GET',['company'=>3],403],[$admin,'POST',[],405],[$admin,'GET',['provider'=>'Shopify'],400],
    [$admin,'GET',['presence'=>'all','target'=>'Shopify'],400],[$admin,'GET',['presence'=>'invalid'],400],
    [$admin,'GET',['presence'=>'all','target'=>'n11','provider'=>'n11'],400],[$admin,'GET',['presence'=>'all','target'=>[]],400],
    [$client,'GET',['company'=>3,'presence'=>'all'],403],
    [$admin,'GET',['page'=>-1],400],[$admin,'GET',['provider'=>[]],400],[$admin,'GET',['filter'=>'hidden'],400],[$admin,'GET',['key'=>[]],400]] as [$user,$method,$fields,$expected]){
    $_GET=$fields+['company'=>2];
    try{$routes->handle('/api/inventory/marketplace-status',$method,$user);throw new RuntimeException('Expected route rejection');}
    catch(HttpError $error){check($error->getCode()===$expected,'HTTP '.$expected.' expected, got '.$error->getCode());}
}
$file=tempnam(sys_get_temp_dir(),'market-status-');
if($file===false)throw new RuntimeException('Fixture key unavailable');
try{
    if(file_put_contents($file,random_bytes(32))!==32)throw new RuntimeException('Fixture key could not be written');
    $store=new DirectMarketplaceStore($db,$file);
    $store->save(2,'amazontr',0,['storeName'=>'Fixture','clientId'=>'fixture'],$admin,'Fixture');
    $store->save(2,'ciceksepeti',0,['storeName'=>'Fixture','sellerId'=>'123','hidden'=>true],$admin,'Fixture');
    $db->run("INSERT INTO inventory_catalog_jobs(company_id,provider,last_success) VALUES(2,'amazontr',?)",[$updated]);
    $state=['lastCompletedAt'=>$updated,'catalogPassStartedAt'=>$now-120,'connectionVersion'=>1,'catalogFullCoverage'=>true];
    $db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,?)',
        [DirectMarketplaceSyncAdapter::stateKey(2,'amazontr','stock'),json_encode($state),$now]);
    $add(2,'Amazon Türkiye',['saleActive'=>0]);
    $direct=new InventoryMarketplaceStatus($db,$store);
    $results=$direct->listing(2,['provider'=>'Amazon Türkiye']);
    $providers=array_column($results['providers'],null,'code');
    check(!isset($providers['ciceksepeti'])&&$providers['amazontr']['activeCount']===0&&$providers['amazontr']['complete'],'Direct visibility and confirmed zero');
    check($direct->card(2,keyFor(9))['markets']['Amazon Türkiye']['status']==='not_found','Complete direct pass');
    $store->save(2,'amazontr',1,['clientId'=>'changed'],$admin,'Fixture');
    check($direct->card(2,keyFor(9))['markets']['Amazon Türkiye']['status']==='unknown','Connection change blocks old pass');
}finally{unlink($file);}
echo "Inventory marketplace status passed\n";

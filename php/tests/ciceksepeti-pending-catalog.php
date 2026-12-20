<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{CiceksepetiStockGateway,Database,DirectListingPublication,DirectMarketplaceConnections,
    DirectMarketplacePages,DirectMarketplaceReadClient,DirectMarketplaceStore,DirectMarketplaceSyncAdapter,
    DirectMarketplaceTransfers,InventorySchema,ProviderRequestGate,RecentOrderSchema,SyncFailure};

function check(bool $ok,string $message):void
{
    if(!$ok)throw new RuntimeException($message);
}

$pending=['productCode'=>null,'productName'=>'Mutfak eviyesi','stockCode'=>'A12','barcode'=>'8421152151167',
    'productStatusType'=>'ONAY BEKLİYOR','isActive'=>false,'stockQuantity'=>1,'salesPrice'=>2500];
$active=['productCode'=>'PC-1','productName'=>'Mutfak bataryası','stockCode'=>'A13','barcode'=>'',
    'productStatusType'=>3,'isActive'=>true,'stockQuantity'=>3,'salesPrice'=>1000];
$parse=static fn(array $rows):array=>DirectMarketplacePages::catalog('ciceksepeti',
    ['totalCount'=>count($rows),'products'=>$rows],0);
$batch=$parse([$pending,$active]);
check(array_column($batch['items'],'id')===['PC-1'],'Only assigned product codes can be observed in inventory.');
check(array_column($batch['pending'],'sku')===['A12']&&$batch['expectedOfferCount']===2,'Pending entries remain visible and count towards the provider total.');
foreach([['productStatusType'=>3],['isActive'=>true],['stockCode'=>''],['barcode'=>''],['productCode'=>[]]] as $invalid){
    try{$parse([$invalid+$pending]);throw new RuntimeException('Invalid row treated as pending.');}
    catch(SyncFailure $e){check($e->httpStatus===422,'Unexpected failure.');}
}

$configuration=['sellerId'=>'231','apiKey'=>'test-fixture','environment'=>'production'];
$http=static function(string $method,string $url)use($pending):array{
    check($method==='GET','Pending listings must not trigger writes.');
    $body=str_contains($url,'/batch-status/')?['batchId'=>'fixture','itemCount'=>1,
        'items'=>[['status'=>'Success','data'=>['stockCode'=>'A12']]]]:['totalCount'=>1,'products'=>[$pending]];
    return ['status'=>200,'body'=>json_encode($body,JSON_THROW_ON_ERROR)];
};
$gateway=new DirectListingPublication('ciceksepeti',$configuration,time()+30,$http);
$payload=['sku'=>'A12','barcode'=>$pending['barcode'],'data'=>['products'=>[$pending+['images'=>[]]]]];
check($gateway->review('fixture',$payload)==='waiting','No approval before a product code is assigned.');
check($gateway->review('fixture',['barcode'=>'OTHER']+$payload)==='action_required','Conflicting pending barcodes must be investigated.');
check($gateway->review('fixture',['data'=>['products'=>[['stockQuantity'=>0]]]]+$payload)==='waiting','Zero stock cannot turn a pending row into an approval.');
try{$gateway->submit($payload);throw new RuntimeException('A pending listing was submitted a second time.');}
catch(DomainException){}
try{(new CiceksepetiStockGateway($http))->read($configuration,'A12',time()+30,'A12');throw new RuntimeException('SKU used as listing ID.');}
catch(DomainException){}

$db=new Database(['dsn'=>'sqlite::memory:']);
$schema=file_get_contents(__DIR__.'/schema.sqlite.sql');
if($schema===false)throw new RuntimeException('SQLite schema could not be read.');
$db->pdo->exec($schema);
RecentOrderSchema::install($db);
InventorySchema::install($db);
ProviderRequestGate::install($db);
$db->run("INSERT INTO companies VALUES(1,'Test A'),(2,'Test B')");
$db->run("INSERT INTO users VALUES(1,'admin@example.test','Test','-','admin',NULL)");
$db->run('INSERT INTO inventory_tracking(company_id,started_at) VALUES(1,?)',[gmdate('c')]);
$key=tempnam(sys_get_temp_dir(),'pending-test-');
if($key===false)throw new RuntimeException('Temporary key unavailable.');
try{
    if(file_put_contents($key,random_bytes(32))!==32)throw new RuntimeException('Key write failed.');
    $store=new DirectMarketplaceStore($db,$key);
    $settings=new DirectMarketplaceConnections($db,$store);
    $transfer=new DirectMarketplaceTransfers($db,$store);
    $actor=['id'=>1,'role'=>'admin'];
    $settings->saveStore(1,'ciceksepeti',['action'=>'add','storeName'=>'Test A','version'=>0],$actor);
    $settings->saveAndSchedule(1,'ciceksepeti',$configuration+['version'=>1],$actor);

    $rows=[];
    for($i=0;$i<50;$i++)$rows[]=['stockCode'=>'WAIT-'.$i,'barcode'=>'EXAMPLE-'.$i]+$pending;
    $rows[]=$active;
    $rows[]=$pending;
    $reader=new DirectMarketplaceReadClient(static function(string $url)use(&$rows):array{
        parse_str(parse_url($url,PHP_URL_QUERY),$query);
        return ['totalCount'=>count($rows),'products'=>array_slice($rows,((int)$query['Page']-1)*50,50)];
    });
    $adapter=new DirectMarketplaceSyncAdapter($db,$store,'ciceksepeti','stock',$reader);
    $stateKey=DirectMarketplaceSyncAdapter::stateKey(1,'ciceksepeti','stock');
    $read=static fn():array=>json_decode($db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',
        [$stateKey])['preference_value'],true,64,JSON_THROW_ON_ERROR);
    $sync=static fn()=>$adapter->syncReadOnly(1,time()+30);
    $sync();
    check($read()['page']===1&&!$db->one('SELECT 1 FROM inventory_products'),'Pending rows must not create stock cards.');
    $sync();
    $state=$read();
    check($state['catalogFullCoverage']===true&&!isset($state['page']),'A mixed catalogue scan can finish.');
    check(count($state['catalogPending'])===51,'Pending rows from all pages are retained.');
    check(array_column($db->all('SELECT remote_id FROM inventory_listings'),'remote_id')===['PC-1'],'Pending rows are not assigned fake remote IDs.');
    $status=$transfer->status(1,'ciceksepeti')['stock'];
    check($status['pendingApprovalCount']===51&&!str_contains(json_encode($status,JSON_THROW_ON_ERROR),'WAIT-'),
        'The portal receives only the count of pending approvals.');
    check(!isset($transfer->status(2,'ciceksepeti')['stock']['pendingApprovalCount']),'Pending counts cannot cross store boundaries.');
    $rows=[$active,['productCode'=>'PC-2','productStatusType'=>3,'isActive'=>true]+$pending];
    $sync();
    check(empty($read()['catalogPending']),'A later complete pass removes approved rows from the pending list.');
    check(array_column($db->all('SELECT remote_id FROM inventory_listings ORDER BY remote_id'),'remote_id')===['PC-1','PC-2'],
        'Only a real provider ID can create the inventory listing.');
}finally{
    if(is_file($key))unlink($key);
}
echo "Çiçeksepeti bekleyen ilan ayrımı ve katalog aktarımı doğrulandı.\n";

<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{CustomerInitialPolicy,CustomerNotificationPolicy,Database,DeliveryCipher,FileCenterProducts,InventoryCatalog,InventoryChangeEvents,InventoryPurchaseImport,InventoryPurchasePrices,InventorySchema,MobilePushMessage,NotificationFeed,NotificationSchema,OperationalNotifications};

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
NotificationSchema::migrate($db);
\Omnigo\SupportSchema::migrate($db);
\Omnigo\ShipmentSchema::install($db);
\Omnigo\DeliverySchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'Bir'),(2,'İki')");
$db->run("INSERT INTO users VALUES(1,'admin@example.test','Yönetici','hash','admin',NULL),(2,'other@example.test','Diğer','hash','admin',NULL),(3,'client@example.test','Müşteri','hash','client',1)");
$profile=CustomerInitialPolicy::template($db);
$profile['pages']['inventory']='shown';
$db->run('INSERT INTO company_profiles(company_id,payload) VALUES(1,?)',
    [json_encode(['workspacePolicy'=>$profile],JSON_THROW_ON_ERROR)]);
$admin=['id'=>1,'role'=>'admin'];
$other=['id'=>2,'role'=>'admin'];
$inventory=new InventoryCatalog($db);
$a=$inventory->ingest(1,'Hepsiburada',['id'=>'first','sku'=>'A-1','barcode'=>'0000000000017','title'=>'Birinci ürün','quantity'=>3,'saleActive'=>true]);
$b=$inventory->ingest(1,'Hepsiburada',['id'=>'second','sku'=>'B-1','barcode'=>'0000000000024','title'=>'İkinci ürün','quantity'=>2,'saleActive'=>true]);
$c=$inventory->ingest(1,'Hepsiburada',['id'=>'third','sku'=>'C-1','barcode'=>'0000000000031','title'=>'Üçüncü ürün','quantity'=>0,'saleActive'=>false]);
$inventory->ingest(2,'Hepsiburada',['id'=>'first','sku'=>'A-1','barcode'=>'0000000000017','title'=>'Birinci ürün','quantity'=>7,'saleActive'=>true]);
$service=new InventoryPurchaseImport($db);
$prices=new InventoryPurchasePrices($db);
function check(bool $result,string $message):void{if(!$result)throw new RuntimeException($message);}
function reject(callable $callback,string $message):void
{
    try{$callback();}catch(DomainException|OutOfBoundsException){return;}
    throw new RuntimeException($message);
}
function approve(array $row,array $card):array
{
    return ['approval'=>['row'=>$row['id'],'productKey'=>$card['key'],'fingerprint'=>$card['fingerprint'],'priceVersion'=>$card['priceVersion']]];
}
$draft=$service->preview(1,['filename'=>'Alış.xlsx','rows'=>[
    ['sku'=>'a-1','barcode'=>'0000000000017','title'=>'İkinci ürün','amountCents'=>123456],
    ['sku'=>'C-1','barcode'=>'0000000000024','amountCents'=>55900],
    ['title'=>'Üçüncü ürün','amountCents'=>78000],
    ['sku'=>'B-1','amountCents'=>null],
]],$admin);
$id=$draft['id'];
check($draft['counts']===['applied'=>0,'ready'=>1,'review'=>2,'invalid'=>1],'Only a single verified identity is ready.');
check(!$prices->forKeys(1,[$a,$b,$c]),'Preview never changes prices.');
reject(fn()=>$service->read(2,$id,$admin),'Other store cannot open the import.');
reject(fn()=>$service->read(1,$id,['id'=>3,'role'=>'client']),'Customer cannot open an administrative import.');
reject(fn()=>$service->apply(1,$id,['automatic'=>true],$other),'Another administrator cannot apply the upload.');
reject(fn()=>$service->refreshPreview(1,$id,$other),'Only the upload owner can refresh its saved preview.');
check($service->refreshPreview(1,$id,$admin)['counts']===$draft['counts']&&!$prices->forKeys(1,[$a,$b,$c]),
    'Refreshing the preview does not write purchase prices.');
$result=$service->apply(1,$id,['automatic'=>true],$admin);
check($result['counts']['applied']===1&&$result['counts']['review']===2,'Conflicting and title-only rows stay pending.');
check($prices->forKeys(1,[$a,$b,$c])[$a]['purchasePriceCents']===123456&&!$prices->forKeys(2,[$a]),'Automatic price uses the correct product and tenant.');
$unchanged=$service->apply(1,$id,['automatic'=>true],$admin);
check($unchanged['revision']===$result['revision'],'Retry does not write or notify again.');
$choices=$service->search(1,$id,'B-1',$admin)['items'];
check(count($choices)===1&&$choices[0]['key']===$b,'Manual search finds the canonical product despite conflicting identifiers.');
$approved=$service->apply(1,$id,approve($result['rows'][1],$choices[0]),$admin);
check($approved['counts']['applied']===2&&$approved['counts']['review']===1&&$prices->forKeys(1,[$b])[$b]['purchasePriceCents']===55900,'Approval writes only the selected stock card.');
$stale=$service->preview(1,['rows'=>[['sku'=>'C-1','amountCents'=>3000]]],$admin);
$prices->save(1,['productKey'=>$c,'version'=>0,'amountCents'=>4000,'requestId'=>'another-purchase-price'], $admin);
$stale=$service->apply(1,$stale['id'],['automatic'=>true],$admin);
check($stale['counts']['review']===1&&$prices->forKeys(1,[$c])[$c]['purchasePriceCents']===4000,'Current price is preserved after concurrent change.');
$duplicate=$service->preview(1,['rows'=>[['sku'=>'A-1','amountCents'=>50],['barcode'=>'0000000000017','amountCents'=>60]]],$admin);
check($duplicate['counts']['ready']===0&&$duplicate['counts']['review']===2,'Duplicate price rows require review.');
$duplicate=$service->apply(1,$duplicate['id'],approve($duplicate['rows'][0],$duplicate['rows'][0]['suggestions'][0]),$admin);
reject(fn()=>$service->apply(1,$duplicate['id'],approve($duplicate['rows'][1],$duplicate['rows'][1]['suggestions'][0]),$admin),'Second line cannot overwrite the same product.');
$version=$prices->forKeys(1,[$c])[$c]['purchasePriceVersion'];
$prices->save(1,['productKey'=>$c,'version'=>$version,'amountCents'=>8000,'requestId'=>'existing-purchase-tax-rate',
    'vatBasis'=>'excluded','vatRateBasisPoints'=>2000],$admin);
$gross=$service->preview(1,['rows'=>[['sku'=>'C-1','amountCents'=>12000]]],$admin);
$service->apply(1,$gross['id'],['automatic'=>true],$admin);
$current=$prices->forKeys(1,[$c])[$c];
check($current['purchasePriceCents']===12000&&$current['purchaseVatBasis']==='included'
    &&$current['purchaseNetCents']===10000&&$current['purchaseVatRateBasisPoints']===2000,
    'Excel amount is gross and the previously known tax rate is retained.');
$cipher=DeliveryCipher::withKey(str_repeat('i',32));
(new InventoryChangeEvents($db))->publish(1,$cipher);
$notification=$db->one("SELECT * FROM order_notifications WHERE json_extract(payload,'$.purchaseImportId')=? ORDER BY json_extract(payload,'$.revision') DESC LIMIT 1",[$id]);
$detail=(new OperationalNotifications($db,$cipher))->detail(1,(int)$notification['id']);
check($detail['purchaseImportId']===$id&&$detail['counts']['applied']===2,'Notification points to the exact report.');
check((new CustomerNotificationPolicy($db,$admin,1))->permits($notification),'The purchase import notification can be opened.');
check(!(new CustomerNotificationPolicy($db,$admin,2))->permits($notification),'A different shop cannot open the notification.');
check(in_array((int)$notification['id'],array_column((new NotificationFeed($db,$cipher))->listing(1,1,0,'all','stocks')['items'],'id'),true),
    'The readable purchase import notification appears in the stock feed.');
check($service->read(1,$id,$admin)['rows'][0]['currentPurchasePriceCents']===50,'The report shows the live stock card price.');
$fileProducts=new FileCenterProducts($db);
$file=$fileProducts->listing(1,0,'A-1',showPurchasePrice:true);
check($file['showPurchasePrice']&&$file['items'][0]['purchasePriceCents']===50,'File Center uses the same gross purchase price.');
check(!array_key_exists('purchasePriceCents',$fileProducts->listing(1,0,'A-1')['items'][0]),'File Center omits prices without a purchase price grant.');
$db->pdo->beginTransaction();
try{
    $policy=$profile;
    $policy['notifications']['stockPurchasePrice']=false;
    $policy['notifications']['transfer']=true;
    $db->run('INSERT INTO company_profiles(company_id,payload) VALUES(1,?) ON CONFLICT(company_id) DO UPDATE SET payload=excluded.payload',
        [json_encode(['workspacePolicy'=>$policy],JSON_THROW_ON_ERROR)]);
    check(!(new CustomerNotificationPolicy($db,$admin,1))->permits($notification),'Turning off price notices closes the detail.');
    check(!in_array((int)$notification['id'],array_column((new NotificationFeed($db,$cipher))->listing(1,1,0)['items'],'id'),true),
        'Purchase notices cannot fall through to the transfer feed.');
}finally{$db->pdo->rollBack();}
check(str_contains(MobilePushMessage::create([], $notification,'price')['url'],'view=inventory'),'Native notifications open the inventory result.');
check((new NotificationFeed($db,$cipher))->listing(3,1,0)['counts']['all']===0,'Administrative import notices stay private.');
$large=[];
for($i=1;$i<=101;$i++){
    $sku='BATCH-'.$i;
    $inventory->ingest(1,'Hepsiburada',['id'=>$sku,'sku'=>$sku,'title'=>'Batch '.$i,'quantity'=>1,'saleActive'=>true]);
    $large[]=['sku'=>$sku,'amountCents'=>1000+$i];
}
$file=$service->preview(1,['filename'=>'Toplu alış.xlsx','rows'=>$large],$admin);
$first=$service->apply(1,$file['id'],['automatic'=>true],$admin);
check($first['continue']&&$first['counts']['applied']===100&&$first['counts']['ready']===1,'Large reports commit in bounded batches.');
$second=$service->apply(1,$file['id'],['automatic'=>true],$admin);
check($second['counts']['applied']===101&&$second['counts']['ready']===0,'A resumed import processes only the next batch.');
check((int)$db->one("SELECT COUNT(*) total FROM inventory_change_events WHERE json_extract(payload,'$.purchaseImportId')=?",[$file['id']])['total']===1,
    'A multi-batch upload generates one completion notification.');
$now=time();
$db->run('INSERT INTO inventory_catalog_verified_passes(company_id,provider,started_at,completed_at) VALUES(?,?,?,?)',
    [1,'hepsiburada',$now-60,$now]);
$db->run('UPDATE inventory_listings SET evidence=? WHERE company_id=? AND product_key=?',
    [json_encode(['catalogBarcode'=>'0000000000048']),1,$b]);
$catalogOnly=$service->preview(1,['rows'=>[['sku'=>'B-1','barcode'=>'0000000000048','amountCents'=>555]]],$admin);
check($catalogOnly['rows'][0]['state']==='review'&&$catalogOnly['rows'][0]['suggestions'][0]['key']===$b,
    'A catalogue barcode may suggest a product, but cannot replace the barcode on its stock card.');
$db->run('UPDATE inventory_listings SET evidence=? WHERE company_id=? AND product_key=?',
    [json_encode(['catalogBarcode'=>'0000000000017']),1,$b]);
$collision=$service->preview(1,['rows'=>[['sku'=>'A-1','barcode'=>'0000000000017','amountCents'=>666]]],$admin);
check($collision['rows'][0]['state']==='review'&&count($collision['rows'][0]['suggestions'])===2,
    'A current catalogue barcode on a different card blocks automatic price changes.');
$latest=$prices->forKeys(1,[$a])[$a];
$prices->save(1,['productKey'=>$a,'version'=>$latest['purchasePriceVersion'],'amountCents'=>222222,'requestId'=>'newer-canonical-price'],$admin);
$reported=$service->read(1,$id,$admin)['rows'][0];
check($reported['amountCents']===123456&&$reported['currentPurchasePriceCents']===222222,
    'An old import preserves its workbook amount and reads the latest stock card price.');
$db->run("UPDATE company_profiles SET payload=json_set(payload,'$.inventoryStockCodeIdentity',json(?)) WHERE company_id=1",
    [json_encode(['members'=>[$a=>$b]],JSON_THROW_ON_ERROR)]);
$reported=$service->read(1,$id,$admin)['rows'][0];
check($reported['appliedProduct']['key']===$a&&$reported['amountCents']===123456&&$reported['currentPurchasePriceCents']===55900,
    'Merging a stock card leaves the historical row intact and redirects only the current purchase price.');
echo "Purchase price import checks passed.\n";

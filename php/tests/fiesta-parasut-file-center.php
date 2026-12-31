<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,DeliveryCipher,FiestaParasutInventory,FileCenterProducts,FileCenterSchema,InventorySchema};

function verifyWarehouseFiles(bool $ok,string $reason):void
{
    if(!$ok)throw new RuntimeException($reason);
}
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
FileCenterSchema::install($db);
$db->run("INSERT INTO companies VALUES(4,'FIESTA ANKASTRE'),(8,'Other')");
$db->run("INSERT INTO application_preferences VALUES(?,'fixture',1,?)",[hash('sha256','fiesta-parasut-archive:v1'),time()-5]);
$stamp=gmdate('c');
$db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(4,'channels',?,?),(4,'integration_n11','{}',?)",
    [json_encode(['name'=>'n11','status'=>'active','selected'=>true],JSON_THROW_ON_ERROR),$stamp,$stamp]);
$legacy=hash('sha256','legacy');
$db->run("INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,quantity,updated)
    VALUES(4,?,'OLD','AB','','',74,?)",[$legacy,$stamp]);
$db->run("INSERT INTO inventory_removed_products VALUES(4,?,?,0)",[$legacy,$stamp]);
$db->run("INSERT INTO inventory_listings(company_id,provider,listing_key,remote_id,product_key,sku,evidence,source_quantity,observed_at)
    VALUES(4,'n11','existing','remote',?,'AB',?,74,?)",[$legacy,
        json_encode(['identityVerified'=>true,'skuConfirmed'=>true,'saleActive'=>1,'offerPriceCents'=>987],JSON_THROW_ON_ERROR),$stamp]);
$db->run("INSERT INTO inventory_balances VALUES(4,'n11','line',?,'INV1',1,'hash',2,0,0,0,600,?,?)",[$legacy,$stamp,$stamp]);
$rows=$prices=[];
foreach(['AB','ZERO','DUP','dup','OLD',''] as $id=>$sku){
    $key=hash('sha256','fiesta:parasut:'.$id);
    $rows[$key]=['key'=>$key,'parasutId'=>(string)$id,'sku'=>$sku,'title'=>'New '.$sku,'barcode'=>'',
        'archived'=>$sku==='OLD','inWarehouse'=>true,'quantity'=>$sku==='ZERO'?0:3,'available'=>3,'reasons'=>[]];
    $prices[$key]=['purchaseCents'=>222];
}
$snapshot=['company'=>4,'rows'=>$rows,'stats'=>['total'=>count($rows)],'time'=>time(),'prices'=>$prices];
$cipher=DeliveryCipher::withKey(random_bytes(32));
$dir=sys_get_temp_dir().'/warehouse-view-'.bin2hex(random_bytes(8));
if(!mkdir($dir,0700))throw new RuntimeException('Missing test directory.');
$file=$dir.'/fiesta-parasut-inventory-v2.enc';
try{
    $center=new FileCenterProducts($db,warehouse:new FiestaParasutInventory($dir,$cipher));
    verifyWarehouseFiles($center->listing(4,0)['aged'],'Missing snapshot must never expose legacy rows.');
    file_put_contents($file,$cipher->seal(4,FiestaParasutInventory::SCOPE,$snapshot));
    $view=$center->listing(4,99,showPurchasePrice:true,availability:'stocked',showIdentifiers:true);
    verifyWarehouseFiles($view['total']===1&&$view['page']===0&&array_column($view['providers'],'name')===['n11'],'Scope, deduplication or pagination failed.');
    $card=$view['items'][0];
    verifyWarehouseFiles($card['name']==='New AB'&&$card['warehouseQuantity']===3&&$card['purchasePriceCents']===222,'Wrong product source.');
    verifyWarehouseFiles($card['markets']['n11']===['status'=>'code_matched','listed'=>false,'priceCents'=>300,'priceSource'=>'sale']
        &&$card['latestOrderNumber']==='INV1'&&$card['marketplaceIdentifiers'][0]['sku']==='AB','A listing was treated as a sale or lost order evidence.');
    $all=$center->listing(4,0);
    verifyWarehouseFiles($all['total']===2&&!isset($all['items'][0]['purchasePriceCents'],$all['items'][0]['marketplaceIdentifiers']),'Unexpected access or card count.');
    verifyWarehouseFiles($center->listing(4,0,'zero',availability:'other')['items'][0]['warehouseQuantity']===0,'Wrong zero-stock filtering.');
    verifyWarehouseFiles($center->listing(8,0)['total']===0,'Cross-tenant leak.');
    $db->run("INSERT INTO file_center_hidden_products VALUES(4,?,1,?)",[$card['key'],$stamp]);
    verifyWarehouseFiles($center->listing(4,0,availability:'stocked')['total']===0,'Hidden row resurfaced.');
    $snapshot['time']=time()-20000;
    file_put_contents($file,$cipher->seal(4,FiestaParasutInventory::SCOPE,$snapshot));
    verifyWarehouseFiles($center->listing(4,0)['items']===[],'Stale source must not revive old products.');
}finally{
    if(is_file($file))unlink($file);
    rmdir($dir);
}
echo "Fiesta Paraşüt file centre checks passed\n";

<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,HttpError,InventoryLocalPrices,InventoryProfitEstimate,InventoryRoutes,InventorySchema,Security};

function check(bool $ok,string $message): void
{
    if(!$ok)throw new RuntimeException($message);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
InventoryLocalPrices::install($db);
$db->run("INSERT INTO companies VALUES (1,'Other'),(4,'FIESTA ANKASTRE')");
$key=str_repeat('a',64);
foreach([1,4] as $id){
    foreach(['Çelik ürün','Marka XY-100 siyah','XYZ1000','XY100 ve ZZ999','XY1000','Model AB-123'] as $i=>$title){
        $db->run("INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,quantity,updated)
            VALUES (?,?,?,?,'','',2,'2026-12-04')",[$id,str_repeat(chr(97+$i),64),$title,'PR'.$i]);
    }
}
$db->run('INSERT INTO inventory_purchase_prices(company_id,product_key,amount_cents,actor_id,updated) VALUES(4,?,12000,1,?)',[$key,gmdate('c')]);
$db->run("INSERT INTO inventory_local_prices(company_id,product_key,provider,amount_cents,actor_id,updated) VALUES(4,?,'n11',21000,1,?)",[$key,gmdate('c')]);
$ref=tempnam(sys_get_temp_dir(),'estimate');
if($ref===false)throw new RuntimeException('Temporary directory unavailable');
try{
    $json=json_encode([['ÇELİK ÜRÜN',2],['XY 100',10.125],['ZZ999',15],['AB123',1],['AB 123',2]],JSON_THROW_ON_ERROR);
    check(file_put_contents($ref,$json)===strlen($json),'Reference write failed');
    $estimates=new InventoryProfitEstimate($db,$ref);
    $page=$estimates->listing(4,['pageSize'=>50]);
    check($page['total']===6&&$page['pageSize']===50,'Invalid page');
    $rows=array_column($page['items'],null,'sku');
    check($rows['PR0']['desi']===2.0&&$rows['PR0']['purchaseCents']===12000&&$rows['PR0']['saleCents']===21000,'Incorrect cost or desi');
    check($rows['PR1']['desi']===10.125,'Embedded model missed');
    foreach(['PR2','PR3','PR4','PR5'] as $sku)check($rows[$sku]['desi']===null,'Ambiguous or partial model accepted');
    $other=$estimates->listing(1,['query'=>'PR0']);
    check($other['total']===1&&$other['items'][0]['desi']===null&&$other['items'][0]['saleCents']===null&&$other['items'][0]['purchaseCents']===null,'Cross-store data');
    $current=['health'=>'current','offerPriceCents'=>300];
    check(InventoryProfitEstimate::sale([],[$current,['health'=>'stale','offerPriceCents'=>400]])===300,'Stale price');
    check(InventoryProfitEstimate::sale([],[$current,['health'=>'current','offerPriceCents'=>400]])===null,'Ambiguous price');
    check(InventoryProfitEstimate::sale([500],[$current])===500,'Explicit price');
    $_GET=['company'=>'4','detail'=>'profit-estimate'];
    try{
        (new InventoryRoutes($db,new Security($db,[])))->handle('/api/inventory','GET',['role'=>'client','company_id'=>4,'id'=>5]);
        throw new RuntimeException('Client not denied');
    }catch(HttpError $e){check($e->getCode()===403&&str_contains($e->getMessage(),'yönetici yetkisi'),'Admin-only route');}
}finally{unlink($ref);}
echo "Inventory profit estimate OK\n";

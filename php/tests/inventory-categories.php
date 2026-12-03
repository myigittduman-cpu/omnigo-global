<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,InventoryCategories,InventoryRead,InventorySchema};

function check(bool $value,string $message):void
{
    if(!$value)throw new RuntimeException($message);
}
function rejected(callable $operation,string $type):void
{
    try{$operation();}catch(Throwable $error){check($error instanceof $type,$error->getMessage());return;}
    throw new RuntimeException('Geçersiz işlem kabul edildi.');
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
$db->run("INSERT INTO companies VALUES (1,'Bir'),(2,'İki')");
$rootKey=str_repeat('a',64);$childKey=str_repeat('b',64);
foreach([[1,$rootKey,'A',9],[1,$childKey,'B',7],[2,$rootKey,'A',15]] as [$company,$key,$sku,$quantity]){
    $db->run("INSERT INTO inventory_products (company_id,product_key,title,sku,barcode,image_url,quantity,updated) VALUES (?,?, 'Deneme ürünü',?,'','',?,'2026-12-04')",[$company,$key,$sku,$quantity]);
}
$categories=new InventoryCategories($db);
$parent=$categories->save(1,['name'=>'Beyaz Eşya']);
$child=$categories->save(1,['name'=>'Çamaşır Makineleri','parentId'=>$parent['id']]);
$other=$categories->save(2,['name'=>'Beyaz Eşya']);
rejected(fn()=>$categories->save(1,['name'=>'beyaz eşya']),DomainException::class);
rejected(fn()=>$categories->save(1,[...$parent,'name'=>'Beyaz Eşya','parentId'=>$child['id']]),DomainException::class);
rejected(fn()=>$categories->save(1,['name'=>'Başka mağazanın altı','parentId'=>$other['id']]),OutOfBoundsException::class);
rejected(fn()=>$categories->assign(1,['productKey'=>$childKey,'categoryId'=>$other['id'],'version'=>0]),OutOfBoundsException::class);
rejected(fn()=>$categories->assign(2,['productKey'=>$childKey,'categoryId'=>$other['id'],'version'=>0]),OutOfBoundsException::class);
$assigned=$categories->assign(1,['productKey'=>$rootKey,'categoryId'=>$parent['id'],'version'=>0]);
$childAssigned=$categories->assign(1,['productKey'=>$childKey,'categoryId'=>$child['id'],'version'=>0]);
check($categories->assignment(1,$childKey)===$childAssigned,'Açılan kartta atama korunmalı.');
check($categories->assignment(2,$rootKey)===['categoryId'=>'','version'=>0],'Atama diğer mağazada görünmemeli.');
check(array_column($categories->list(1),'count')===[2,1],'Üst kategori alt ürünleri saymalı.');
check($categories->list(1)[1]['path']==='Beyaz Eşya / Çamaşır Makineleri','Kategori yolu korunmalı.');
$page=(new InventoryRead($db))->productPage(1,filter:'all',stockCategories:$categories->subtree(1,$parent['id']));
check($page['total']===2,'Üst kategori filtresi alt kartları içermeli.');
$page=(new InventoryRead($db))->productPage(1,filter:'all',stockCategories:$categories->subtree(1,$child['id']));
check(array_column($page['rows'],'sku')===['B'],'Alt kategori yalnız ilgili kartları içermeli.');
$categories->save(1,[...$child,'name'=>'Çamaşır Makineleri','parentId'=>$parent['id'],'active'=>false]);
rejected(fn()=>$categories->assign(1,['productKey'=>$rootKey,'categoryId'=>$child['id'],'version'=>$assigned['version']]),OutOfBoundsException::class);
rejected(fn()=>$categories->assign(1,['productKey'=>$rootKey,'categoryId'=>'','version'=>0]),DomainException::class);
$cleared=$categories->assign(1,['productKey'=>$rootKey,'categoryId'=>'','version'=>$assigned['version']]);
check($cleared===['categoryId'=>'','version'=>2],'Atama kaldırılınca sürüm korunmalı.');
check(array_map('intval',array_column($db->all('SELECT quantity FROM inventory_products ORDER BY company_id,product_key'),'quantity'))===[9,7,15],'Stok adetleri korunmalı.');
echo "Kategori ağacı, kart ataması, alt kategori filtresi, mağaza sınırı ve stok koruması geçti.\n";

<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,InventoryCategories,InventoryChannelTemplates,InventoryRead,InventorySchema};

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
$db->run("INSERT INTO companies VALUES (3,'TERZİOĞLU SHOP'),(4,'FIESTA ANKASTRE'),(5,'VİZYONA')");
$when=gmdate('c');
foreach([3,4,5] as $company){
    foreach(['n11'=>'n11','pazarama'=>'Pazarama','hepsiburada'=>'Hepsiburada','koctas'=>'Koçtaş'] as $provider=>$label){
        $db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES (?,'channels',?,?)",[$company,
            json_encode(['name'=>$label,'selected'=>true,'status'=>'active','hidden'=>$provider==='pazarama']),$when]);
        if($provider!=='hepsiburada')$db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES (?,?,'{}',?)",
            [$company,'integration_'.$provider,$when]);
    }
}
$templates=new InventoryChannelTemplates($db);
check(!in_array('pazarama',array_column($templates->visibleChannels(4),'id'),true),'A hidden connection cannot appear in the category picker.');
$eligible=fn(int $company)=>array_values(array_column(array_filter($templates->channels($company),
    static fn(array $row)=>!empty($row['categoryMapping'])),'id'));
check($eligible(4)===['n11']&&!$eligible(3)&&!$eligible(5),'Yalnız görünür, bağlı ve kategoriyle yayınlanan Fiesta kanalı seçilebilmeli.');
$new=['name'=>'Ürün','terms'=>['channels'=>['n11'=>['categoryId'=>'00055']]]];
foreach([2,3,5] as $company)rejected(fn()=>$categories->save($company,$new),InvalidArgumentException::class);
foreach(['koctas','shopify','pazarama','hepsiburada','amazontr'] as $provider)
    rejected(fn()=>$categories->save(4,['name'=>'Hatalı','terms'=>['channels'=>[$provider=>['categoryId'=>'9']]]]),InvalidArgumentException::class);
foreach([['shippingCents'=>25,...$new['terms']],['channels'=>['n11'=>['categoryId'=>'4','commissionBasisPoints'=>10]]]] as $terms)
    rejected(fn()=>$categories->save(4,['name'=>'Hatalı','terms'=>$terms]),InvalidArgumentException::class);
check(!$categories->list(4),'Hatalı kategori eşlemeleri kısmen kaydedilmemeli.');
$category=$categories->save(4,$new);
$db->run("INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,quantity,updated) VALUES (4,?,'Kart','SKU-1','','',7,?)",[$rootKey,$when]);
$categories->assign(4,['productKey'=>$rootKey,'categoryId'=>$category['id'],'version'=>0]);
$mapping=fn()=>array_column($templates->preview(4,$rootKey,array_fill(0,6,'')),'categoryId','id');
check(!in_array('pazarama',array_column($templates->visibleChannels(4,$templates->preview(4,$rootKey,array_fill(0,6,''))),'id'),true),'Product previews must omit hidden providers.');
check(!in_array('pazarama',array_column($templates->list(4,$category['id']),'id'),true),'Templates must omit hidden providers.');
check($mapping()['n11']==='00055'&&$categories->list(4)[0]['terms']===$new['terms'],'Kategori kodu yalnız ilgili kart ve kanalda metin olarak önerilmeli.');
$db->run("DELETE FROM records WHERE company_id=4 AND kind='integration_n11'");
check($mapping()['n11']===''&&!isset($categories->list(4)[0]['terms']),'Bağlantı kesilince kayıtlı kod görünmemeli veya önerilmemeli.');
rejected(fn()=>$categories->save(4,[...$category,...$new]),InvalidArgumentException::class);
$db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES (4,'integration_n11','{}',?)",[$when]);
$categories->save(4,[...$category,'name'=>'Ürün','terms'=>['channels'=>['n11'=>['categoryId'=>'']]]]);
check($mapping()['n11']==='','Kullanıcı eşlemeyi kaldırabilmeli.');
echo "Kategori ağacı, kart ataması, alt kategori filtresi, mağaza sınırı ve stok koruması geçti.\n";

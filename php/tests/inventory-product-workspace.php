<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,InventorySchema,InventoryCatalog,InventoryProgress,InventoryProductWorkspace,InventoryRead,CustomerPermissionCatalog,HttpError,InventoryVisibility};

$db=new Database(['dsn'=>'sqlite::memory:']);$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));InventorySchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'Vizyona'),(2,'Diğer')");
$db->run("INSERT INTO users VALUES(1,'admin@example.test','Yetkili','x','admin',NULL),(2,'client@example.test','Müşteri','x','client',1),(3,'other@example.test','Diğer','x','client',2)");
$db->pdo->exec('CREATE TABLE marketplace_model_access(company_id INTEGER PRIMARY KEY,enabled INTEGER NOT NULL)');
$db->run('INSERT INTO marketplace_model_access VALUES(1,0),(2,1)');
$admin=['id'=>1,'role'=>'admin'];$client=['id'=>2,'role'=>'client','company_id'=>1];$other=['id'=>3,'role'=>'client','company_id'=>2];$checks=0;
function verify(bool $ok,string $label):void{global $checks;if(!$ok)throw new RuntimeException($label);$checks++;}
function rejects(callable $run):void{try{$run();}catch(HttpError|DomainException|InvalidArgumentException|OutOfBoundsException){verify(true,'İzinsiz veya geçersiz ürün reddedildi.');return;}throw new RuntimeException('İşlem reddedilmedi.');}
function profile(array $grants):void{global $db;$db->run('UPDATE company_profiles SET payload=? WHERE company_id=1',[json_encode(['workspacePolicy'=>['pages'=>['inventory'=>'shown'],'inventory'=>['mode'=>'horoz'],'defaults'=>['inventory'=>$grants]]],JSON_THROW_ON_ERROR)]);}
foreach([1,2] as $company){$db->run('INSERT INTO company_profiles(company_id,payload) VALUES(?,?)',[$company,json_encode(['workspacePolicy'=>['inventory'=>['mode'=>'horoz']]])]);(new InventoryProgress($db))->ensure($company,'hepsiburada');}
$source=['id'=>'remote-1','sku'=>'SAME-SKU','title'=>'Tam ürün adı','quantity'=>7,'saleActive'=>true,'offerPriceCents'=>123456];
$catalog=new InventoryCatalog($db);$key=$catalog->ingest(1,'Hepsiburada',$source);$otherKey=$catalog->ingest(2,'Hepsiburada',[...$source,'title'=>'Diğer mağaza ürünü']);
$catalog->ingest(1,'n11',[...$source,'id'=>'remote-2','quantity'=>7]);
$db->run('UPDATE inventory_catalog_jobs SET last_success=?',[gmdate('c')]);
$workspace=new InventoryProductWorkspace($db);$all=array_fill_keys(CustomerPermissionCatalog::pages()['inventory']['actions'],true);profile($all);
$before=serialize([$db->all('SELECT * FROM company_profiles'),$db->all('SELECT * FROM marketplace_model_access'),$db->all('SELECT * FROM inventory_products'),$db->all('SELECT * FROM inventory_commands')]);
$data=$workspace->read(1,$key,$admin);$listing=(new InventoryRead($db))->listing(1,'',0,'all')['items'][0];
verify($data['item']['key']===$listing['key']&&$data['item']['quantity']===$listing['quantity'],'Ürün kartı mevcut stok hesabını kullanır.');
verify(count($data['item']['marketplaceStocks'])===2,'Aynı SKU tek kartta iki pazaryerini gösterir.');
verify($data['settings']['mode']==='horoz'&&!$data['marketplaceEditing'],'Vizyona modeli ve kapalı gönderim korunur.');
verify($workspace->read(2,$otherKey,$admin)['marketplaceEditing'],'Açık mağazanın yönetici fiyat/stok işleyişi korunur.');
rejects(fn()=>$workspace->read(1,$key,$client));
verify($before===serialize([$db->all('SELECT * FROM company_profiles'),$db->all('SELECT * FROM marketplace_model_access'),$db->all('SELECT * FROM inventory_products'),$db->all('SELECT * FROM inventory_commands')]),'Okuma hiçbir ayarı, ürünü, yetkiyi veya kuyruğu değiştirmez.');
rejects(fn()=>$workspace->read(1,$key,$other));rejects(fn()=>$workspace->read(1,'bad',$admin));rejects(fn()=>$workspace->read(1,str_repeat('f',64),$admin));
$rights=array_fill_keys(array_keys($all),false);$rights['view']=true;profile($rights);rejects(fn()=>$workspace->read(1,$key,$client));
$rights['viewMarketplaceStocks']=true;profile($rights);rejects(fn()=>$workspace->read(1,$key,$client));
profile($all);(new InventoryVisibility($db))->change(1,['products'=>[['productKey'=>$key,'version'=>$listing['version']]],'action'=>'remove'],1);
verify($workspace->read(1,$key,$admin)['item']['removed']&&!$workspace->read(1,$key,$admin)['marketplaceEditing'],'Kaldırılan ürün yönetici için salt okunur.');
rejects(fn()=>$workspace->read(1,$key,$client));
function forbidInventoryAction(callable $operation):void{
    try{$operation();}catch(HttpError $error){verify($error->getCode()===403,'İşlem veri doğrulamasından önce engellenmeli.');return;}
    throw new RuntimeException('Yetki kontrolü başarısız.');
}
$db->run("UPDATE companies SET name='TERZİOĞLU SHOP' WHERE id=2");
$profile=['storeAccessTemplate'=>true,'workspacePolicy'=>['pages'=>['inventory'=>'shown'],'inventory'=>['mode'=>'horoz'],'defaults'=>['inventory'=>$all]]];
$db->run('UPDATE company_profiles SET payload=? WHERE company_id=2',[json_encode($profile,JSON_THROW_ON_ERROR)]);
verify($workspace->read(2,$otherKey,$other)['marketplaceEditing'],'Kendi mağazasında tam yetkili hesap ürün işlemlerine erişebilir.');
forbidInventoryAction(fn()=>$workspace->read(2,$otherKey,$client));
forbidInventoryAction(fn()=>(new Omnigo\InventoryContentRoutes($db))->handle('warehouse-reference',2,'GET',$other));
forbidInventoryAction(fn()=>(new Omnigo\InventoryContentRoutes($db))->handle('channel-templates',2,'PUT',$other));
$profile['workspacePolicy']['users'][3]['inventory']=[...$all,'editStock'=>false];
$db->run('UPDATE company_profiles SET payload=? WHERE company_id=2',[json_encode($profile,JSON_THROW_ON_ERROR)]);
forbidInventoryAction(fn()=>$workspace->read(2,$otherKey,$other));
forbidInventoryAction(fn()=>(new Omnigo\InventoryImageRoutes($db))->handle(2,'DELETE',$other));
forbidInventoryAction(fn()=>(new Omnigo\InventoryProductStock($db))->save(2,[],$other));
echo "Ürün kartı: $checks kontrol geçti.\n";

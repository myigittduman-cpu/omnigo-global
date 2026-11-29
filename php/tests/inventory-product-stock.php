<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,InventorySchema,InventorySettings,InventoryCatalog,InventoryProgress,InventoryProductWorkspace,InventoryProductStock,InventoryVisibility,MarketplaceStockSchema,MarketplacePriceQueue,HttpError};
$db=new Database(['dsn'=>'sqlite::memory:']);$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));InventorySchema::install($db);MarketplaceStockSchema::installAccess($db);MarketplaceStockSchema::install($db);(new MarketplacePriceQueue($db))->install();
$db->run("INSERT INTO companies VALUES(1,'VİZYONA'),(2,'İkinci'),(3,'Üçüncü'),(4,'Dördüncü')");
$db->run("INSERT INTO users VALUES(1,'admin@example.test','Yetkili','x','admin',NULL),(2,'client@example.test','Müşteri','x','client',1)");
$checks=0;function verify(bool $ok,string $label):void{global $checks;if(!$ok)throw new RuntimeException($label);$checks++;}
function rejects(callable $run,?int $code=null):void{try{$run();}catch(HttpError|DomainException|InvalidArgumentException|OutOfBoundsException $error){if($code!==null&&$error->getCode()!==$code)throw $error;verify(true,'Geçersiz veya yetkisiz işlem reddedildi.');return;}throw new RuntimeException('İşlem reddedilmedi.');}
$admin=['id'=>1,'role'=>'admin'];$client=['id'=>2,'role'=>'client','company_id'=>1];$keys=[];$catalog=new InventoryCatalog($db);
foreach([1=>'horoz',2=>'both',3=>'store',4=>'marketplace'] as $company=>$mode){
 $db->run('INSERT INTO company_profiles(company_id,payload) VALUES(?,?)',[$company,json_encode(['workspacePolicy'=>['pages'=>['inventory'=>'shown'],'inventory'=>['mode'=>$mode],'defaults'=>['inventory'=>['view'=>true,'editStock'=>true,'recordStoreSale'=>true]]]])]);
 (new InventoryProgress($db))->ensure($company,'hepsiburada');(new InventorySettings($db))->ensureJob($company);$db->run('INSERT INTO marketplace_model_access VALUES(?,0)',[$company]);
 $keys[$company]=$catalog->ingest($company,'Hepsiburada',['id'=>'remote-1','sku'=>'SAME-SKU','title'=>'Tam test ürünü','quantity'=>7,'saleActive'=>true,'offerPriceCents'=>123456]);
}
$onlyFirst=$catalog->ingest(1,'Hepsiburada',['id'=>'only-first','sku'=>'ONLY-FIRST','title'=>'Tek mağaza ürünü','quantity'=>3,'saleActive'=>true]);
$db->run('UPDATE inventory_catalog_jobs SET last_success=?',[gmdate('c')]);
$protected=fn()=>serialize([$db->all('SELECT * FROM company_profiles'),$db->all('SELECT * FROM marketplace_model_access'),$db->all('SELECT * FROM inventory_listings'),$db->all('SELECT * FROM marketplace_stock_requests'),$db->all('SELECT * FROM marketplace_price_jobs'),$db->all('SELECT * FROM inventory_purchase_prices')]);$before=$protected();
$workspace=new InventoryProductWorkspace($db);$stock=new InventoryProductStock($db);$item=$workspace->read(1,$keys[1],$admin)['item'];
$request=['productKey'=>$keys[1],'requestId'=>'product-stock-first-01','version'=>$item['version'],'sourceVersion'=>$item['sourceVersion'],'mode'=>'set','amount'=>11];
rejects(fn()=>$stock->save(1,$request,$client),403);rejects(fn()=>$stock->status(1,$request['requestId'],$client),403);
$saved=$stock->save(1,$request,$admin);verify($saved['state']==='done'&&$saved['stock']['quantity']===11,'Ortak sayım mevcut komutla tamamlanır.');
$reopened=(new InventoryProductWorkspace($db))->read(1,$keys[1],$admin);verify($reopened['item']['quantity']===11&&$reopened['item']['version']===$item['version']+1,'Yeniden okumada miktar ve sürüm korunur.');
verify(!$reopened['marketplaceEditing']&&$reopened['settings']['mode']==='horoz','Vizyona modeli ve kapalı gönderim korunur.');
verify($stock->save(1,$request,$admin)['state']==='done'&&count($db->all('SELECT * FROM inventory_ledger'))===1,'Aynı komut tekrar sayım veya hareket oluşturmaz.');
verify($stock->status(1,$request['requestId'],$admin)['stock']['quantity']===11,'Komut sonucu ayrı okumada doğrulanır.');
rejects(fn()=>$stock->save(1,[...$request,'amount'=>12],$admin));
rejects(fn()=>$stock->save(1,[...$request,'requestId'=>'product-stock-stale-01','amount'=>12],$admin));
verify($stock->save(1,[...$request,'requestId'=>'product-stock-bad-source','version'=>$saved['stock']['version'],'sourceVersion'=>str_repeat('f',64)],$admin)['state']==='failed','Eski kaynak sürümü kalıcı komutta reddedilir.');
rejects(fn()=>$stock->save(1,[...$request,'requestId'=>'product-stock-sale-01','mode'=>'store_sale'],$admin));
rejects(fn()=>$stock->save(2,[...$request,'requestId'=>'product-stock-other-01','productKey'=>$onlyFirst],$admin));
foreach([2,3] as $company){$row=$workspace->read($company,$keys[$company],$admin)['item'];$result=$stock->save($company,['productKey'=>$keys[$company],'requestId'=>'product-stock-initialize-'.$company,'version'=>$row['version'],'mode'=>'initialize','amount'=>4],$admin);verify($result['state']==='done'&&$result['stock']['storeQuantity']===4,'Ayrı mağaza stoğunda başlangıç kaydı korunur.');}
$row=$workspace->read(4,$keys[4],$admin)['item'];rejects(fn()=>$stock->save(4,['productKey'=>$keys[4],'requestId'=>'product-stock-source-only','version'=>$row['version'],'mode'=>'set','amount'=>4],$admin));
foreach(['set','initialize','add','subtract','invalid'] as $mode){rejects(fn()=>InventoryProductStock::requireSaleCommand(['mode'=>$mode],$client),403);rejects(fn()=>InventoryProductStock::requireSaleCommand(['mode'=>$mode],$admin),409);}
foreach(['store_sale','store_return'] as $mode){InventoryProductStock::requireSaleCommand(['mode'=>$mode],$client);verify(true,'Eski satış ve iade yolu korunur.');}
verify($before===$protected(),'Kaynak stok, fiyat, bağlantı modeli, kayıtlı yetkiler ve pazaryeri gönderim kuyrukları değişmez.');
$row=$workspace->read(1,$keys[1],$admin)['item'];(new InventoryVisibility($db))->change(1,['products'=>[['productKey'=>$keys[1],'version'=>$row['version']]],'action'=>'remove'],1);
rejects(fn()=>$stock->save(1,[...$request,'requestId'=>'product-stock-removed-01','version'=>$row['version'],'sourceVersion'=>$row['sourceVersion']],$admin));
echo "Ürün kartı stok düzenleme: $checks kontrol geçti.\n";

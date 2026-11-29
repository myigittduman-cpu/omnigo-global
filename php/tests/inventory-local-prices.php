<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,InventorySchema,InventoryCatalog,InventoryProgress,InventoryLocalPrices,InventoryProductWorkspace,InventoryVisibility,InventoryRead,HttpError};
$db=new Database(['dsn'=>'sqlite::memory:']);$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));InventorySchema::install($db);\Omnigo\MarketplaceStockSchema::install($db);(new \Omnigo\MarketplacePriceQueue($db))->install();
$db->run("INSERT INTO companies VALUES(1,'Bir'),(2,'İki')");
$db->run("INSERT INTO users VALUES(1,'admin@example.test','Yetkili','x','admin',NULL),(2,'client@example.test','Müşteri','x','client',1)");
foreach([1,2] as $company){$db->run('INSERT INTO company_profiles(company_id,payload) VALUES(?,?)',[$company,json_encode(['workspacePolicy'=>['inventory'=>['mode'=>'horoz']]])]);(new InventoryProgress($db))->ensure($company,'hepsiburada');}
$checks=0;function verify(bool $ok,string $label):void{global $checks;if(!$ok)throw new RuntimeException($label);$checks++;}
function rejects(callable $run):void{try{$run();}catch(HttpError|DomainException|InvalidArgumentException|OutOfBoundsException){verify(true,'Geçersiz veya yetkisiz işlem reddedildi.');return;}throw new RuntimeException('İşlem reddedilmedi.');}
$catalog=new InventoryCatalog($db);$source=['id'=>'remote-1','sku'=>'SAME-1','title'=>'Tam ürün adı','quantity'=>7,'saleActive'=>true,'offerPriceCents'=>123456];
$key=$catalog->ingest(1,'Hepsiburada',$source);$catalog->ingest(1,'n11',[...$source,'id'=>'remote-2']);$catalog->ingest(2,'Hepsiburada',$source);
$onlyFirst=$catalog->ingest(1,'Hepsiburada',[...$source,'id'=>'first-only','sku'=>'ONLY-FIRST']);
$admin=['id'=>1,'role'=>'admin'];$client=['id'=>2,'role'=>'client','company_id'=>1];$service=new InventoryLocalPrices($db);
$protected=fn()=>serialize([$db->all('SELECT * FROM company_profiles'),$db->all('SELECT * FROM inventory_listings'),$db->all('SELECT * FROM inventory_products'),$db->all('SELECT * FROM inventory_purchase_prices'),$db->all('SELECT * FROM inventory_commands'),$db->all('SELECT * FROM marketplace_stock_requests'),$db->all('SELECT * FROM marketplace_price_jobs')]);$before=$protected();verify(in_array('inventory_local_prices',\Omnigo\BackupSchemaExtension::TABLES,true),'Yerel fiyatlar yedek kapsamındadır.');
$request=['productKey'=>$key,'provider'=>'Hepsiburada','amountCents'=>987654,'version'=>0,'requestId'=>'local-price-test-001'];
rejects(fn()=>$service->save(1,$request,$client));
$saved=$service->save(1,$request,$admin);verify($saved['version']===1&&$saved['amountCents']===987654,'Yerel fiyat kuruş ve sürümle saklanır.');
verify($service->save(1,$request,$admin)['replayed'],'Tekrar aynı istek mükerrer kayıt oluşturmaz.');
verify(count($db->all('SELECT * FROM audit'))===1,'Tek kayıt tek denetim izi üretir.');
rejects(fn()=>$service->save(1,[...$request,'amountCents'=>1],$admin));
rejects(fn()=>$service->save(1,[...$request,'requestId'=>'local-stale-test-001'],$admin));
verify($service->read(2,$key)===[],'Aynı stok kodu diğer mağazaya fiyat taşımaz.');
verify(!isset($service->read(1,$key)['n11']),'Aynı üründe pazaryeri fiyatları ayrı saklanır.');
rejects(fn()=>$service->save(2,[...$request,'productKey'=>$onlyFirst,'requestId'=>'local-tenant-test-01'],$admin));
rejects(fn()=>$service->save(1,[...$request,'provider'=>'Trendyol','requestId'=>'local-provider-test-01'],$admin));
foreach([['amountCents'=>-1],['amountCents'=>0.1],['amountCents'=>100000000001],['provider'=>'bad'],['productKey'=>'bad'],['version'=>-1],['requestId'=>'bad']] as $bad)rejects(fn()=>$service->save(1,[...$request,...$bad],$admin));
$zero=$service->save(1,[...$request,'amountCents'=>0,'version'=>1,'requestId'=>'local-zero-test-001'],$admin);verify($zero['version']===2&&$service->read(1,$key)['Hepsiburada']['amountCents']===0,'Sıfır fiyat boş fiyatla karışmaz.');
$clear=$service->save(1,[...$request,'amountCents'=>null,'version'=>2,'requestId'=>'local-clear-test-001'],$admin);verify($clear['version']===3&&$service->read(1,$key)['Hepsiburada']['amountCents']===null,'Temizleme eski sürümün tekrar yazılmasını engeller.');
$empty=$service->save(1,[...$request,'provider'=>'n11','amountCents'=>null,'requestId'=>'local-empty-test-001'],$admin);verify(!$empty['changed']&&$empty['version']===0,'Boş fiyat kaydı fiyat üretmez.');
verify($protected()===$before,'Katalog, kaynak satış fiyatı, alış maliyeti, stok, yetkiler ve işlem kuyruğu değişmez.');
$listing=(new InventoryRead($db))->listing(1,'',0,'all')['items'];$row=array_values(array_filter($listing,fn($row)=>$row['key']===$key))[0];
(new InventoryVisibility($db))->change(1,['products'=>[['productKey'=>$key,'version'=>$row['version']]],'action'=>'remove'],1);
rejects(fn()=>$service->save(1,[...$request,'version'=>3,'requestId'=>'local-removed-test-01'],$admin));
echo "Omnigo ürün bazlı fiyat: $checks kontrol geçti.\n";

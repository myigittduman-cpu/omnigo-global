<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,InventorySchema,InventoryProgress,InventoryCatalog,StorefrontSite,StorefrontDesign,StorefrontPilot,StorefrontCatalog,HttpError};
function verify(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);}
function denied(callable $run,int $status):void{try{$run();}catch(HttpError $e){verify($e->getCode()===$status,'Beklenen hata '.$status.', gelen '.$e->getCode());return;}throw new RuntimeException('İşlem reddedilmeliydi.');}
$db=new Database(['dsn'=>'sqlite::memory:']);$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));InventorySchema::install($db);\Omnigo\StorefrontSchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'VİZYONA'),(2,'TERZİOĞLU SHOP'),(4,'FIESTA ANKASTRE')");
$db->run("INSERT INTO users VALUES(1,'admin@example.test','Yetkili','x','admin',NULL),(2,'client@example.test','Müşteri','x','client',2)");
foreach([1,2,4] as $id){$db->run('INSERT INTO company_profiles(company_id,payload) VALUES(?,?)',[$id,json_encode(['workspacePolicy'=>['inventory'=>['mode'=>'horoz']]])]);(new InventoryProgress($db))->ensure($id,'hepsiburada');}
$catalog=new InventoryCatalog($db);$key=$catalog->ingest(2,'Hepsiburada',['id'=>'one','sku'=>'PILOT-001','title'=>'Örnek batarya','quantity'=>5,'saleActive'=>true]);
$foreign=$catalog->ingest(1,'Hepsiburada',['id'=>'foreign','sku'=>'FOREIGN','title'=>'Diğer mağaza','quantity'=>7,'saleActive'=>true]);
$admin=['id'=>1,'role'=>'admin'];$client=['id'=>2,'role'=>'client','company_id'=>2];$service=new StorefrontSite($db);
$protected=fn()=>serialize([$db->all('SELECT * FROM company_profiles ORDER BY company_id'),$db->all('SELECT * FROM inventory_products ORDER BY company_id,product_key'),$db->all('SELECT * FROM inventory_commands'),$db->all('SELECT * FROM inventory_catalog_jobs ORDER BY company_id,provider'),$db->all('SELECT * FROM records ORDER BY id')]);$before=$protected();
verify(StorefrontPilot::available($db,2)&&!StorefrontPilot::available($db,1)&&!StorefrontPilot::available($db,4),'Yalnız Terzioğlu');
$db->run("UPDATE companies SET name='Terzioğlu Shop' WHERE id=2");verify(StorefrontPilot::available($db,2),'Türkçe büyük/küçük harfler');$db->run("UPDATE companies SET name='TERZİOĞLU SHOP' WHERE id=2");
$db->run("INSERT INTO companies VALUES(9,'Terzioğlu Shop')");verify(!StorefrontPilot::available($db,2)&&!StorefrontPilot::available($db,9),'Belirsiz mağaza adıyla pilot genişlemez');$db->run('DELETE FROM companies WHERE id=9');
denied(fn()=>$service->read($client,2),403);denied(fn()=>$service->read($admin,1),404);denied(fn()=>$service->read($admin,4),404);
$initial=$service->read($admin,2);verify($initial['version']===0&&$initial['salesEnabled']===false,'İlk okuma yazma yapmaz ve satış kapalı');
verify(!$db->one('SELECT company_id FROM storefront_sites'),'Okuma taslak oluşturmaz');
$site=StorefrontDesign::defaults('Terzioğlu Shop');$site['products']=[['key'=>$key,'priceCents'=>123456]];$site['salesEnabled']=true;
$saved=$service->save($admin,2,['version'=>0,'site'=>$site]);verify($saved['version']===1&&!$saved['salesEnabled']&&!isset($saved['site']['salesEnabled']),'Bilinmeyen alanlar satış açamaz');
verify($service->read($admin,2)['site']===$saved['site'],'Pencere tekrar açıldığında taslak korunur');
verify($saved['products'][0]['sku']==='PILOT-001'&&$saved['products'][0]['priceCents']===123456,'Stok kartı ve site fiyatı');
denied(fn()=>$service->save($admin,2,['version'=>0,'site'=>$site]),409);
$bad=$site;$bad['products'][0]['key']=$foreign;denied(fn()=>$service->save($admin,2,['version'=>1,'site'=>$bad]),409);
foreach([['theme'=>'<script>'],['sections'=>[(object)['x'=>'products']]],['products'=>[['key'=>$key,'priceCents'=>1.25]]],['products'=>array_fill(0,101,['key'=>$key,'priceCents'=>1])]] as $change)denied(fn()=>StorefrontDesign::validate([...$site,...$change]),400);
$input=['version'=>1,'requestId'=>str_repeat('a',32),'lines'=>[['key'=>$key,'quantity'=>2,'unitPriceCents'=>1]]];
$order=$service->order($admin,2,$input);verify($order['totalCents']===246912&&!$order['paymentCollected']&&!$order['stockChanged'],'Tutar sunucuda hesaplanır; ödeme ve stok yok');
$again=$service->order($admin,2,$input);verify($again['id']===$order['id']&&$again['replayed'],'Yanıt kaybında tekrar aynı deneme döner');
$changed=$input;$changed['lines'][0]['quantity']=3;denied(fn()=>$service->order($admin,2,$changed),409);
denied(fn()=>$service->order($client,2,$input),403);
$unknown=[...$input,'requestId'=>str_repeat('b',32),'lines'=>[['key'=>$foreign,'quantity'=>1]]];denied(fn()=>$service->order($admin,2,$unknown),400);
denied(fn()=>$service->order($admin,2,[...$input,'requestId'=>str_repeat('c',32),'version'=>0]),409);
verify(count($service->read($admin,2)['orders'])===1,'Yalnız bir deneme kaydı');
verify($before===$protected(),'Mağazalar, stoklar, aktarım ve bağlantı ayarları korunur');
$list=(new StorefrontCatalog($db))->listing(2,'PILOT-001');verify(count($list['items'])===1&&!isset($list['items'][0]['purchasePriceCents']),'Katalog seçili mağazada ve yalnız gerekli alanlarda');
$db->run('DELETE FROM inventory_listings WHERE company_id=2');$db->run('DELETE FROM inventory_products WHERE company_id=2');
verify($service->read($admin,2)['products'][0]['available']===false,'Ürün silinirse taslak düzenlenebilir kalır');
denied(fn()=>$service->order($admin,2,[...$input,'requestId'=>str_repeat('d',32)]),400);
$site['products']=[];verify($service->save($admin,2,['version'=>1,'site'=>$site])['version']===2,'Kullanılamayan ürün taslaktan çıkarılır');
echo "E-ticaret pilotu: mağaza ve rol yalıtımı, taslak, sürüm, fiyat, idempotent deneme ve değişmeyen stoklar geçti.\n";

<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,WebsiteSchema,WebsiteModel,BackupArchive,DeliveryCipher,WebsiteOrders};
function websiteDatabase():Database{$db=new Database(['dsn'=>'sqlite::memory:']);$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));WebsiteSchema::install($db);return $db;}
$db=websiteDatabase();$db->run("INSERT INTO companies VALUES(2,'Örnek müşteri')");$site=WebsiteModel::blank();$site['brand']='Özel marka';$site['heroTitle']='Bağımsız site';$json=json_encode($site,JSON_THROW_ON_ERROR);$key=str_repeat('a',32);
$db->run('INSERT INTO website_projects(project_key,company_id,payload,published_payload,published_version,domain_token,created,updated) VALUES(?,?,?,?,?,?,?,?)',[$key,2,$json,$json,1,str_repeat('c',48),gmdate('c'),gmdate('c')]);
$db->run('INSERT INTO website_media VALUES(?,?,?,?)',[$key,str_repeat('b',64),'{}',gmdate('c')]);
$product=str_repeat('b',64);
$site['catalog']=[['key'=>$product,'title'=>'Örnek ürün','sku'=>'S1','priceCents'=>125000]];
$site['shop']['paymentMethods']=['bankTransfer'=>true,'cashOnDelivery'=>true];
$site['checkout']=['enabled'=>true,'accountName'=>'Örnek mağaza','iban'=>'TR330006100519786457841326','terms'=>'Deneme sipariş koşulları.'];
$db->run('UPDATE website_projects SET published_payload=? WHERE project_key=?',[json_encode($site),$key]);
$cipher=DeliveryCipher::withKey(random_bytes(32));$orders=new WebsiteOrders($db,$cipher);
$input=['version'=>1,'requestId'=>str_repeat('d',32),'method'=>'bankTransfer','accepted'=>true,
    'lines'=>[['key'=>$product,'quantity'=>2,'priceCents'=>1]],
    'buyer'=>['name'=>'Deneme Müşteri','phone'=>'05331112233','email'=>'ornek@example.test','city'=>'Ankara','district'=>'Çankaya','address'=>'Deneme Sokak 1']];
$transfer=$orders->place($key,$input);
if($transfer['totalCents']!==250000||$transfer['status']!=='awaiting_transfer'||$transfer['transfer']['iban']!==$site['checkout']['iban']||isset($transfer['buyer']))throw new RuntimeException('Havale onay kaydı yanlış.');
if($orders->place($key,$input)!==$transfer||count($orders->listing($key,0)['items'])!==1)throw new RuntimeException('Tekrar gönderim aynı siparişi döndürmedi.');
$cod=$orders->place($key,[...$input,'method'=>'cashOnDelivery','requestId'=>str_repeat('e',32)]);
if($cod['status']!=='due_on_delivery'||isset($cod['transfer']))throw new RuntimeException('Kapıda ödeme yanlış.');
if(str_contains($db->one('SELECT payload FROM website_orders WHERE order_key=?',[$cod['key']])['payload'],'Deneme'))throw new RuntimeException('Teslimat bilgisi açık kaydedildi.');
$report=(array)$orders->report($key)['statuses'];
if($report!==['awaiting_transfer'=>['count'=>1,'totalCents'=>250000],'due_on_delivery'=>['count'=>1,'totalCents'=>250000]])throw new RuntimeException('Site raporunda sipariş toplamları yanlış.');
if((array)$orders->report(str_repeat('f',32))['statuses']!==[])throw new RuntimeException('Başka sitenin siparişleri rapora karıştı.');
$secret=random_bytes(32);$archive=BackupArchive::create($db,$secret);$copy=websiteDatabase();BackupArchive::restore($copy,$archive,$secret);
foreach(WebsiteSchema::TABLES as $table)if($db->all('SELECT * FROM '.$table)!==$copy->all('SELECT * FROM '.$table))throw new RuntimeException('Site yedekten eksik döndü.');
$restored=(new WebsiteOrders($copy,$cipher))->detail(2,$key,$cod['key']);
if($restored['buyer']!==$input['buyer'])throw new RuntimeException('Şifreli sipariş yedekten eksik döndü.');
echo "Bağımsız taslak, yayın sürümü ve görseller şifreli yedekten aynı döndü.\n";

Omnigo\InventorySchema::install($db);
putenv('OMNIGO_WEBSITE_STOCK_PROJECTS='.$key);
$db->run('INSERT INTO company_profiles(company_id,payload) VALUES(?,?)',[2,'{"workspacePolicy":{"inventory":{"mode":"horoz"}}}']);
$card=str_repeat('9',64);
$db->run("INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,updated) VALUES(2,?,'Örnek ürün','S1','','',?)",[$card,gmdate('c')]);
$db->run('INSERT INTO inventory_shared_stock(company_id,product_key,adjustment,manual_quantity) VALUES(2,?,0,5)',[$card]);
$quantity=static fn()=>Omnigo\InventorySharedStock::calculate([], (new Omnigo\InventorySharedStock($db))->forKeys(2,[$card])[$card])['verifiedTotalQuantity'];
$request=[...$input,'requestId'=>str_repeat('1',32)];
$reservation=$orders->place($key,$request);
if($quantity()!==3||$orders->place($key,$request)!==$reservation||$quantity()!==3)throw new RuntimeException('Rezervasyon bir defa yapılmalı.');
try{
    $orders->place($key,[...$request,'requestId'=>str_repeat('2',32),'lines'=>[['key'=>$product,'quantity'=>4]]]);
    throw new RuntimeException('Yetersiz stokla sipariş alınmamalı.');
}catch(Omnigo\HttpError $e){if($e->getCode()!==409)throw $e;}
if($quantity()!==3||count($orders->listing($key,0)['items'])!==3)throw new RuntimeException('Başarısız işlem kalıcı olmamalı.');
$actor=['id'=>1];
$db->run("INSERT INTO users(id,email,name,password,role,company_id) VALUES(1,'yonetici@example.test','Test yöneticisi','test','admin',2)");
$orders->update(2,$key,$reservation['key'],'cancelled',$actor);
$orders->update(2,$key,$reservation['key'],'cancelled',$actor);
if($quantity()!==5)throw new RuntimeException('İptal stoğu bir defa geri almalı.');
$returned=$orders->place($key,[...$input,'requestId'=>str_repeat('3',32)]);
$orders->update(2,$key,$returned['key'],'paid',$actor);
if($quantity()!==3)throw new RuntimeException('Tahsilat ikinci bir stok düşümü yapmamalı.');
$orders->update(2,$key,$returned['key'],'returned',$actor);
$orders->update(2,$key,$returned['key'],'returned',$actor);
if($quantity()!==5||$orders->detail(2,$key,$returned['key'])['status']!=='returned')throw new RuntimeException('İade stoğu bir defa geri almalı.');
$orders->update(2,$key,$cod['key'],'cancelled',$actor);
if($quantity()!==5||count($db->all('SELECT event_key FROM inventory_ledger'))!==4)throw new RuntimeException('Rezervasyonsuz eski sipariş stok oluşturmamalı.');
echo "Web siparişi ve iptal/iade hareketleri aynı Stok Kartında doğrulandı.\n";

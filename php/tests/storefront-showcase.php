<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,StorefrontDesign,StorefrontShopDesign,StorefrontSite,StorefrontMedia,StorefrontSchema,InventorySchema,InventoryProgress,InventoryCatalog,HttpError};
function check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
function denied(callable $run,int $code=400):void{try{$run();}catch(HttpError $e){check($e->getCode()===$code,$e->getMessage());return;}throw new RuntimeException('Geçersiz taslak kabul edildi.');}
$db=new Database(['dsn'=>'sqlite::memory:']);$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));InventorySchema::install($db);StorefrontSchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'VİZYONA'),(2,'TERZİOĞLU SHOP'),(4,'FIESTA ANKASTRE')");
$db->run("INSERT INTO users VALUES(1,'admin@example.test','Yönetici','x','admin',NULL)");
foreach([1,2,4] as $id){$db->run('INSERT INTO company_profiles(company_id,payload) VALUES(?,?)',[$id,json_encode(['untouched'=>'Entegra','permissions'=>['custom'=>true]])]);(new InventoryProgress($db))->ensure($id,'hepsiburada');}
$catalog=new InventoryCatalog($db);$key=$catalog->ingest(2,'Hepsiburada',['id'=>'one','sku'=>'PILOT-001','title'=>'Örnek batarya','quantity'=>5,'saleActive'=>true]);
$protected=fn()=>serialize([$db->all('SELECT * FROM company_profiles'),$db->all('SELECT * FROM inventory_products'),$db->all('SELECT * FROM inventory_listings')]);$before=$protected();
$s=StorefrontDesign::defaults('Terzioğlu Shop');$s['products']=[['key'=>$key,'priceCents'=>899900,'imageKey'=>null]];
$shop=StorefrontShopDesign::defaults();$shop['layout']='showcase';$shop['headingStyle']='editorial';
$shop['categories']=[['id'=>'mutfak','label'=>'Mutfak'],['id'=>'batarya','label'=>'Bataryalar','parentId'=>'mutfak']];
$shop['brands']=[['id'=>'ornek','name'=>'Örnek marka','description'=>'Tanıtım']];
$shop['pages']=[['id'=>'showroom','title'=>'Showroom','kind'=>'showroom','body'=>'Birinci satır\nİkinci satır']];
$shop['products']=[['key'=>$key,'categoryId'=>'batarya','brandId'=>'ornek','description'=>'Örnek ürün','specifications'=>'Renk: Krom','featured'=>true,'compareAtCents'=>999900]];
$shop['campaigns']=[['id'=>'kampanya','title'=>'Yeni koleksiyon','targetKind'=>'category','targetId'=>'batarya']];
$shop['looks']=[['id'=>'mutfak-sahne','title'=>'Görselden alışveriş','points'=>[['productKey'=>$key,'x'=>32.456,'y'=>60]]]];
$shop['contact']=['email'=>'info@example.test','phone'=>'000','mapUrl'=>'https://example.test/map'];
$shop['footer']=['links'=>[['id'=>'social','label'=>'Sosyal medya','url'=>'https://example.test/']]];
$shop['seo']=['title'=>'Örnek site','description'=>'Koleksiyon'];$s['shop']=$shop;
$service=new StorefrontSite($db);$admin=['id'=>1,'role'=>'admin'];$saved=$service->save($admin,2,['version'=>0,'site'=>$s]);
check($saved['site']['shop']['looks'][0]['points'][0]['x']===32.46,'Noktalar tutarlı kaydedilir');
check($service->read($admin,2)['site']===$saved['site'],'Vitrin sayfaları yeniden açıldığında korunur');
check($before===$protected(),'Bağlantılar, yetkiler ve stok kartları değişmedi');
foreach([1,4] as $company)denied(fn()=>$service->save($admin,$company,['version'=>0,'site'=>$s]),404);
denied(fn()=>$service->save(['id'=>2,'role'=>'client','company_id'=>2],2,['version'=>1,'site'=>$s]),403);
foreach([
 ['categories', [['id'=>'a','parentId'=>'b'],['id'=>'b','parentId'=>'a']]],
 ['categories', [['id'=>'a'],['id'=>'b','parentId'=>'a'],['id'=>'c','parentId'=>'b']]],
 ['categories', [['id'=>'a'],['id'=>'a']]],
 ['products', [['key'=>$key,'categoryId'=>'foreign']]],
 ['products', [['key'=>'foreign']]],
 ['campaigns', [['id'=>'c','targetKind'=>'page','targetId'=>'foreign']]],
 ['looks', [['id'=>'a','points'=>[['productKey'=>$key,'x'=>101,'y'=>10]]]]],
 ['pages', array_fill(0,17,['id'=>'a'])],
 ['contact', ['mapUrl'=>'javascript:alert(1)']],
 ['contact', ['mapUrl'=>'https://user:password@example.test/']],
 ['contact', ['email'=>'bad']],
 ['footer', ['links'=>[['id'=>'a','url'=>'http://example.test/']]]],
 ['features', ['search'=>'true']],
] as [$field,$value]){$bad=$shop;$bad[$field]=$value;denied(fn()=>StorefrontShopDesign::validate($bad,$s['products']));}
$legacy=$s;unset($legacy['shop']);check(StorefrontDesign::validate($legacy)['shop']['layout']==='classic','Eski taslaklar aynı düzende kalır');
$atom=fn($type,$bytes='')=>pack('N',strlen($bytes)+8).$type.$bytes;
$video=$atom('ftyp','isom'.pack('N',0).'isom').$atom('moov').$atom('mdat','sample');
$media=new StorefrontMedia($db);$asset=$media->upload($admin,2,['kind'=>'video','bytes'=>base64_encode($video)]);
check($asset['kind']==='video','Video türü korunur');
$s=$saved['site'];$s['shop']['heroVideoKey']=$asset['key'];$saved=$service->save($admin,2,['version'=>1,'site'=>$s]);
check(isset($saved['media'][$asset['key']]),'Kaydedilmiş videonun özel adresi döner');
$bad=$s;$bad['images']['banner']=$asset['key'];denied(fn()=>$service->save($admin,2,['version'=>2,'site'=>$bad]));
denied(fn()=>StorefrontMedia::prepareVideo('invalid'),415);denied(fn()=>StorefrontMedia::prepareVideo(substr($video,0,-1)),415);
denied(fn()=>StorefrontMedia::prepareVideo(str_repeat('a',2097153)),413);
check($before===$protected(),'Vitrin ve video işlemleri mevcut mağaza ayarlarına yazmadı');
echo "Vitrin: kalıcılık, alt kategori/marka/sayfa bağları, hatalı bağlantılar, video, kota ve mağaza/rol sınırları geçti.\n";

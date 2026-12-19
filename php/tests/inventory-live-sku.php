<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{Database,InventoryBarcodeIdentity,InventoryCatalog,InventoryLiveSkuIdentity,InventoryManual,InventoryMetadataWriter,InventoryOrderProduct,InventoryRead,InventorySchema,InventorySettings,InventorySkuMigration};

function check(bool $passed,string $message):void
{
    if(!$passed)throw new RuntimeException($message);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'Canlı mağaza'),(2,'Yeni mağaza'),(3,'Farklı model')");
$policy=['inventory'=>['mode'=>'horoz'],'pages'=>['inventory'=>'all_roles']];
foreach([1,2] as $company)$db->run('INSERT INTO company_profiles(company_id,payload) VALUES(?,?)',[$company,json_encode(['workspacePolicy'=>$policy],JSON_THROW_ON_ERROR)]);
InventoryBarcodeIdentity::enable($db,1,[]);
$catalog=new InventoryCatalog($db);
$make=fn(string $id,string $sku,string $barcode='',int $quantity=8)=>[
    'id'=>$id,'sku'=>$sku,'title'=>'Örnek '.$id,'barcode'=>$barcode,'quantity'=>$quantity,'saleActive'=>true,
];
$a=$make('a','SKU-A','4006381333931');
$b=$make('b','sku-a','5901234123457',3);
$c=$make('c','SKU-B','5901234123457',2);
$d=$make('d','SKU-C');
$main=$catalog->ingest(1,'n11',$a);
$duplicate=$catalog->ingest(1,'Trendyol',$b);
check($main===$duplicate,'Yeni aktarım aynı SKU için ürün adını ve barkodu dikkate almaz.');
$duplicate=hash('sha256','legacy-barcoded-SKU-A');
$db->run('INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,updated) VALUES(1,?,?,?,?,?,?)',
    [$duplicate,'Eski kaynak ürünü','sku-a',$b['barcode'],'',gmdate('c')]);
$db->run('UPDATE inventory_listings SET product_key=? WHERE company_id=1 AND provider=? AND remote_id=?',
    [$duplicate,'Trendyol','b']);
// Older barcode-based intake could put SKU-B on the same historical card.
$catalog->ingest(1,'Trendyol',$c);
$obsolete=InventoryLiveSkuIdentity::skuKey('SKU-B');
$db->run('UPDATE inventory_listings SET product_key=? WHERE company_id=1 AND provider=? AND remote_id=?',
    [$duplicate,'Trendyol','c']);
$db->run('DELETE FROM inventory_products WHERE company_id=1 AND product_key=?',[$obsolete]);
$catalog->ingest(1,'Hepsiburada',[...$d,'sourceCatalogId'=>'HBCV3']);
// A legacy variant listing stored its barcode as the SKU without seller evidence.
$legacyVariant=$make('100:4006381333931','','4006381333931');
$catalog->ingest(1,'PTT AVM',$legacyVariant);
$db->run("UPDATE inventory_listings SET sku=?,evidence='{}' WHERE company_id=1 AND provider=? AND remote_id=?",
    ['4006381333931','PTT AVM',$legacyVariant['id']]);
$catalog->ingest(1,'n11',$make('missing',''));
$other=$catalog->ingest(3,'n11',$a);
$catalog->ingest(3,'n11',$c);
$db->run('INSERT INTO inventory_shared_stock(company_id,product_key,adjustment,manual_quantity) VALUES(1,?,-2,NULL)',[$main]);
$db->run('INSERT INTO inventory_purchase_prices(company_id,product_key,amount_cents,actor_id,updated) VALUES(1,?,25000,1,?)',[$main,gmdate('c')]);
$db->run("INSERT INTO inventory_balances VALUES(1,'Trendyol',?,?, 'OLD-1',1,?,1,0,0,1,1000,?,?)",
    [str_repeat('a',64),$duplicate,str_repeat('b',64),gmdate('c'),gmdate('c')]);
$snapshot=fn()=>array_map(fn($table)=>$db->all('SELECT * FROM '.$table),['inventory_balances','inventory_shared_stock','inventory_purchase_prices','inventory_ledger','inventory_pending_lines']);
$before=$snapshot();

$migration=new InventorySkuMigration($db);
$preview=$migration->run(1,preview:true,backup:fn()=>throw new RuntimeException('Önizleme yedek yazdı.'));
check($preview['stockCodes']===3&&$preview['pending']===2&&InventoryBarcodeIdentity::load($db,1)!==null,'Önizleme bekleyen kodları saymalı ve yazmamalı.');
$result=$migration->run(1,backup:fn($data)=>check(count($data['listings'])===6,'Geçişten önce kaynaklar yedeklenmeli.'));
check($result['applied']&&$before===$snapshot(),'Mevcut stok, sipariş ve fiyat geçmişi korunmalı.');
check(!$migration->run(1)['applied']&&InventoryBarcodeIdentity::load($db,1)===null,'Geçiş bir kez çalışmalı.');
$read=new InventoryRead($db);
$items=$read->listing(1,filter:'all');
check($items['total']===3&&$items['skuOnly']&&count($items['pendingSkuListings'])===2,'Canlı tabloda her kod tek satır olmalı.');
check($preview['mergedCards']===1&&$preview['newCards']===1,'Önceki çift kart ile farklı stok kodlu ilan ayrı işlem görmeli.');
$group=array_column($items['items'],null,'key')[$main];
check($group['listedOn']===['n11','Trendyol']&&(int)$group['markets'][0]['gross']===1,'Aynı kodun kaynakları ile geçmiş satışı kartta görünmeli.');
check((new Omnigo\FileCenterProducts($db))->listing(1,0,'SKU-A')['total']===1,'Dosya Merkezi de SKU kartını tek bir kez göstermeli.');
check($main===$catalog->ingest(1,'Trendyol',[...$b,'sku'=>' SKU-a ']),'Harf farkı ve boşluk aynı stok kodunu bölmemeli.');
check($main!==$catalog->ingest(1,'Trendyol',$c),'Aynı barkod farklı stok kodlarını birleştirmemeli.');
check($other===$catalog->ingest(3,'n11',$a)&&$read->listing(3,filter:'all')['total']===2,'Diğer stok modeli ayrı kalmalı.');

$order=new InventoryOrderProduct($db);
$line=['provider'=>'Trendyol','sku'=>'sku-a','title'=>'Başka başlık','lineKey'=>str_repeat('c',64)];
check($order->resolve(1,$line)===$main,'Yeni sipariş stok koduna bağlanmalı.');
check($order->resolve(1,[...$line,'lineKey'=>str_repeat('a',64)])===$duplicate,'İşlenmiş siparişin geçmiş bağlantısı korunmalı.');
$metadata=new InventoryMetadataWriter($db);
$detail=['sku'=>'SKU-C','hbSku'=>'HBCV3','barcode'=>'4006381333931','title'=>'Doğru Hepsiburada başlığı','images'=>[],'brand'=>''];
check(!$metadata->apply(1,[...$detail,'sku'=>'SKU-A'])&&$metadata->apply(1,$detail),'Ürün bilgisi yalnız aynı mağaza kodu ve kaynakla eşleşmeli.');
check($read->listing(1,filter:'all')['total']===3,'Bilgi aktarımı ürünleri yeniden gruplamamalı.');

(new InventorySettings($db))->configure(2,$policy);
$manual=new InventoryManual($db);
$input=['title'=>'Manuel ürün','sku'=>'YENI-1','quantity'=>3,'requestId'=>'request-123456789','connect'=>false];
$manualKey=$manual->create(2,$input,1)['key'];
check($manual->create(2,$input,1)['replayed'],'Manuel ürün tekrar isteği güvenli olmalı.');
check($catalog->ingest(2,'n11',$make('new','yeni-1'))===$manualKey,'Sonradan gelen aynı stok kodu manuel ürüne bağlanmalı.');
check($read->listing(2,filter:'all')['total']===1&&InventoryLiveSkuIdentity::load($db,2)!==null,'Seçilen mağaza aynı stok koduyla devam etmeli.');
$title='Profilo FRTA122J 66 Litre Çelik Ankastre Fırın';
$named=$catalog->ingest(2,'n11',[...$make('oven','FRTA122J','4242006291259'),'title'=>$title]);
check($catalog->ingest(2,'idefix',[...$make('oven-alias','4242006291259','4242006291259'),'title'=>$title])!==$named,'Aynı barkod ve başlık farklı SKU’ları birleştirmez.');
check($catalog->ingest(2,'PTT AVM',[...$make('oven-different-title',' frta122j ','5901234123457'),
    'title'=>'Başka ürün adı'])===$named,'Aynı stok kodu farklı barkod ve başlığa rağmen mevcut karta bağlanır.');
check($catalog->ingest(2,'n11',$make('padded','00045'))!==$catalog->ingest(2,'idefix',$make('plain','45')),
    'Öndeki sıfırlar satıcı stok kodunun parçasıdır.');
$searchResult=$read->listing(2,'FRTA122J',filter:'all');
check($searchResult['total']===2&&array_column($searchResult['items'],null,'key')[$named]['listedOn']===['n11','PTT AVM'],
    'Başlıkla arama farklı SKU’lu kartları bulabilir, her kart kendi pazaryerlerini gösterir.');
$addBalance = function(int $company, string $key, string $number, string $placedAt) use($db): void {
    $db->run('INSERT INTO inventory_balances(company_id,provider,line_key,product_key,order_number,sequence_no,source_hash,
        ordered,cancelled,returned,consumed,placed_at,updated) VALUES(?,?,?,?,?,1,?,1,0,0,1,?,?)',
        [$company,'n11',hash('sha256',$number),$key,$number,hash('sha256',$number),$placedAt,$placedAt]);
};
$addBalance(2,$named,'OLD','2026-11-20T12:00:00+03:00');
$addBalance(2,$named,'00001234','2026-11-20T10:00:00Z');
$addBalance(1,$named,'OTHER-STORE','2026-11-21T12:00:00Z');
$fileResult=(new Omnigo\FileCenterProducts($db))->listing(2,0,'Başka ürün adı');
check($fileResult['items'][0]['latestOrderNumber']==='00001234','Son sipariş gerçek zamana göre ve mağaza kapsamında seçilir, sıfırlar korunur.');
$withoutOrder=(new Omnigo\FileCenterProducts($db))->listing(2,0,'YENI-1');
check($withoutOrder['items'][0]['latestOrderNumber']===null,'Siparişi bulunmayan stok kartında numara üretilmez.');
check($fileResult['total']===1&&$fileResult['items'][0]['key']===$named,'Dosya Merkezi kaynak adından doğru stok kartını bulur.');
$now=time();
$db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(2,'channels',?,?),(2,'integration_n11','{}',?)",
    [json_encode(['name'=>'n11','status'=>'active'],JSON_THROW_ON_ERROR),gmdate('c',$now-7200),gmdate('c',$now-7200)]);
$db->run("INSERT INTO inventory_catalog_jobs(company_id,provider,last_success) VALUES(2,'n11',?)",[gmdate('c',$now-2100)]);
$db->run("INSERT INTO inventory_catalog_progress(company_id,provider,state,started_at) VALUES(2,'n11','running',?)",[$now-900]);
$db->run("INSERT INTO inventory_catalog_verified_passes(company_id,provider,started_at,completed_at) VALUES(2,'n11',?,?)",[$now-3000,$now-2100]);
$db->run("UPDATE inventory_listings SET observed_at=? WHERE company_id=2 AND provider='n11' AND product_key=?",
    [gmdate('c',$now-2800),$named]);
$fileCenter=new Omnigo\FileCenterProducts($db);
$market=$fileCenter->listing(2,0,'Başka ürün adı')['items'][0]['markets']['n11'];
check($market['listed']&&$market['status']==='active','Yeni tarama sürerken son tamamlanan katalog gösterilmeli.');
$catalog->ingest(2,'PTT AVM',$make('only-in-ptt','ONLY-PTT'));
$market=$fileCenter->listing(2,0,'ONLY-PTT')['items'][0]['markets']['n11'];
check(!$market['listed']&&$market['status']==='not_found','Yok işareti tamamlanmış katalogla doğrulanmalı.');
$db->run("DELETE FROM inventory_catalog_verified_passes WHERE company_id=2 AND provider='n11'");
$market=$fileCenter->listing(2,0,'ONLY-PTT')['items'][0]['markets']['n11'];
check(!$market['listed']&&$market['status']==='awaiting','Doğrulanmış katalog yokken yok işareti üretilmemeli.');
$db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(2,'channels',?,?),(2,'integration_pazarama','{}',?)",
    [json_encode(['name'=>'Pazarama','status'=>'active'],JSON_THROW_ON_ERROR),gmdate('c',$now-7200),gmdate('c',$now-7200)]);
$progress=new Omnigo\InventoryProgress($db);
$progress->ensure(2,'pazarama');
$progress->commit(2,$progress->claim(2,'pazarama'),['items'=>[],'next'=>false,'verifiedEmpty'=>true]);
$market=$fileCenter->listing(2,0,'ONLY-PTT')['items'][0]['markets']['Pazarama'];
check(!$market['listed']&&$market['status']==='not_found','Pazarama açıkça sıfır ilan doğruladığında yok işareti üretilmeli.');
check((bool)$db->one("SELECT 1 FROM application_preferences WHERE preference_key='inventory:empty:pazarama:2'"),
    'Boş katalog kanıtı bağlantı kayıtlarından ayrı, mağaza kapsamında kalıcı olmalı.');
$db->run("UPDATE records SET updated=? WHERE company_id=2 AND kind='integration_pazarama'",[gmdate('c',$now+60)]);
$market=$fileCenter->listing(2,0,'ONLY-PTT')['items'][0]['markets']['Pazarama'];
check(!$market['listed']&&$market['status']!=='not_found','Bağlantı değiştiğinde önceki boş katalog kanıtı kullanılmamalı.');
check($catalog->ingest(2,'Trendyol',[...$make('different','FRTA122K','4242006291259'),'title'=>'Profilo FRTA122K Beyaz Ankastre Fırın'])!==$named,'Farklı ürün adı veya varyant ortak barkodla birleşmemeli.');
check($catalog->ingest(2,'Pazarama',[...$make('variant','FRTA122J-V2','5901234123457'),'title'=>$title])!==$named,'Aynı ürün adı, farklı doğrulanmış varyantları birleştirmemeli.');
$db->run("INSERT INTO companies VALUES(4,'Büyük katalog')");
for($i=0;$i<520;$i++){
    $sku='ESKI-'.$i;
    $db->run('INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,updated) VALUES(4,?,?,?,?,?,?)',
        [hash('sha256','legacy-large:'.$i),$sku,$sku,'','',gmdate('c')]);
}
check($migration->run(4)['stockCodes']===520,'Büyük katalog geçişi tüm kodları korur.');
$largeProfile=$db->one('SELECT payload FROM company_profiles WHERE company_id=4')['payload'];
check(strlen($largeProfile)<1024,'Tekil eski SKU’ların tamamı mağaza profiline tekrar yazılmaz.');
check($catalog->ingest(4,'n11',$make('old-large',' eski-519 '))===hash('sha256','legacy-large:519'),
    'Yeni ilan tekil eski karta bağlanır.');
echo "Stok kodu geçişi, tekrar aktarım, geçmiş koruma, katalog, sipariş, ürün bilgisi ve mağaza kapsamı doğrulandı.\n";

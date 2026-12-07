<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{CustomerNotificationPolicy,Database,InventoryCatalog,InventoryOrderCatalogueMatch,InventoryProductState,InventoryProgress,InventoryRead,InventorySchema,NotificationCategory,OperationalNotifications,OrderNotificationSchema};

function check(bool $passed,string $message):void
{
    if(!$passed)throw new RuntimeException($message);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
OrderNotificationSchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'Fiesta'),(2,'Başka mağaza')");
$catalog=new InventoryCatalog($db);
$seed=static function(int $company,string $barcode)use($db,$catalog):string{
    $sku='ENT-HB'.$barcode;
    $old=$catalog->ingest($company,'Hepsiburada',['id'=>'order-sku:'.$sku,'sku'=>$sku,'title'=>'Sipariş ürünü','quantity'=>null]);
    $db->run("INSERT INTO inventory_pending_lines(company_id,provider,line_key,product_key,quantity) VALUES(?,'Hepsiburada',?,?,3)",[$company,$barcode,$old]);
    $db->run("INSERT INTO inventory_balances VALUES(?,'Hepsiburada',?,?,'OLD-1',1,?,3,0,0,3,1000,?,?)",
        [$company,$barcode,$old,str_repeat('a',64),gmdate('c'),gmdate('c')]);
    return $old;
};
$offer=static fn(string $sku,string $barcode,int $stock=12)=>['id'=>$sku,'sku'=>$sku,'title'=>'Örnek '.$sku,'barcode'=>$barcode,'quantity'=>$stock,'saleActive'=>true];

$barcode='8434778026511';
$old=$seed(1,$barcode);
$otherStore=$seed(2,$barcode);
$current=$catalog->ingest(1,'Hepsiburada',$offer('FI-001',$barcode));
$catalog->ingest(1,'idefix',$offer('FI-001',$barcode,0));
$differentCode='5901234123457';
$otherMarketOld=$seed(1,$differentCode);
$otherMarket=$catalog->ingest(1,'idefix',$offer($differentCode,$differentCode,0));
$differentCurrent=$catalog->ingest(1,'Hepsiburada',$offer('FI-005',$differentCode));
$crossMarket='8434778029512';
$stillActive=$seed(1,$crossMarket);
$catalog->ingest(1,'idefix',$offer('ENT-HB'.$crossMarket,$crossMarket));
$catalog->ingest(1,'Hepsiburada',$offer('FI-002',$crossMarket));
$ambiguous='4006381333931';
$seed(1,$ambiguous);
$catalog->ingest(1,'Hepsiburada',$offer('FI-003',$ambiguous));
$catalog->ingest(1,'Hepsiburada',$offer('FI-004',$ambiguous));
$untouched=['inventory_balances','inventory_listings','inventory_pending_lines','inventory_products','inventory_ledger','inventory_purchase_prices','inventory_shared_stock'];
$snapshot=static fn()=>array_map(static fn($table)=>$db->all("SELECT * FROM $table"),$untouched);
$before=$snapshot();

$match=new InventoryOrderCatalogueMatch($db);
check(count($match->reconcile(1,preview:true))===1,'Sadece kesin eşleşme önizlenmeli.');
check($before===$snapshot()&&!$db->one('SELECT id FROM order_notifications'),'Önizleme yazmamalı.');
$db->transaction(fn()=>InventoryProgress::recordVerifiedPass($db,1,'hepsiburada',time()-2,time()));
check($before===$snapshot(),'Eşleştirme sipariş, ilan, stok, fiyat veya hareket satırlarına dokunmamalı.');
$read=new InventoryRead($db);
check($read->productDetail(1,$old)['items'][0]['key']===$current,'Eski bağlantı yeni kartı açmalı.');
check($read->productPage(1,'ENT-HB'.$barcode,filter:'all')['total']===0,'Eski kart ayrı satır olmamalı.');
$state=new InventoryProductState($db);
check(!in_array($old,array_column($state->pending(1),'key'),true),'Eşleşen kayıt bekleyenlerden çıkmalı.');
check(empty($state->forKeys(1,[$current])[$current]['reservedQuantity']),'Geçmiş sipariş adeti güncel kartın bekleyen rezervine eklenmemeli.');
check($read->productDetail(1,$otherMarket)['items'][0]['key']===$otherMarket,'Başka pazaryerinin farklı stok kodu aynı kalmalı.');
check($read->productDetail(1,$otherMarketOld)['items'][0]['key']===$otherMarketOld,'Kodlar farklıyken sipariş kartı ayrı kalmalı.');
check($read->productDetail(1,$stillActive)['items'][0]['key']===$stillActive,'Başka pazaryerinde gerçek ilan olduğunda eski kod kaldırılmamalı.');
check($read->productDetail(2,$otherStore)['items'][0]['key']===$otherStore,'Başka mağazaya işlem uygulanmamalı.');
check($match->reconcile(1)===[],'Yeniden denemede aynı eşleşme kaydedilmemeli.');
$events=$db->all('SELECT * FROM order_notifications');
check(count($events)===1,'Yöneticiye eşleşme başına bir bildirim gönderilmeli.');
$event=$events[0];
$details=(new OperationalNotifications($db))->detail(1,(int)$event['id']);
check($details['view']==='inventory'&&str_contains($details['message'],'FI-001'),'Stok bildirimi güncel kodu göstermeli.');
check(NotificationCategory::forEvent('operation',$details)==='stocks','Bildirim Stok kategorisinde gösterilmeli.');
check((new CustomerNotificationPolicy($db,['id'=>1,'role'=>'admin'],1))->permits($event),'Yönetici bildirimi görmeli.');
check(!(new CustomerNotificationPolicy($db,['id'=>2,'role'=>'client','company_id'=>1],1))->permits($event),'Mağaza kullanıcısı yönetici bildirimini görmemeli.');
$display=$match->relatedStocks(1,['product_key'=>$differentCurrent,'barcode'=>$differentCode]);
check(count($display)===1&&$display[0]['provider']==='idefix'&&$display[0]['sku']===$differentCode,'Farklı İdefix kodu güncel kartta bilgi amaçlı gösterilmeli.');
check((new Omnigo\InventorySourceStock($db))->forKeys(1,[$differentCurrent])[$differentCurrent][0]['quantity']===12,'Farklı pazaryerinin adedi kartın temel stoklarına eklenmemeli.');
$fix=$offer('FI-005',$differentCode,0);
$db->run("UPDATE inventory_listings SET observed_at=? WHERE company_id=1 AND provider='idefix' AND sku=?",
    [gmdate('c',time()-300),$differentCode]);
$catalog->ingest(1,'idefix',[...$fix,'id'=>'new-'.$differentCode]);
InventoryProgress::recordVerifiedPass($db,1,'idefix',time()-10,time());
check((bool)$db->one("SELECT 1 FROM inventory_listings WHERE company_id=1 AND provider='idefix' AND sku=?",[$differentCode]),
    'Eski uzak ilan geçmişte korunmalı.');
$db->transaction(fn()=>InventoryProgress::recordVerifiedPass($db,1,'hepsiburada',time()-3,time()));
check($read->productDetail(1,$otherMarketOld)['items'][0]['sku']==='FI-005','İkinci pazaryerindeki kod eşitlenince sonraki kontrol eski sipariş kaydını kaldırmalı.');
check((int)$db->one('SELECT COUNT(*) n FROM order_notifications')['n']===2,'Sonradan doğrulanan eşleşme de tek bildirim üretmeli.');
echo "Sipariş kartı eşleştirme kontrolleri başarılı.\n";

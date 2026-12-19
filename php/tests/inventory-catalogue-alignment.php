<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,InventoryCatalogueAlignment,InventoryCatalog,InventoryCatalogPage,InventoryLiveSkuIdentity,InventoryProgress,InventoryRead,InventorySchema,MarketplaceListingTransfers};

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
MarketplaceListingTransfers::install($db);
$db->run("INSERT INTO companies VALUES(1,'Fiesta'),(2,'Başka mağaza')");
$catalog=new InventoryCatalog($db);
$offer=static fn($id,$sku,$quantity,$title='Orijinal ürün modeli 113340000')=>[
    'id'=>$id,'sku'=>$sku,'quantity'=>$quantity,'title'=>$title,'barcode'=>'8434778029512','saleActive'=>true,
];
$main=$catalog->ingest(1,'Hepsiburada',$offer('hb-1','FA113340000',4));
$alternate=$catalog->ingest(1,'idefix',$offer('if-1','8434778029512',0));
$catalog->ingest(2,'idefix',$offer('if-1','8434778029512',7));
foreach(['hepsiburada','idefix'] as $code)InventoryProgress::recordVerifiedPass($db,1,$code,time()-60,time());
$alignment=new InventoryCatalogueAlignment($db);
$assert=static function(bool $passed,string $why):void{if(!$passed)throw new RuntimeException($why);};
$read=new InventoryRead($db);
$assert($alignment->run(1)['mergedCards']===1&&$read->productPage(1,filter:'all')['total']===2,'Önizleme kartları değiştirmemeli.');
$db->run("UPDATE inventory_listings SET evidence=REPLACE(evidence,'8434778029512','4006381333931') WHERE company_id=1 AND provider='idefix'");
$assert($alignment->run(1)['mergedCards']===0,'Kaynak barkodu çelişiyorsa kartlar birleştirilmemeli.');
$catalog->ingest(1,'idefix',$offer('if-1','8434778029512',0));
$saved=null;
$result=$alignment->run(1,static function(array $snapshot)use(&$saved){$saved=$snapshot;});
$assert($result['mergedCards']===1&&$saved['members'][$alternate]===$main,'Geri dönüş kaydı kaynak ve hedefi içermeli.');
$assert($read->productPage(1,filter:'all')['total']===1&&$read->productPage(1,filter:'all',provider:'idefix')['total']===1,'Tek kart iki pazaryerinden bulunmalı.');
$assert($read->productDetail(1,$alternate)['items'][0]['key']===$main,'Eski kart adresi ortak kartı açmalı.');
$assert($read->productDetail(2,$alternate)['items'][0]['key']===$alternate,'Başka mağaza etkilenmemeli.');
$assert($catalog->ingest(1,'idefix',$offer('if-1','8434778029512',2))===$main,'Sonraki aktarım ayrı kart açmamalı.');
$stocks=array_column($read->productDetail(1,$main)['items'][0]['marketplaceStocks'],'quantity','provider');
$assert($stocks===['Hepsiburada'=>4,'idefix'=>2],'Her kanalın miktarı kendi ilanından gelmeli.');
$noBarcode=$offer('if-1','8434778029512',2);
unset($noBarcode['barcode']);
$assert($catalog->ingest(1,'idefix',$noBarcode)===$main&&$catalog->ingest(1,'idefix',$noBarcode)===$main,
    'Aynı doğrulanmış ilan kimliği sonraki okumada barkod dönmediğinde bölünmemeli.');
$assert(InventoryLiveSkuIdentity::load($db,1)->resolveOrder(['sku'=>'8434778029512','provider'=>'idefix'])===$main,'Yeni sipariş kanal kodundan ortak karta bağlanmalı.');
$assert($alignment->run(1)['mergedCards']===0,'Tekrar çalıştırma aynı kartı değiştirmemeli.');

$gtin='8434778040067';
$canonicalOffer=['id'=>'hb-kettle','sku'=>'FA111810004','barcode'=>$gtin,
    'title'=>'Teka Ttm 24 Mssı Çay Makinesi Inox','quantity'=>97];
$idefixOffer=['id'=>$gtin,'sku'=>$gtin,'barcode'=>$gtin,
    'title'=>'TEKA TTM 24 MSSI ÇAY MAKİNESİ','quantity'=>95];
$canonical=$catalog->ingest(1,'Hepsiburada',$canonicalOffer);
$alternate=$catalog->ingest(1,'idefix',$idefixOffer);
foreach(['hepsiburada','idefix','n11'] as $provider)InventoryProgress::recordVerifiedPass($db,1,$provider,time()-60,time());
$assert($alignment->run(1)['idefixGtinMatches']===1,
    'Unambiguous literal idefix GTIN matches despite different marketplace titles.');
$db->pdo->beginTransaction();
$catalog->ingest(1,'n11',[...$canonicalOffer,'id'=>'conflicting-kettle','sku'=>'FA-COMPETING']);
$assert($alignment->run(1)['mergedCards']===0,'A second stock card with the same GTIN makes the match ambiguous.');
$db->pdo->rollBack();
$db->pdo->beginTransaction();
$catalog->ingest(1,'idefix',[...$canonicalOffer,'id'=>'competing-idefix-kettle']);
$assert($alignment->run(1)['mergedCards']===0,'An existing idefix offer on the target card blocks the alternate.');
$db->pdo->rollBack();
$db->run('UPDATE inventory_products SET quantity=2 WHERE company_id=1 AND product_key=?',[$alternate]);
$assert($alignment->run(1)['mergedCards']===0,'The source card with a local quantity must not merge.');
$db->run('UPDATE inventory_products SET quantity=NULL WHERE company_id=1 AND product_key=?',[$alternate]);
$db->run("UPDATE inventory_listings SET observed_at=? WHERE company_id=1 AND provider='Hepsiburada' AND product_key=?",
    [gmdate('Y-m-d\TH:i:s\Z',time()-2000),$canonical]);
$assert($alignment->run(1)['mergedCards']===0,'A stale matching GTIN is not live proof.');
$catalog->observe(1,'Hepsiburada',$canonicalOffer);
$result=$alignment->run(1,static function(array $snapshot){});
$assert($result['idefixGtinMatches']===1&&$result['idefixModelMatches']===0,'An exact barcode match is distinct from a model match.');
$assert($read->productDetail(1,$alternate)['items'][0]['key']===$canonical,'The old stock card still resolves after alignment.');
$catalog->observe(1,'idefix',[...$idefixOffer,'quantity'=>94]);
$linked=$db->one("SELECT product_key,sku,source_quantity FROM inventory_listings WHERE company_id=1 AND provider='idefix' AND remote_id=?",[$gtin]);
$assert($linked['product_key']===$canonical&&$linked['sku']===$gtin&&(int)$linked['source_quantity']===94,
    'A later catalogue pass preserves both the card link and the original seller SKU.');
$assert(InventoryLiveSkuIdentity::load($db,1)->resolveOrder(['sku'=>$gtin,'provider'=>'idefix'])===$canonical,
    'A future order using the original seller SKU reaches the canonical stock card.');

$core=$catalog->ingest(1,'n11',[
    'id'=>'n11-model','sku'=>'MODEL-X-123','barcode'=>'SELLER-BARCODE-123',
    'title'=>'Mutfak fırını model 123 siyah cam','quantity'=>9,
]);
$catalog->ingest(1,'Trendyol',[
    'id'=>'ty-model','sku'=>'MODEL-X-123','barcode'=>'SELLER-BARCODE-123',
    'title'=>'Siyah ankastre fırın model 123','quantity'=>6,
]);
$source=[
    'id'=>'seller-barcode-123','sku'=>'IF-X-123','model'=>'MODEL-X-123','barcode'=>'SELLER-BARCODE-123',
    'title'=>'60 cm siyah fırın model 123','quantity'=>2,
];
$legacyId='LEGACY-IFX-912';
$legacyOffer=[...$source,'id'=>$legacyId,'sku'=>$legacyId,'barcode'=>$legacyId,'model'=>'TEST-EVIYE-912','quantity'=>0];
$legacyCard=$catalog->ingest(1,'idefix',$legacyOffer);
$liveOffer=[...$legacyOffer,'sku'=>'FA-DIFFERENT-CARD','quantity'=>6];
$catalog->observe(1,'idefix',$liveOffer);
$seen=$db->one('SELECT product_key,sku,source_quantity,evidence FROM inventory_listings WHERE company_id=1 AND remote_id=?',[$legacyId]);
$assert($seen['product_key']===$legacyCard&&$seen['sku']===$legacyId&&(int)$seen['source_quantity']===6
    &&json_decode($seen['evidence'],true,32,JSON_THROW_ON_ERROR)['observedSellerSku']==='FA-DIFFERENT-CARD','Same legacy offer refreshes quantity without implying verified cross-channel identity.');
$catalog->observe(1,'idefix',[...$liveOffer,'title'=>'Unverified different product','quantity'=>19]);
$assert((int)$db->one('SELECT source_quantity FROM inventory_listings WHERE company_id=1 AND remote_id=?',[$legacyId])['source_quantity']===6,
    'A different title cannot refresh quantity on the previous card.');
$different=$catalog->ingest(1,'idefix',[...$source,'barcode'=>'UNRELATED-456']);
foreach(['n11','trendyol','idefix'] as $provider)InventoryProgress::recordVerifiedPass($db,1,$provider,time()-60,time());
$assert($alignment->run(1)['idefixModelMatches']===0,'Tek başına idefix model kodu yeterli olmamalı.');
$catalog->ingest(1,'idefix',$source);
$assert($alignment->run(1)['idefixModelMatches']===1,'İki farklı kanalda aynı dahili barkod ve asıl stok kodu doğrulanmalı.');
$result=$alignment->run(1,static function(array $snapshot){});
$assert($result['idefixModelMatches']===1&&$read->productDetail(1,$different)['items'][0]['key']===$core,'Eski stok kartı ortak kartı açmalı.');
$assert($catalog->ingest(1,'idefix',$source)===$core,'Sonraki okumada doğrulanmış kanal kodu korunmalı.');
$assert(InventoryLiveSkuIdentity::load($db,1)->resolveOrder(['sku'=>'IF-X-123','provider'=>'idefix'])===$core,'Yeni sipariş aynı kartı bulmalı.');
try {
    $catalog->ingest(1,'idefix',[...$source,'barcode'=>'UNRELATED-456','quantity'=>99]);
    throw new RuntimeException('Değişmiş barkod kabul edildi.');
} catch(DomainException $error) {
    $stocks=array_column($read->productDetail(1,$core)['items'][0]['marketplaceStocks'],'quantity','provider');
    $assert($stocks['idefix']===2,'Değişmiş kaynak barkodu eski kartın stoğunu güncellememeli.');
}
$teka=[
    'id'=>'teka-number','sku'=>'FA113345678','barcode'=>'8421152163337',
    'title'=>'TEKA Model 113345678 paslanmaz çelik evye', 'quantity'=>8,
];
$catalog->ingest(1,'n11',$teka);
$catalog->ingest(1,'idefix',[...$teka,'sku'=>'8421152163337','model'=>'ANK TEKA 113345678']);
$assert($alignment->run(1)['idefixModelMatches']===0,'Üretici kodu eklenirken tek pazaryeri yeterli olmamalı.');
$catalog->ingest(1,'Trendyol',[...$teka,'title'=>'TEKA Model 113345678 inox tezgah evyesi']);
$assert($alignment->run(1)['idefixModelMatches']===1,'İki pazaryerindeki aynı GTIN ve teyitli ürün adı, TEKA üretici kodunu doğrulamalı.');

$legacyBarcode='8434778031928';
$sellerSku='FA115250000';
$sellerTitle='TEKA CAVE 49.50 B-TQ ONYX BLACK TEZGAH ALTI MUTFAK EVİYESİ';
$oldOffer=['id'=>$legacyBarcode,'sku'=>$legacyBarcode,'barcode'=>$legacyBarcode,
    'title'=>$sellerTitle,'model'=>'ANK TEKA 40013549','quantity'=>5];
$legacy=$catalog->ingest(1,'idefix',$oldOffer);
$foreign=$catalog->ingest(2,'idefix',$oldOffer);
$canonical=$catalog->ingest(1,'Hepsiburada',[...$oldOffer,'id'=>'hb-cave','sku'=>$sellerSku,
    'title'=>'Teka Cave 49.50 B-Tq Onyx Black Eviye','quantity'=>2]);
$db->run('UPDATE inventory_products SET quantity=8 WHERE company_id=1 AND product_key=?',[$legacy]);
$lookup=static fn(int $company)=>$db->one("SELECT product_key,sku,evidence FROM inventory_listings WHERE company_id=? AND provider='idefix' AND remote_id=?",[$company,$legacyBarcode]);
$cards=static fn()=>$db->all('SELECT * FROM inventory_products WHERE company_id=1 AND product_key IN (?,?) ORDER BY product_key',[$legacy,$canonical]);
$beforeCards=$cards();
$raw=['products'=>[['barcode'=>$legacyBarcode,'vendorStockCode'=>$sellerSku,'title'=>$sellerTitle,
    'productMainId'=>'ANK TEKA 40013549','inventoryQuantity'=>2,'confirmedIdefixSellerSku'=>$sellerSku]],
    'confirmedIdefixSellerSkus'=>[$legacyBarcode=>$sellerSku]];
$unconfirmed=InventoryCatalogPage::normalize('idefix',$raw,0)['items'][0];
$assert(!isset($unconfirmed['confirmedIdefixSellerSku']),'Provider payload fields cannot supply independent confirmation.');
$catalog->observe(1,'idefix',$unconfirmed);
$assert($lookup(1)['product_key']===$legacy&&$lookup(1)['sku']===$legacyBarcode,
    'A pool SKU by itself cannot move an existing legacy offer.');
$confirmed=InventoryCatalogPage::normalize('idefix',$raw,0,confirmedIdefixSellerSkus:[$legacyBarcode=>$sellerSku])['items'][0];
$catalog->observe(2,'idefix',$confirmed);
$assert($lookup(2)['product_key']===$foreign&&$lookup(2)['sku']===$legacyBarcode,
    'Independent confirmation does not allow linking to a different company.');

$db->pdo->beginTransaction();
$catalog->ingest(1,'n11',[...$oldOffer,'id'=>'alternate-cave','sku'=>'FA-CAVE-OTHER']);
$catalog->observe(1,'idefix',$confirmed);
$assert($lookup(1)['product_key']===$legacy,'A second canonical card with the same GTIN blocks automatic repair.');
$db->pdo->rollBack();
$db->pdo->beginTransaction();
$catalog->ingest(1,'idefix',[...$oldOffer,'id'=>'competing-cave-variant','sku'=>$sellerSku,'barcode'=>'4006381333931']);
$catalog->observe(1,'idefix',$confirmed);
$assert($lookup(1)['product_key']===$legacy,'A competing fresh idefix offer blocks automatic repair.');
$db->pdo->rollBack();

$catalog->observe(1,'idefix',$confirmed);
$bound=$lookup(1);
$binding=json_decode($bound['evidence'],true,32,JSON_THROW_ON_ERROR)['verifiedOfferCard']??[];
$assert($bound['product_key']===$canonical&&$bound['sku']===$sellerSku&&$binding['sourceBarcode']===$legacyBarcode
    &&$cards()===$beforeCards,'The verified seller offer moves to the existing canonical card without editing either card.');
$catalog->observe(1,'idefix',$unconfirmed);
$assert($catalog->ingestReplay(1,'idefix',$unconfirmed)===$canonical&&$lookup(1)['product_key']===$canonical
    &&InventoryLiveSkuIdentity::load($db,1)->resolveOrder(['sku'=>$sellerSku,'provider'=>'idefix'])===$canonical,
    'The exact seller offer remains anchored on the canonical card after later catalogue and order intake.');
echo "Pazaryeri katalog eşleştirmesi doğrulandı.\n";

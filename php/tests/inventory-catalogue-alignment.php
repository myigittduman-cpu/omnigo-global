<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,InventoryCatalogueAlignment,InventoryCatalog,InventoryLiveSkuIdentity,InventoryProgress,InventoryRead,InventorySchema,MarketplaceListingTransfers};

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
echo "Pazaryeri katalog eşleştirmesi doğrulandı.\n";

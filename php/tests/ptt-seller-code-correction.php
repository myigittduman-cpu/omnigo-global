<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,InventoryCatalog,InventoryCatalogPage,InventorySchema,MarketplaceProviderWrites};

$db=new Database(['dsn'=>'sqlite::memory:']);
$schema=file_get_contents(__DIR__.'/schema.sqlite.sql');
if($schema===false)throw new RuntimeException('Missing test schema');
$db->pdo->exec($schema);
InventorySchema::install($db);
$db->run("INSERT INTO companies VALUES (4,'FIESTA ANKASTRE')");
$catalog=new InventoryCatalog($db);
$provider='PTT AVM';
$ean='4006381333931';
$normalize=static fn(array $row):array=>InventoryCatalogPage::normalize('pttavm',[$row],0)['items'][0];
$initial=['urunId'=>'81','urunKodu'=>'sink-34','urunAdi'=>'Sink 71','barkod'=>'sink-34','ean'=>$ean,
    'aktif'=>true,'miktar'=>1,'kdVli'=>142.95];
$fresh=$normalize([...$initial,'urunKodu'=>'SINK','barkod'=>'SINK']);
$catalog->observe(4,$provider,$normalize($initial));
$catalog->observe(4,$provider,$normalize([...$initial,'urunId'=>'82','aktif'=>false,'miktar'=>0]));
$lookup=static fn(string $id):array=>$db->one("SELECT * FROM inventory_listings WHERE company_id=4 AND provider='PTT AVM' AND remote_id=?",[$id]);
$before=$lookup('81');
$sibling=$lookup('82');
$target=$catalog->ingest(4,'n11',['id'=>'other','title'=>'Sink','sku'=>'SINK','barcode'=>$ean,'quantity'=>1]);
if($target===$before['product_key'])throw new RuntimeException('Expected separate cards');
$db->run('DELETE FROM inventory_change_events WHERE company_id=4');
$reject=static function(array $item)use($catalog,$provider,$lookup,$before,$db){
    $catalog->observe(4,$provider,$item);
    if($lookup('81')!==$before||!$db->one("SELECT 1 FROM inventory_change_events WHERE state='catalog_review'"))
        throw new RuntimeException('Unverified correction accepted');
};
foreach([['title'=>'Another sink'],['stockBarcode'=>'ALT'],['stockHasVariants'=>true],['pttEan'=>''],
    ['saleActive'=>false],['barcode'=>'5901234123457']] as $patch)$reject([...$fresh,...$patch]);
$catalog->observe(4,$provider,[...$fresh,'id'=>'83']);
$reject($fresh);
$db->run("DELETE FROM inventory_listings WHERE company_id=4 AND remote_id='83'");
$db->run("DELETE FROM inventory_change_events WHERE state='listing_stock'");
$catalog->observe(4,$provider,$fresh);
$catalog->observe(4,$provider,$fresh);
if($lookup('81')['product_key']!==$target||$lookup('81')['sku']!=='SINK'||$lookup('82')!==$sibling
    ||MarketplaceProviderWrites::pttBarcode($db,4,'SINK','81')!=='SINK'
    ||$db->one("SELECT 1 FROM inventory_change_events WHERE state IN ('catalog_review','listing_stock')"))
    throw new RuntimeException('Correction, sibling isolation or stock safety failed');
echo "PTT seller code correction passed.\n";

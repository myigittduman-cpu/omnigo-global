<?php
declare(strict_types=1);

use Omnigo\{Database,InventoryCatalog,InventoryCatalogPage,InventorySchema,MarketplaceProviderWrites};

require dirname(__DIR__).'/bootstrap.php';

$db=new Database(['dsn'=>'sqlite::memory:']);
$schema=file_get_contents(__DIR__.'/schema.sqlite.sql');
if($schema===false)throw new RuntimeException('Could not load SQLite schema.');
$db->pdo->exec($schema);
InventorySchema::install($db);
$db->run("INSERT INTO companies VALUES (1,'Vizyona'),(2,'Other')");
$catalog=new InventoryCatalog($db);
$provider='PTT AVM';
$sku='TEST-SK-84';
$ean='4006381333931';
$otherEan='5901234123457';
$legacy=['urunId'=>'81','urunKodu'=>$sku,'urunAdi'=>'Test mixer 84','barkod'=>$sku,'ean'=>$sku,
    'aktif'=>false,'miktar'=>0,'kdVli'=>100.00];
$fresh=[...$legacy,'ean'=>$ean,'aktif'=>true,'miktar'=>20,'kdVli'=>142.95];
$normalize=static fn(array $row):array=>InventoryCatalogPage::normalize('pttavm',[$row],0)['items'][0];
$lookup=static fn(int $company=1,string $id='81'):array=>$db->one(
    'SELECT * FROM inventory_listings WHERE company_id=? AND provider=? AND remote_id=?',
    [$company,$provider,$id])??throw new RuntimeException('Expected seller listing was not found.');
$open=static fn():bool=>(bool)$db->one("SELECT 1 FROM inventory_change_events WHERE company_id=1 AND state='catalog_review'");
$facts=static fn(array $row):array=>json_decode($row['evidence'],true,64,JSON_THROW_ON_ERROR);

foreach([1,2] as $company)$catalog->observe($company,$provider,$normalize($legacy));
$before=$lookup();
$untouched=$lookup(2);
$old=$facts($before);
if($old['pttEan']!==$sku||$old['stockBarcode']!==$sku||$old['sourceBarcode']!==$sku||$old['barcode']!=='')
    throw new RuntimeException('The fixture must start with a non-GTIN seller code in all three fields.');

// A rejected observation must not replace the last trusted identifiers, quantity or price.
$reject=static function(array $item,array $expected,string $scenario)use($catalog,$provider,$lookup,$open):void{
    $catalog->observe(1,$provider,$item);
    if($lookup()!==$expected||!$open())throw new RuntimeException('Expected protected listing and an open review for '.$scenario);
};
foreach([
    'changed title'=>['urunAdi'=>'Different model'],
    'changed seller SKU'=>['urunKodu'=>'TEST-SK-85'],
    'changed write barcode'=>['barkod'=>'TEST-OTHER'],
    'different seller reference'=>['ean'=>'TEST-OTHER'],
    'invalid EAN checksum'=>['ean'=>'4006381333932'],
    'conflicting EAN and GTIN'=>['gtin'=>$otherEan],
] as $scenario=>$changes)$reject($normalize([...$fresh,...$changes]),$before,$scenario);
$reject([...$normalize($fresh),'stockHasVariants'=>true],$before,'variant marker on the same listing');

$catalog->observe(1,$provider,$normalize($fresh));
$after=$lookup();
$current=$facts($after);
if($open()||$after['product_key']!==$before['product_key']||$after['listing_key']!==$before['listing_key']
    ||$after['sku']!==$sku||$current['pttEan']!==$ean||$current['barcode']!==$ean||$current['sourceBarcode']!==$ean
    ||$current['stockBarcode']!==$sku||MarketplaceProviderWrites::pttBarcode($db,1,$sku,'81')!==$sku
    ||$current['identityVerified']!==true||$current['saleActive']!==1||(int)$after['source_quantity']!==20
    ||$current['offerPriceCents']!==14295||$lookup(2)!==$untouched)
    throw new RuntimeException('Expected same-card EAN upgrade, refreshed seller offer and resolved review in one store only.');

$reject($normalize([...$fresh,'ean'=>$otherEan,'miktar'=>21,'kdVli'=>200]),$after,'replacement of a verified EAN');
$catalog->observe(1,$provider,$normalize([...$fresh,'miktar'=>9,'kdVli'=>149.50]));
$refreshed=$lookup();
if($open()||(int)$refreshed['source_quantity']!==9||$facts($refreshed)['offerPriceCents']!==14950)
    throw new RuntimeException('A later trusted observation must refresh the offer and resolve the review.');

// A true variant has its own listing ID and must never inherit the parent EAN or replace its offer.
$variant=$normalize([...$fresh,'variantListesi'=>[['variantBarkod'=>'BLUE','miktar'=>3]]]);
$catalog->observe(1,$provider,$variant);
$child=$lookup(1,'81:BLUE');
if($lookup()!==$refreshed||empty($facts($child)['stockHasVariants'])||isset($facts($child)['pttEan'])
    ||(int)$child['source_quantity']!==3||$lookup(2)!==$untouched)
    throw new RuntimeException('Variant data was mixed with the parent offer or another seller.');

echo "PTT seller placeholder checks passed.\n";

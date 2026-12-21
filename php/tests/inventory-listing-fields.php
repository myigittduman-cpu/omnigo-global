<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{Database,InventoryCatalog,InventoryCatalogPage,InventorySchema,MarketplaceCatalogChanges};

function checkFields(array $actual,array $expected,string $message):void
{
    ksort($actual);
    ksort($expected);
    if($actual!==$expected)throw new RuntimeException($message.' '.json_encode($actual,JSON_THROW_ON_ERROR));
}

$ptt=static fn(array $extra):array=>InventoryCatalogPage::normalize('pttavm',[[
    'urunId'=>71,'urunAdi'=>'Ürün 71','urunKodu'=>'SKU-71','miktar'=>3,'kdVli'=>128.15,'aktif'=>true,
    'barkod'=>'4006381333931',...$extra,
]],0)['items'][0];
$idefix=static fn(array $extra):array=>InventoryCatalogPage::normalize('idefix',['products'=>[[
    'barcode'=>'4006381333931','title'=>'Ürün 71','vendorStockCode'=>'SKU-71','inventoryQuantity'=>3,
    ...$extra,
]]],0)['items'][0];
$pazarama=static fn(array $extra):array=>InventoryCatalogPage::normalize('pazarama',['success'=>true,'data'=>[[
    'code'=>'4006381333931','displayName'=>'Ürün 71','stockCode'=>'SKU-71','stockCount'=>3,...$extra,
]]],0)['items'][0];
$trendyol=static fn(array $parent,array $variant):array=>InventoryCatalogPage::normalize('trendyol',[
    'page'=>0,'totalPages'=>1,'totalElements'=>1,'size'=>100,'content'=>[[
        'title'=>'Ürün 71',...$parent,'variants'=>[[
            'barcode'=>'4006381333931','stockCode'=>'SKU-71','stock'=>['quantity'=>3],...$variant,
        ]],
    ]],
],0)['items'][0];

$category='12345678-abcd-1111-2222-000000001234';
$item=$ptt(['yeniKategoriId'=>'2984','altKategoriId'=>0,'anaKategoriId'=>0,'kdvOran'=>20,'desi'=>26]);
$expected=['categoryId'=>'2984','vatRate'=>20,'desi'=>26];
checkFields($item['listingFields'],$expected,'PTT alt kategori ve paket desisi');
checkFields($ptt(['desi'=>'2,25'])['listingFields'],['desi'=>2.25],'PTT kesirli paket desisi');
checkFields($idefix(['categoryId'=>23,'deliveryDuration'=>0,'vatRate'=>'0.00','desi'=>3.5,'originCountryId'=>1,'originCountryName'=>''])['listingFields'],
    ['categoryId'=>'23','preparingDay'=>0,'vatRate'=>0,'desi'=>3.5],'İdefix sıfır günlük hazırlık');
checkFields($pazarama(['CategoryId'=>strtoupper($category),'Desi'=>'7.0','VatRate'=>10])['listingFields'],
    ['categoryId'=>$category,'desi'=>7,'vatRate'=>10],'Pazarama tam sayı desi');
checkFields($trendyol(['countryOfOrigin'=>'es','categoryId'=>36],['vatRate'=>20,'origin'=>'ES'])['listingFields'],
    ['categoryId'=>'36','origin'=>'ES','vatRate'=>20],'Trendyol ana ürün ve varyant ortak bilgisi');
checkFields($trendyol(['origin'=>'ES','categoryId'=>36],['origin'=>'DE','categoryId'=>37,'vatRate'=>1])['listingFields'],
    ['vatRate'=>1],'Çelişen varyant kökeni veya kategorisi');
$origin=['attributeId'=>1192,'attributeName'=>'Menşei','attributeValueId'=>10617344,'attributeValue'=>'TR'];
$feature=['attributeId'=>14,'attributeName'=>'Materyal','attributeValueId'=>740,'attributeValue'=>'Çelik'];
checkFields($trendyol(['categoryId'=>36,'attributes'=>[$feature,$origin]],['attributes'=>[]])['listingFields'],
    ['categoryId'=>'36','origin'=>'TR','attributeIds'=>[['name'=>'14','value'=>'740']]],'Aynı kategorinin özellikleri ayrı tutulmalı');
checkFields($trendyol(['categoryId'=>36,'attributes'=>[$feature]],['attributes'=>[[...$feature,'attributeValueId'=>8]]])['listingFields'],
    ['categoryId'=>'36'],'Çelişen özellikler seçilmemeli');
checkFields($trendyol(['attributes'=>[$origin]],['attributes'=>[]])['listingFields'],
    ['origin'=>'TR'],'Trendyol menşesi boş varyant özelliklerinden etkilenmemeli');

foreach([
    $ptt(['kdvOran'=>8,'desi'=>0,'subcategoryName'=>'Mutfak','kategoriId'=>'00','heightCm'=>20,'weight'=>15]),
    $ptt(['altKategoriId'=>-4,'desi'=>0.009,'dispatchCountry'=>'DE','vatRate'=>false]),
    $ptt(['yeniKategoriId'=>['2984'],'altKategoriId'=>12,'anaKategoriId'=>1,'desi'=>false,'kdvOran'=>[20]]),
    $ptt(['desi'=>1,'kategoriId'=>5,'variantListesi'=>[['variantBarkod'=>'4006381333931','miktar'=>1]]]),
    $idefix(['deliveryDuration'=>31,'deliveryType'=>'regular','categoryName'=>'Mutfak','countryOfOrigin'=>'ZZ']),
    $idefix(['deliveryDuration'=>0.5,'categoryId'=>'1e4','vatRate'=>2]),
    $pazarama(['Desi'=>7.5,'CategoryId'=>'00000000-0000-0000-0000-000000000000']),
    $pazarama(['desi'=>2,'Desi'=>3,'VatRate'=>10,'vatRate'=>20]),
    $trendyol(['countryOfOrigin'=>'TR','origin'=>'ES'],['skuCountry'=>'ES','vatRate'=>'20%']),
    $trendyol(['attributes'=>[$origin]],['attributes'=>[[...$origin,'attributeValue'=>'ES']]]),
    $trendyol(['attributes'=>[[...$origin,'attributeValue'=>['TR']]]],['originCountryId'=>90]),
    $trendyol(['attributes'=>[[...$origin,'attributeId'=>20]]],['attributes'=>[[...$origin,'attributeName'=>'Sevkiyat']]]),
] as $invalid)checkFields($invalid['listingFields']??[],[],'Geçersiz veya türetilmiş alan kayda girmemeli');

$db=new Database(['dsn'=>'sqlite::memory:']);
$schema=file_get_contents(__DIR__.'/schema.sqlite.sql');
if($schema===false)throw new RuntimeException('Test şeması okunamadı.');
$db->pdo->exec($schema);
InventorySchema::install($db);
$db->run("INSERT INTO companies VALUES (4,'FIESTA ANKASTRE'),(5,'Other')");
$catalog=new InventoryCatalog($db);
$read=static function(int $company,string $provider='PTT AVM')use($db):array{
    $row=$db->one('SELECT * FROM inventory_listings WHERE company_id=? AND provider=?',[$company,$provider]);
    if(!$row)throw new RuntimeException('Test ilanı bulunamadı.');
    return MarketplaceCatalogChanges::previous($row);
};
$catalog->observe(4,'PTT AVM',$item);
$initial=$read(4);
checkFields($initial['listingFields'],$expected,'Fiesta kayıtlı form alanları');
$feed=new MarketplaceCatalogChanges($db);
$count=count($feed->feed(4,'PTT AVM')['recent']);
$catalog->observe(4,'PTT AVM',$ptt(['kdvOran'=>1,'desi'=>4]));
checkFields($read(4)['listingFields'],['vatRate'=>1,'desi'=>4],'Son gözlem eski kategori kodunu tutmamalı');
$catalog->observe(4,'PTT AVM',$ptt([]));
$current=$read(4);
checkFields($current['listingFields']??[],[],'Eksik yeni alanlar eski değerlerle doldurulmamalı');
foreach(['sku','barcode','quantity','offerPriceCents','saleActive','sourceTitle'] as $key){
    if($current[$key]!==$initial[$key])throw new RuntimeException('İlan değeri değişti. '.$key);
}
if(count($feed->feed(4,'PTT AVM')['recent'])!==$count)throw new RuntimeException('Yalnızca taslak alanları değişince bildirim üretildi.');
$catalog->observe(5,'PTT AVM',$item);
if(array_key_exists('listingFields',$read(5)))throw new RuntimeException('Fiesta alanları başka mağazaya aktarıldı.');
$raw=$idefix(['deliveryDuration'=>2]);
$raw['listingFields']+=['vatRate'=>30,'desi'=>0,'other'=>'untrusted','accessToken'=>'synthetic'];
$catalog->observe(4,'idefix',$raw);
checkFields($read(4,'idefix')['listingFields'],['preparingDay'=>2],'Kalıcı kayıt alan sınırları');
$catalog->observe(4,'Trendyol',$trendyol(['origin'=>'TR'],['vatRate'=>20]));
checkFields($read(4,'Trendyol')['listingFields'],['origin'=>'TR','vatRate'=>20],'Trendyol kayıtlı alanlar');
$catalog->observe(4,'Pazarama',$pazarama(['desi'=>4,'categoryId'=>$category]));
checkFields($read(4,'Pazarama')['listingFields'],['desi'=>4,'categoryId'=>$category],'Pazarama kayıtlı alanlar');
if((int)$db->one('SELECT COUNT(*) AS n FROM inventory_products WHERE company_id=4')['n']!==1)
    throw new RuntimeException('Stok kartı kimliği değişti.');
echo "Verified seller fields, replacement, conflict handling, store scope and stable stock identity.\n";

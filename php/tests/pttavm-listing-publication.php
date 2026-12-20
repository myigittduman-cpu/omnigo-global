<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\PttavmListingPublication;

$check=static function(bool $ok,string $message):void{
    if(!$ok)throw new RuntimeException($message);
};
$card=['sku'=>'MODEL-03','barcode'=>'4006381333931'];
$draft=['categoryId'=>'34','title'=>'Örnek ürün','description'=>'Ürün açıklaması','brandId'=>'Örnek',
    'quantity'=>1,'priceCents'=>12000,'vatRate'=>20];
$images=['https://example.test/product.jpg'];
$item=PttavmListingPublication::payload($card,$draft,0.01,$images);
$check($item['barcode']===$card['sku']&&$item['productCode']===$card['sku']
    &&$item['ean']===$card['barcode']&&$item['gtin']===$card['barcode'],'Stok kodu ve GTIN karttan alınmalı.');
$check($item['active']===true&&$item['priceWithoutVat']==100&&$item['priceWithVat']==120
    &&!isset($item['cargoProfileId'])&&!isset($item['warrantyDuration']),'Fiyatlar hesaplanmalı ve boş isteğe bağlı alanlar gönderilmemeli.');
$seller=PttavmListingPublication::payload(['sku'=>'MODEL-03'],[...$draft,'sellerFields'=>['barcode'=>'MODEL-03'],
    'quantity'=>9999,'priceCents'=>101,'title'=>str_repeat('İ',200),'vatRate'=>0],300,$images);
$check($seller['ean']==='MODEL-03'&&!isset($seller['gtin'])&&$seller['priceWithoutVat']===1.01,
    'Satıcı barkodu GTIN olarak gönderilmemeli ve sıfır KDV kabul edilmeli.');

foreach([
    [[],0,$images,['Paket desisi'],['Marka','KDV','Stok adedi','barkodu','görselleri']],
    [['categoryId'=>'A33','title'=>str_repeat('İ',201),'quantity'=>10000],1,$images,
        ['Alt kategori kodu','İlan başlığı','Stok adedi'],['Paket desisi','Marka','KDV']],
    [['brandId'=>'  ','description'=>' ','priceCents'=>100,'vatRate'=>8],300.01,[],
        ['Marka','Ürün açıklaması','Satış fiyatı','KDV','Paket desisi','görselleri'],['Stok adedi','barkodu']],
    [['sellerFields'=>['barcode'=>'INVALID CODE']],1,$images,['Satıcı barkodu veya GTIN'],['Paket desisi','Marka']],
    [['sellerFields'=>['dispatchDays'=>'31']],1,$images,['Kargoya verilme süresi'],['Teslimat profili','Garanti süresi']],
] as [$changes,$desi,$photos,$expected,$unexpected]){
    try{
        PttavmListingPublication::payload($card,[...$draft,...$changes],$desi,$photos);
        throw new RuntimeException('Geçersiz gönderim engellenmedi.');
    }catch(InvalidArgumentException $error){
        foreach($expected as $field)$check(str_contains($error->getMessage(),$field),'Eksik alan gösterilmedi — '.$field);
        foreach($unexpected as $field)$check(!str_contains($error->getMessage(),$field),'Geçerli alan tekrar istendi — '.$field);
    }
}
echo "PTT AVM otomatik değerler ve alan bazlı gönderim kontrolleri geçti.\n";

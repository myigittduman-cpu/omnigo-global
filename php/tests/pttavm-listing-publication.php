<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,MarketplacePublicationQueue,PttavmListingPublication};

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
$config=['enabled'=>true,'sellerId'=>'42','apiKey'=>'fake','accessToken'=>'fake','_publicationApproved'=>true];
$calls=0;
$gateway=new PttavmListingPublication(static function()use(&$calls){
    $calls++;
    throw new RuntimeException('Geçersiz paket bilgisiyle istek yapılamaz.');
});
foreach([0,0.0,-1,0.009,'0',null,INF,NAN,301] as $invalidDesi){
    try{
        $gateway->submit($config,[...$item,'desi'=>$invalidDesi],time()+10);
        throw new RuntimeException('Eski kuyrukta hatalı desi ile gönderim yapılmamalı.');
    }catch(DomainException $error){
        $check(str_contains($error->getMessage(),'desi')&&$calls===0,'Desi gönderimden önce tekrar doğrulanmalı.');
    }
}
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->run('CREATE TABLE companies(id INTEGER PRIMARY KEY,name TEXT NOT NULL)');
$db->run("INSERT INTO companies VALUES(1,'FIESTA ANKASTRE'),(2,'Başka mağaza')");
MarketplacePublicationQueue::install($db);
$sample=[...$item,'brand'=>'TEKA'];
$addHistory=static function(string $key,string $brand,array $changes=[],int $company=1,int $version=1,string $state='approved')use($db){
    $payload=['brand'=>$brand,'categoryId'=>34,...$changes];
    $db->run("INSERT INTO marketplace_publications(company_id,provider,barcode,product_key,actor_id,connection_version,payload,state,receipt,due,created)
        VALUES(?,'pttavm',?,?,1,?,?,?,'receipt-test',0,0)",[$company,$key,$key,$version,json_encode($payload,JSON_THROW_ON_ERROR),$state]);
};
$addHistory('other-company','TeKA',company:2);
$addHistory('other-version','TeKA',version:2);
$addHistory('other-category','TeKA',['categoryId'=>35]);
$addHistory('other-state','TeKA',state:'rejected');
$addHistory('warning','TeKA',['_pttIssue'=>'Marka doğrulanamadı.']);
$addHistory('different-brand','Teka Plus');
$check(PttavmListingPublication::withApprovedBrand($db,1,1,$sample)===$sample,'İlgisiz ve uyarılı markalar örnek alınmamalı.');
$addHistory('approved-1','Teka');
$addHistory('approved-2','Teka');
$check(PttavmListingPublication::withApprovedBrand($db,1,1,$sample)===[...$sample,'brand'=>'Teka'],
    'Aynı bağlantı ve kategorideki tek doğrulanmış yazım kullanılmalı.');
$check(PttavmListingPublication::withApprovedBrand($db,2,1,$sample)===$sample,'Başka mağazanın gönderimine dokunulmamalı.');
$addHistory('approved-3','TeKa');
$check(PttavmListingPublication::withApprovedBrand($db,1,1,$sample)===$sample,'Çelişkili yazımlar varsa otomatik değişiklik yapılmamalı.');
echo "PTT AVM otomatik değerler ve alan bazlı gönderim kontrolleri geçti.\n";

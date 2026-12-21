<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\MarketplacePublicationRequirements as Requirements;

function checkFields(array $missing,array $required,array $allowed=[]):void
{
    if(array_diff($required,$missing)||array_intersect($allowed,$missing))
        throw new RuntimeException('Alanlar beklenenden farklı. '.implode(', ',$missing));
}

$card=['barcode'=>'4006381333931','sku'=>'SKU-100'];
$draft=['title'=>'Örnek ürün başlığı','categoryId'=>'12','description'=>str_repeat('Ürün bilgisi. ',4),
    'priceCents'=>88000,'quantity'=>1,'brandId'=>'Marka','vatRate'=>0,
    'submissionFields'=>['images'=>['https://example.org/photo.jpg']]];
$ptt=$draft;
unset($ptt['brandId'],$ptt['vatRate']);
checkFields(Requirements::missing('pttavm',['barcode'=>''],$ptt),
    ['Marka','KDV oranı','Desi (0,01–300)','Satıcı barkodu veya GTIN'],['Ürün görselleri']);
foreach([0,-1,0.001,301] as $invalidDesi){
    $draft['submissionFields']['desi']=$invalidDesi;
    checkFields(Requirements::missing('pttavm',$card,$draft),['Desi (0,01–300)']);
    try{
        Omnigo\PttavmListingPublication::payload($card,$draft,$invalidDesi,$draft['submissionFields']['images']);
        throw new RuntimeException('PTT geçersiz desi ile gönderilebildi.');
    }catch(InvalidArgumentException){}
}
$draft['submissionFields']['desi']=0.96;
if(Requirements::missing('pttavm',$card,$draft)!==[])throw new RuntimeException('PTT küsuratlı desi.');
checkFields(Requirements::missing('pazarama',$card,$draft),['Desi (1–300 tam sayı)'],['KDV oranı']);
$draft['submissionFields']['desi']=1;
if(Requirements::missing('pazarama',$card,$draft)!==[])throw new RuntimeException('Pazarama tam sayı desi.');
$draft['quantity']=0;
checkFields(Requirements::missing('pttavm',$card,$draft),['Stok adedi']);
checkFields(Requirements::missing('trendyol',[],$draft),['İlan barkodu veya GTIN','Menşe ülke kodu'],['Stok adedi']);
$schema=[['id'=>'15','required'=>true,'label'=>'Renk'],['id'=>'25','required'=>false,'label'=>'Materyal']];
$cs=$draft;
unset($cs['vatRate'],$cs['brandId']);
$cs['description']='<b>Kısa</b>';
checkFields(Requirements::missing('ciceksepeti',$card,$cs,$schema),
    ['Renk','Ürün görselleri','Ürün açıklaması (en az 30 karakter)','Teslimat tipi','Teslimat süresi'],['KDV oranı','Materyal','Marka']);
$cs['description']=$draft['description'];
$cs['publicationDraft']=['deliveryType'=>2,'deliveryMessageType'=>5,'fields'=>['15'=>'123'],
    'sellerBarcode'=>'SKU-100','images'=>['https://example.org/photo.jpg']];
if(Requirements::missing('ciceksepeti',[],$cs,$schema)!==[])throw new RuntimeException('Çiçeksepeti satıcı barkodu.');
$images=$cs;
$images['publicationDraft']['images']=['gallery:'.str_repeat('a',48),'https://example.org/offline.jpg',
    'https://example.org/denied.jpg','https://example.org/html.jpg','https://example.org/valid.png','https://example.org/unused.jpg'];
$fetched=[];
$issues=Requirements::imageIssues($images,time()+15,static function(string $url)use(&$fetched):string{
    $fetched[]=$url;
    return match(basename($url)){
        'offline.jpg'=>throw new Omnigo\SyncFailure(404),
        'denied.jpg'=>throw new Omnigo\SyncFailure(429),
        'html.jpg'=>'<html>error</html>',
        'valid.png'=>base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',true),
    };
});
if(count($fetched)!==4||count($issues)!==3||!str_starts_with($issues[0],'2. görsel bulunamadı')
    ||!str_starts_with($issues[1],'3. görsel doğrulanamadı')||!str_starts_with($issues[2],'4. görsel'))
    throw new RuntimeException('Çiçeksepeti görsel kontrolü.');
$catalog=['sellerFields'=>['catalogId'=>'235'],'shippingTemplate'=>'SHIP','quantity'=>1,'priceCents'=>300];
checkFields(Requirements::missing('n11',[],$catalog),['Kart barkodu (GTIN)','Kargoya hazırlık süresi'],['Ürün görselleri']);
checkFields(Requirements::missing('koctas',$card,$catalog),['Ürün durum kodu'],['İlan başlığı','Kategori','Ürün görselleri','KDV oranı']);
foreach(['mediamarkt','teknosa'] as $channel){
    checkFields(Requirements::missing($channel,$card,$draft),['Ürün durum kodu','Lojistik sınıfı kodu','Kargoya hazırlık süresi']);
}
checkFields(Requirements::missing('hepsiburada',$card,$draft,[['id'=>'color','label'=>'Renk','required'=>true]]),['Renk'],['Garanti süresi (ay)','Paket desisi']);
checkFields(Requirements::missing('hepsiburada',$card,array_replace_recursive($draft,['submissionFields'=>['weight'=>0,'warranty'=>-1]])),['Garanti süresi (ay)','Paket desisi']);
checkFields(Requirements::missing('amazontr',[],$draft),['Kart barkodu (GTIN)','Ürün görselleri'],['KDV oranı']);
checkFields(Requirements::missing('idefix',[],$draft),['Kart barkodu (GTIN)','Kargoya hazırlık süresi']);
$rules=[['id'=>'123','label'=>'Kaplama','required'=>true,'options'=>[['id'=>'99']],'custom'=>false],
    ['id'=>'321','label'=>'Seçenek','required'=>false,'options'=>[],'custom'=>true]];
$catalog['sellerFields']+=['shippingChoice'=>'İkinci şablon','secondShippingTemplate'=>'Şablon 2'];
unset($catalog['shippingTemplate']);
checkFields(Requirements::missing('n11',$card,$catalog,$rules),[],['İlan başlığı','Ürün görselleri','Kaplama','Teslimat şablonu','İkinci teslimat şablonu']);
$catalog['sellerFields']['catalogId']='0';
unset($catalog['sellerFields']['secondShippingTemplate']);
checkFields(Requirements::missing('n11',$card,$catalog,$rules),['İlan başlığı','Ürün görselleri','Kaplama','İkinci teslimat şablonu'],['Seçenek']);
foreach(['n11','pazarama','trendyol'] as $provider){
    checkFields(Requirements::missing($provider,$card,$draft,$rules),['Kaplama'],['Seçenek']);
    $complete=array_replace($draft,['attributes'=>[['name'=>'123','value'=>'99']]]);
    checkFields(Requirements::missing($provider,$card,$complete,$rules),[],['Kaplama','Seçenek']);
    $complete['attributes'][0]['value']='100';
    checkFields(Requirements::missing($provider,$card,$complete,$rules),['Kaplama (geçerli bir seçenek seçin)']);
}
checkFields(Requirements::missing('pttavm',$card,array_replace($draft,['categoryId'=>'00','quantity'=>10000,'title'=>str_repeat('A',201)])),
    ['Alt kategori kodu (1–9 rakam)','Stok adedi (1–9.999)','İlan başlığı (en çok 200 karakter)']);
echo "Marketplace requirement checks passed\n";

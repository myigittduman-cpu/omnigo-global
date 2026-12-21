<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,HepsiburadaProductMetadataPage,InventoryCatalog,InventoryImageFile,InventoryMetadataWriter,
    InventoryProductContent,InventoryProgress,InventorySchema};

function expectDefaults(bool $ok,string $message):void
{
    if(!$ok)throw new RuntimeException($message);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'FIESTA ANKASTRE'),(2,'TERZİOĞLU SHOP'),(3,'Vizyona')");
$catalog=new InventoryCatalog($db);
$writer=new InventoryMetadataWriter($db);
$config=new InventoryProductContent($db,new InventoryImageFile(sys_get_temp_dir()));
$sku='FA-TEST';
$ean='4006381333931';
$code='HBCV0012TEST';
$listing=['id'=>'seller-offer','sku'=>$sku,'sourceCatalogId'=>$code,'quantity'=>3,'saleActive'=>true,
    'offerPriceCents'=>120499,'title'=>'Örnek eviye'];
$raw=['merchantSku'=>$sku,'barcode'=>$ean,'hbSku'=>$code,'productName'=>'Örnek eviye','brand'=>'Örnek',
    'status'=>'MATCHED','tax'=>'20.0','categoryId'=>60004289,'categoryName'=>'Eviye','description'=>'',
    'baseAttributes'=>[['name'=>'merchantSku','value'=>$sku],['name'=>'Barcode','value'=>$ean],
        ['name'=>'GarantiSuresi','value'=>'24'],['name'=>'kg','value'=>'30.0'],['name'=>'tax_vat_rate','value'=>'20.00'],
        ['name'=>'Image1','value'=>'https://cdn.example.org/1.jpg']],'productAttributes'=>[]];
$normalize=static fn(array $row):array=>HepsiburadaProductMetadataPage::normalize(['success'=>true,'last'=>true,'data'=>[$row]],0)['items'][0];
$stamp=gmdate('c',time()-120);
foreach([1,2,3] as $company){
    $db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(?,'channels',?,?),(?,'integration_hepsiburada','{}',?)",
        [$company,json_encode(['name'=>'Hepsiburada','status'=>'active','selected'=>true]),$stamp,$company,$stamp]);
    $card=$catalog->ingest($company,'Hepsiburada',$listing);
    expectDefaults($writer->apply($company,$normalize($raw)),'Katalog satırı eşleşmeli.');
    InventoryProgress::recordVerifiedPass($db,$company,'hepsiburada',time()-60,time());
}
$card=$catalog->ingest(1,'Hepsiburada',[...$listing,'id'=>'unverified','sourceCatalogId'=>'HBV00000OTHER']);
$read=static fn(int $company=1):array=>$config->configuration($company,$card)['hepsiburadaPublication'];
$proof=static fn(int $company=1):array=>json_decode($db->one("SELECT evidence FROM inventory_listings WHERE company_id=? AND remote_id='seller-offer'",
    [$company])['evidence'],true,64,JSON_THROW_ON_ERROR);
$original=$proof();
$results=$read();
expectDefaults($results['matchesCard']&&$results['barcode']===$ean&&$results['catalogSku']===$code
    &&$results['values']===['warranty'=>24,'weight'=>30],'Aynı satıcı ve barkodun tek doğrulanmış ilanı kullanılmalı.');
expectDefaults($results['prefill']===['brandId'=>'Örnek','categoryId'=>'60004289','categoryName'=>'Eviye',
    'images'=>['https://cdn.example.org/1.jpg'],'vatRate'=>20],'KDV, marka, kategori ve fotoğraf MPOP kaydından gelmeli. Boş açıklama üretilmemeli.');
foreach([2,3] as $company){
    expectDefaults(!isset($read($company)['prefill'])&&!isset($proof($company)['hepsiburadaPublicationFields']['vatRate']),
        'Fiesta dışındaki mağazalara yeni alanlar uygulanmamalı.');
}
$draft=['provider'=>'hepsiburada','brandId'=>'Elle girilen','description'=>'Özel metin','vatRate'=>10,'categoryId'=>'123',
    'submissionFields'=>['images'=>['gallery:local']]];
$db->run('INSERT INTO inventory_product_content(company_id,product_key,payload,version) VALUES(1,?,?,7)',[$card,
    json_encode(['listingDrafts'=>['hepsiburada'=>$draft],'images'=>[],'descriptions'=>array_fill(0,6,'')],JSON_THROW_ON_ERROR)]);
$before=$db->one('SELECT total_changes() n');
$response=$config->configuration(1,$card);
expectDefaults($response['listingDrafts']===[$draft]&&$response['version']===7&&$before===$db->one('SELECT total_changes() n'),
    'Öneri kullanıcı taslağını ve satıcı verilerini değiştirmemeli.');
$set=static fn(array $e)=>$db->run("UPDATE inventory_listings SET evidence=? WHERE company_id=1 AND remote_id='seller-offer'",
    [json_encode($e,JSON_THROW_ON_ERROR)]);
foreach([['sourceBarcode'=>'5901234123457'],['metadataBarcode'=>'5901234123457'],['invoiceCatalogId'=>'HBCV0000OTHER'],
    ['identityVerified'=>false],['catalogRemoved'=>true],['deleted'=>true],['stockHasVariants'=>true],
    ['hepsiburadaPublicationFields'=>[...$original['hepsiburadaPublicationFields'],'sellerSku'=>'OTHER']],
    ['hepsiburadaPublicationFields'=>[...$original['hepsiburadaPublicationFields'],'catalogId'=>'HBV00000OTHER']]] as $different){
    $set([...$original,...$different]);
    expectDefaults(!isset($read()['prefill']),'Farklı kimlik veya kaldırılmış ilandan veri gelmemeli.');
}
$set($original);
$db->run("UPDATE inventory_listings SET evidence=? WHERE company_id=1 AND remote_id='unverified'",[json_encode($original,JSON_THROW_ON_ERROR)]);
expectDefaults(!isset($read()['prefill']),'İki aktif doğrulanmış ilan tek sanılmamalı.');
$db->run("UPDATE inventory_listings SET evidence=? WHERE company_id=1 AND remote_id='unverified'",[json_encode([...$original,'saleActive'=>0],JSON_THROW_ON_ERROR)]);
expectDefaults($read()['prefill']['vatRate']===20,'Aynı ürünün kapanmış tekrarı doğrulanmış aktif ilanı engellememeli.');
$photos=array_map(static fn(int $n):string=>'https://cdn.example.org/'.$n.'.jpg',range(1,9));
$details=[...$raw,'tax'=>'10','description'=>'<p>Satıcı metni</p><script>alert(1)</script>','images'=>$photos,
    'productAttributes'=>[['name'=>'Renk','value'=>'Serbest etiket'],['attributeId'=>'HB_SIZE','attributeValueId'=>'08'],
        ['id'=>'stock','value'=>10],['id'=>'Image1','value'=>'https://example.org/wrong.jpg']]];
expectDefaults($writer->apply(1,$normalize($details)),'Güncel ürün bilgisi okunmalı.');
$suggested=$read()['prefill'];
expectDefaults(!isset($suggested['vatRate'])&&$suggested['description']==='Satıcı metni'&&$suggested['images']===array_slice($photos,0,8)
    &&$suggested['attributes']===[['name'=>'HB_SIZE','value'=>'08']],'Çelişen KDV atlanmalı, yalnız gerçek kategori kodu ve doğrulanmış görseller aktarılmalı.');
$db->run("DELETE FROM inventory_listings WHERE company_id=1 AND remote_id='unverified'");
foreach([['barcode'=>''],['status'=>'WAITING'],['baseAttributes'=>[['name'=>'merchantSku','value'=>'OTHER']]]] as $unverified){
    $writer->apply(1,$normalize([...$raw,...$unverified,'brand'=>'Eşleşmemiş marka']));
    expectDefaults(!isset($read()['prefill']),'Barkodsuz veya doğrulanamayan yeni okuma eski kimliğin verisini doldurmamalı.');
}
echo "Hepsiburada ilan önerileri, kimlik, KDV, taslak ve mağaza sınırları doğrulandı.\n";

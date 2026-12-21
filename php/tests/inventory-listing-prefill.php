<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,HttpError,InventoryContentRoutes,InventorySchema,InventoryProgress,InventoryImageFile,InventoryProductContent,InventoryListingPrefill};

function check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
function rejects(callable $call):void{
    try{$call();}catch(InvalidArgumentException|DomainException|OutOfBoundsException){return;}
    throw new RuntimeException('Doğrulanmamış kaynak veya hedef kullanıldı.');
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'FIESTA ANKASTRE'),(2,'TERZİOĞLU SHOP'),(3,'Vizyona')");
$now=time();$updated=gmdate('c',$now);
$key=hash('sha256','card');$other=hash('sha256','other');
foreach([1,2,3] as $company){
    foreach(['hepsiburada'=>'Hepsiburada','n11'=>'n11','pazarama'=>'Pazarama'] as $id=>$label){
        $db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(?,'channels',?,?),(?,?,'{}',?)",
            [$company,json_encode(['name'=>$label,'status'=>'active','selected'=>true]),$updated,$company,'integration_'.$id,gmdate('c',$now-300)]);
        $db->run("INSERT INTO inventory_catalog_jobs(company_id,provider,last_success) VALUES(?,?,?)",[$company,$id,$updated]);
        InventoryProgress::recordVerifiedPass($db,$company,$id,$now-120,$now);
    }
    $db->run("INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,updated) VALUES
        (?,?,'Kart adı','S-1','4006381333931','',?),(?,?,'Başka ürün','S-2','','',?)",[$company,$key,$updated,$company,$other,$updated]);
    $proof=['sourceTitle'=>'Kaynak başlık','metadataTitle'=>'Güncel başlık '.$company,'identityVerified'=>true,
        'sourceCatalogId'=>'HBC12345','metadataBarcode'=>'4006381333931','saleActive'=>1,'offerPriceCents'=>12345,
        'brand'=>'Örnek','model'=>'M-02','sourceContent'=>['description'=>'Önceki açıklama','categoryId'=>'YABANCI-123'],
        'metadataContent'=>['description'=>'<b>Ürün</b><script>hatalı</script> açıklaması','attributes'=>[
            'Renk'=>'Siyah','KDV Oranı'=>'%20','Barkod'=>'değiştirme','SKU'=>'HBC12345',54321=>'42',
            'Malzeme'=>'32498','Genişlik (cm)'=>'55'],
            'images'=>['https://images.example.org/2.jpg','http://images.example.org/unsafe.jpg','https://images.example.org/1.jpg','https://images.example.org/2.jpg']]];
    $db->run("INSERT INTO inventory_listings(company_id,provider,listing_key,remote_id,product_key,sku,evidence,source_quantity,observed_at)
        VALUES (?,'Hepsiburada','same','remote1',?,'S-1',?,8,?),(?,'n11','another','remote2',?,'S-2','{}',2,?)",
        [$company,$key,json_encode($proof),$updated,$company,$other,$updated]);
    $db->run("INSERT INTO inventory_listings(company_id,provider,listing_key,remote_id,product_key,sku,evidence,source_quantity,observed_at)
        VALUES (?,'Pazarama','other','remote4',?,'S-2','{}',2,?)",[$company,$other,$updated]);
    if($company===1)$sourceProof=$proof;
}
$prefill=new InventoryListingPrefill($db);
$content=new InventoryProductContent($db,new InventoryImageFile(sys_get_temp_dir()));
$read=fn(int $company=1,mixed $source='hepsiburada',mixed $target='n11')=>$prefill->read(
    $company,$key,$content->configuration($company,$key),$source,$target
);
$before=$db->one('SELECT total_changes() n');
check($content->configuration(1,$key)['publicationProduct']['folderSelectionEnabled']===true&&
    !$content->configuration(2,$key)['publicationProduct']['folderSelectionEnabled']&&
    !isset($content->configuration(3,$key)['publicationProduct']['folderSelectionEnabled']),
    'Klasör seçimi yalnız Fiesta ilanlarında açılmalı.');
$result=$read();
check($result['title']==='Güncel başlık 1'&&$read(2)['title']==='Güncel başlık 2','Aynı anahtar diğer mağazanın ürününü taşımamalı.');
check($result['quantity']===8&&$result['priceCents']===12345&&$result['vatRate']===20,'Güncel ilan tutarı, KDV ve adedi korunmalı.');
check($result['brand']==='Örnek'&&$result['model']==='M-02'&&$result['description']==='Ürün açıklaması','Ürün metinleri aktarılmalı.');
check($result['images']===['https://images.example.org/2.jpg','https://images.example.org/1.jpg'],'Güvenli görsellerin sırası korunmalı.');
check((array)$result['attributes']===['Renk'=>'Siyah','KDV Oranı'=>'%20','Genişlik (cm)'=>'55']&&
    !str_contains(json_encode($result),'HBC12345')&&!isset($result['categoryId'])&&!isset($result['barcode']),
    'Kaynak kategori ve kimlikler aktarılmamalı.');
check($before===$db->one('SELECT total_changes() n'),'Ön dolum veritabanına yazmamalı.');
$db->run("INSERT INTO inventory_product_content(company_id,product_key,payload,version) VALUES(1,?,?,1)",[$other,
    json_encode(['variants'=>[['sku'=>'S-3']],'descriptions'=>array_fill(0,6,''),'images'=>[]])]);
check(!$content->configuration(1,$other)['publicationProduct']['folderSelectionEnabled'],
    'Ayrı bir kart seçilmeden çok varyantlı ürüne klasör bağlanmamalı.');
$_GET=['productKey'=>$key,'sourceProvider'=>'hepsiburada','targetProvider'=>'n11'];
try{(new InventoryContentRoutes($db))->handle('product-configuration',1,'GET',['role'=>'client','company_id'=>1]);}
catch(HttpError $error){$status=$error->getCode();}
check(($status??null)===403,'İlan ön dolumu sadece yöneticinin ilan ekranından açılmalı.');
rejects(fn()=>$read(3));
rejects(fn()=>$read(1,'n11','n11'));
rejects(fn()=>$read(1,'hepsiburada','shopify'));
rejects(fn()=>$read(1,['n11']));
$replace=fn(array $changes)=>$db->run("UPDATE inventory_listings SET evidence=? WHERE company_id=1 AND provider='Hepsiburada'",
    [json_encode(array_replace($sourceProof,$changes))]);
$db->run("UPDATE inventory_products SET barcode='' WHERE company_id=1 AND product_key=?",[$key]);
$replace(['metadataContent'=>['attributes'=>['Menşe'=>'Almanya','Gönderim ülkesi'=>'Türkiye']]]);
$suggestion=$read(1,'hepsiburada','pazarama');
check($suggestion['verifiedGtin']==='4006381333931'&&!isset($suggestion['originHints']),'Yalnızca doğrulanmış barkod önerilmeli.');
$replace(['sourceBarcode'=>'5901234123457']);
rejects(fn()=>$read(1,'hepsiburada','pazarama'));
$db->run("UPDATE inventory_products SET barcode='4006381333931' WHERE company_id=1 AND product_key=?",[$key]);
$replace(['offerPriceCents'=>null]);
check($read()['priceCents']===null,'Eksik fiyat elle girilebilmeli.');
$replace(['metadataContent'=>['attributes'=>['KDV Oranı'=>'20','VAT rate'=>'10']]]);
check($read()['vatRate']===null,'Çelişkili vergi oranı önceden seçilmemeli.');
foreach([['identityVerified'=>false],['saleActive'=>0],['catalogRemoved'=>true],['metadataBarcode'=>'5901234123457']] as $change){
    $replace($change);
    rejects(fn()=>$read());
}
$replace([]);
$db->run("INSERT INTO inventory_listings SELECT company_id,provider,'second','remote3',product_key,sku,evidence,source_quantity,observed_at
    FROM inventory_listings WHERE company_id=1 AND provider='Hepsiburada'");
rejects(fn()=>$read());
$db->run("DELETE FROM inventory_listings WHERE company_id=1 AND listing_key='second'");
$db->run("UPDATE inventory_catalog_jobs SET error='stale' WHERE company_id=1 AND provider='n11'");
rejects(fn()=>$read());
$db->run("UPDATE inventory_catalog_jobs SET error=NULL WHERE company_id=1 AND provider='n11'");
$db->run("UPDATE inventory_listings SET sku='S-1' WHERE company_id=1 AND provider='n11'");
rejects(fn()=>$read());
$db->run("UPDATE inventory_listings SET product_key=? WHERE company_id=1 AND provider='n11'",[$key]);
rejects(fn()=>$read());
echo "Inventory listing prefill OK\n";

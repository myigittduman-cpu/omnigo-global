<?php
declare(strict_types=1);

require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{AccountSettingsSchema,Database,HepsiburadaBarcodeDirectory,InventorySchema};

function checkDirectory(bool $ok,string $message):void
{
    if(!$ok)throw new RuntimeException($message);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$schema=file_get_contents(__DIR__.'/schema.sqlite.sql');
if($schema===false)throw new RuntimeException('Fixture schema unavailable.');
$db->pdo->exec($schema);
InventorySchema::install($db);
AccountSettingsSchema::install($db);
$db->run("INSERT INTO companies VALUES(7,'FIESTA ANKASTRE'),(8,'OTHER')");
$db->run("INSERT INTO users VALUES(1,'admin@example.test','Test','x','admin',NULL)");
$db->run("INSERT INTO company_profiles(company_id,payload,version) VALUES(7,'{}',1)");
$now=time();
$config=['enabled'=>true,'environment'=>'production','merchantId'=>'00000000-0000-4000-8000-000000000001',
    'username'=>'test_user','serviceKey'=>'fixture','userAgent'=>'example_dev'];
$db->run("INSERT INTO records(company_id,kind,payload,version,updated) VALUES(7,'integration_hepsiburada','{}',3,?)",
    [gmdate('c',$now-9000)]);
$key=str_repeat('a',64);
$otherKey=str_repeat('b',64);
$db->run("INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,quantity,updated)
    VALUES(7,?,'Fixture','CODE','00100','',2,?)",[$key,gmdate('c')]);
$insert=static function(string $provider,string $remote,array $data,int $company=7)use($db,$now,$key,$otherKey):void{
    $db->run('INSERT INTO inventory_listings(company_id,provider,listing_key,remote_id,product_key,sku,evidence,source_quantity,observed_at)
        VALUES(?,?,?,?,?,?,?,?,?)',[$company,$provider,hash('sha256',$remote),$remote,$provider==='Hepsiburada'?$otherKey:$key,
        'CODE',json_encode($data+['identityVerified'=>true],JSON_THROW_ON_ERROR),2,gmdate('c',$now-5)]);
};
$insert('Pazarama','active',['sourceBarcode'=>'PAZ-001']);
$insert('PTT AVM','alternate',['pttEan'=>'EAN-9','pttGtin'=>'GTIN-9']);
$insert('Koçtaş','display',['displayIdentifiers'=>['barcode'=>'DISPLAY-9','catalogId'=>'CAT','sku'=>'SKU']]);
$insert('Pazarama','old',['sourceBarcode'=>'REMOVED','deleted'=>true]);
$insert('n11','variant',['sourceBarcode'=>'VARIANT','stockHasVariants'=>true]);
$insert('n11','invalid',['sourceBarcode'=>'INVALID','identityVerified'=>false]);
$insert('Shopify','shop',['sourceBarcode'=>'SHOP']);
$directory=new HepsiburadaBarcodeDirectory($db);
$read=static fn():array=>$directory->forProduct(7,$config,$key);
checkDirectory(!$directory->available(7),'A directory needs seller data or a stored snapshot.');
$hb=['metadataBarcode'=>'PAZ-001','sourceCatalogId'=>'HB00001','metadataTitle'=>'Seller','metadataAt'=>gmdate('c',$now-3600)];
$insert('Hepsiburada','seller',$hb);
$insert('Hepsiburada','other',['sourceCatalogId'=>'HB00002']+$hb,8);
$insert('Hepsiburada','removed',['sourceCatalogId'=>'HB00003','catalogRemoved'=>true]+$hb);
$insert('Hepsiburada','conflict',['sourceCatalogId'=>'HB00004','sourceBarcode'=>'00100']+$hb);
$insert('Hepsiburada','not-exact',['sourceCatalogId'=>'HB00005','metadataBarcode'=>'100']+$hb);
$insert('Hepsiburada','order-sku:synthetic',['sourceCatalogId'=>'HB00006']+$hb);
checkDirectory($directory->available(7)&&!$directory->available(8),'Only Fiesta seller imports are eligible.');
$first=$read();
$sources=$first['sources'];
sort($sources);
checkDirectory($sources===['00100','DISPLAY-9','EAN-9','GTIN-9','PAZ-001'],'Only exact barcode observations are accepted.');
checkDirectory($first['startedAt']===null&&array_column($first['items'],'code')===['HB00001'],
    'Seller imports work before the first manual scan and do not leak account data.');
$one=$first['items'][0];
checkDirectory($one['sellerStale']&&$one['checkedAt']===$now-3600&&$one['sellerMatches']===['PAZ-001'],
    'The stock observation time must not refresh the old product barcode.');
$stored=['code'=>'HB00001','variant'=>'HB00001','title'=>'Web variant','primary'=>'00100','page'=>['00100','ALIAS'],
    'seller'=>['LEGACY'],'checkedAt'=>$now-7200];
$directory->import(7,1,$config,['startedAt'=>$now-7300,'expected'=>1,'rows'=>[$stored]]);
$snapshot=static fn():?array=>$db->one("SELECT * FROM application_preferences WHERE preference_key='hb_catalog_barcodes:7'");
$before=$snapshot();
$insert('Hepsiburada','update',['metadataAt'=>gmdate('c',$now-15),'metadataTitle'=>'Updated']+$hb);
$insert('Hepsiburada','unknown',['sourceCatalogId'=>'HB00007','metadataBarcode'=>'EAN-9','metadataAt'=>null]+$hb);
$second=$read();
$items=array_column($second['items'],null,'code');
$one=$items['HB00001'];
checkDirectory(count($items)===2&&$one['title']==='Updated'&&!$one['sellerStale']&&$one['sellerCheckedAt']===$now-15,
    'New seller imports are preferred immediately and duplicate catalog codes are collapsed.');
checkDirectory($one['snapshotAt']===$now-7200&&$one['snapshotMatches']===['00100']&&
    $one['barcodes']===['PAZ-001','LEGACY','00100','ALIAS']&&$second['startedAt']===$now-7300,
    'A fresh seller barcode must not redate or remove older web aliases.');
checkDirectory($items['HB00007']['sellerStale']&&$items['HB00007']['checkedAt']===null,
    'Missing observation dates must not be invented.');
checkDirectory($before===$snapshot()&&!$db->one('SELECT 1 FROM marketplace_publications'),
    'Directory reads do not overwrite the offline snapshot or publish anything.');
echo "Hepsiburada barcode directory OK\n";

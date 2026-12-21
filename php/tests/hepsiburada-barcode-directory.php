<?php
declare(strict_types=1);

require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{AccountSettingsSchema,Database,HepsiburadaBarcodeDirectory,HepsiburadaProductMetadataPage,
    IntegrationVault,InventoryCatalog,InventoryCatalogPage,InventoryMetadataQueue,InventorySchema};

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
$listing=InventoryCatalogPage::normalize('hepsiburada',['listings'=>[['listingId'=>'seller-code','merchantSku'=>'CODE',
    'hepsiburadaSku'=>'HB00008','barcode'=>'DISPLAY-9','availableStock'=>2]],'totalCount'=>1],0)['items'][0];
$display=['sourceCatalogId'=>$listing['sourceCatalogId'],'displayIdentifiers'=>$listing['displayIdentifiers']];
$insert('Hepsiburada','display-only',$display);
$insert('Hepsiburada','display-conflict',['sourceCatalogId'=>'HB00009','metadataBarcode'=>'PAZ-001']+$display);
$insert('Hepsiburada','source-conflict',['sourceCatalogId'=>'HB00010','sourceBarcode'=>'EAN-9']+$display);
$insert('Hepsiburada','catalog-conflict',['sourceCatalogId'=>'HB00011','invoiceCatalogId'=>'HB00012']+$display);
$insert('Hepsiburada','old-connection',['sourceCatalogId'=>'HB00013','metadataAt'=>gmdate('c',$now-9100)]+$hb);
$protected=fn()=>[$db->all('SELECT * FROM inventory_products'),$db->all('SELECT * FROM inventory_listings'),$snapshot()];
$prior=$protected();
$matches=array_column($read()['items'],null,'code');
checkDirectory(count($matches)===3&&$matches['HB00008']['sellerMatches']===['DISPLAY-9']&&
    $matches['HB00008']['sellerCheckedAt']===$now-5,'Accept only exact seller observations from the current connection.');
checkDirectory($prior===$protected(),'Looking up a code does not change stock, products or the manual scan.');

// Exercise the existing metadata job using a local response and a due-time jump.
$sku='META-1';$code='HB00014';$ean='8421152151167';
$catalog=new InventoryCatalog($db);
$metaKey=$catalog->ingest(7,'Hepsiburada',['id'=>'live-offer','title'=>'Fixture product','sku'=>$sku,
    'sourceCatalogId'=>$code,'quantity'=>5,'saleActive'=>true,'barcode'=>'']);
$queue=new InventoryMetadataQueue($db,new IntegrationVault($db,sys_get_temp_dir().'/unused-key'));
$tick=static function(string $barcode)use($queue,$sku,$code):void{
    $job=$queue->claim(7);
    checkDirectory($job!==null,'Scheduled metadata read should be due.');
    $page=HepsiburadaProductMetadataPage::normalize(['success'=>true,'number'=>0,'last'=>true,'data'=>[
        ['merchantSku'=>$sku,'productName'=>'Fixture product','hbSku'=>$code,'barcode'=>$barcode]
    ]],0);
    $queue->commit(7,$job,$page);
};
$tick($ean);
$job=$db->one("SELECT * FROM inventory_metadata_jobs WHERE company_id=7 AND provider='hepsiburada'");
checkDirectory($job['state']==='complete'&&abs((int)$job['next_run']-strtotime($job['last_success'])-1800)<=1&&
    $queue->claim(7)===null,'Only the existing 30 minute job should refresh the seller data.');
$db->run("UPDATE inventory_listings SET evidence=json_set(evidence,'$.metadataAt',?) WHERE company_id=7 AND remote_id='live-offer'",
    [gmdate('c',$now-1900)]);
$db->run("UPDATE inventory_metadata_jobs SET next_run=0 WHERE company_id=7");
$tick('');
$matches=array_column($directory->forProduct(7,$config,$metaKey)['items'],null,'code');
checkDirectory($matches[$code]['sellerStale']&&$matches[$code]['sellerCheckedAt']===$now-1900,
    'A metadata page without a barcode cannot make an older barcode current.');
$db->run("UPDATE inventory_metadata_jobs SET next_run=0 WHERE company_id=7");
$tick($ean);
$matches=array_column($directory->forProduct(7,$config,$metaKey)['items'],null,'code');
checkDirectory(!$matches[$code]['sellerStale']&&$matches[$code]['sellerMatches']===[$ean]&&$before===$snapshot()
    &&!$db->one('SELECT 1 FROM marketplace_publications'),'A confirmed barcode refresh is advisory only.');
echo "Hepsiburada barcode directory OK\n";

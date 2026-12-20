<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,FileCenterProducts,FileCenterSchema,InventoryCatalog,InventoryCatalogPage,InventoryMarketplaceIdentifiers,
    InventoryPermissionPolicy,InventoryProgress,InventoryRead,InventorySchema,SalesProductImages};

function check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
FileCenterSchema::install($db);
$db->run("INSERT INTO companies VALUES(2,'Fixture'),(3,'Other')");
$now=time();
$updated=gmdate('c',$now);
foreach(['hepsiburada'=>'Hepsiburada','pttavm'=>'PTT AVM'] as $channel=>$provider){
    $db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(2,'channels',?,?),(2,?,'{}',?)",
        [json_encode(['name'=>$provider,'status'=>'active','selected'=>true]),$updated,'integration_'.$channel,$updated]);
    $db->run("INSERT INTO inventory_catalog_jobs(company_id,provider,last_success) VALUES(2,?,?)",[$channel,$updated]);
    InventoryProgress::recordVerifiedPass($db,2,$channel,$now-120,$now);
}
$catalog=new InventoryCatalog($db);
$hb=['id'=>'offer','sku'=>'Main-01','barcode'=>'4006381333931','sourceCatalogId'=>'HBCV001','title'=>'Sample','quantity'=>4,'saleActive'=>true];
$main=$catalog->ingest(2,'Hepsiburada',$hb);
$catalog->ingest(3,'Hepsiburada',[...$hb,'barcode'=>'5901234123457','sourceCatalogId'=>'HBCVOTHER']);
$ptt=['urunId'=>1,'urunAdi'=>'Sample','urunKodu'=>'PTT-Main-01','miktar'=>4,'aktif'=>true,
    'barkod'=>'PTT-009','ean'=>'4006381333931','gtin'=>'04006381333931'];
$source=InventoryCatalogPage::normalize('pttavm',[$ptt],0)['items'][0];
$member=$catalog->ingest(2,'PTT AVM',$source);
check($member!==$main,'A separate alias is required for this fixture.');
$db->run('INSERT INTO company_profiles(company_id,payload,version) VALUES(2,?,1)',
    [json_encode(['inventoryStockCodeIdentity'=>['members'=>[$member=>$main]]],JSON_THROW_ON_ERROR)]);
$db->run('UPDATE inventory_listings SET product_key=? WHERE company_id=2 AND product_key=?',[$main,$member]);
$db->run('UPDATE inventory_products SET image_url=? WHERE company_id=2 AND product_key=?',['inventory-image:'.str_repeat('a',48),$main]);
$read=new InventoryRead($db);
$before=$db->one('SELECT total_changes() n')['n'];
$page=$read->listing(2,filter:'all');
$detail=$read->productDetail(2,$member)['items'][0];
$codes=$detail['marketplaceIdentifiers'];
check($detail['key']===$main&&$page['total']===1&&$page['items'][0]['marketplaceIdentifiers']===$codes,'The merged product and the page use one card.');
check($codes===[
    ['provider'=>'Hepsiburada','sku'=>'Main-01','barcode'=>'4006381333931','ean'=>null,'gtin'=>null,'catalogId'=>'HBCV001'],
    ['provider'=>'PTT AVM','sku'=>'PTT-Main-01','barcode'=>'PTT-009','ean'=>'4006381333931','gtin'=>'04006381333931','catalogId'=>null],
],'One code set per listing, no shared SKU substitution, no foreign company identifiers.');
check(!isset($detail['marketplaceStocks'][0]['identifiers']),'Keep a single copy in responses.');
$redacted=InventoryPermissionPolicy::listing($page,['viewMarketplaceStocks'=>false]);
check(!isset($redacted['items'][0]['marketplaceIdentifiers']),'Inventory grant is required.');
$files=new FileCenterProducts($db);
check(!isset($files->listing(2,0)['items'][0]['marketplaceIdentifiers']),'File center defaults to no identifiers.');
check($files->listing(2,0,showIdentifiers:true)['items'][0]['marketplaceIdentifiers']===$codes,'File center has the same confirmed sources.');
$sales=(new SalesProductImages($db))->attach(2,'pttavm',[['sku'=>'PTT-Main-01','netCents'=>12345]]);
check(str_contains($sales[0]['imageUrl'],'productKey='.$main)&&$sales[0]['netCents']===12345,'Merged sales display the current photo and preserve history.');
check($db->one('SELECT total_changes() n')['n']===$before,'Reading codes cannot write stock or prices.');

$row=['provider'=>'n11','remote_id'=>'offer','sku'=>'Main-01'];
check(InventoryMarketplaceIdentifiers::observation(['barcode'=>'A:B#001','sku'=>'001'],'001','')===['barcode'=>'A:B#001'],'A nonstandard barcode can be displayed without becoming stock identity.');
check(InventoryMarketplaceIdentifiers::listing($row,['observedSellerSku'=>"Seller\t001"])['sku']==="Seller\t001",'Preserve source punctuation and tabs.');
check(InventoryMarketplaceIdentifiers::listing($row,['deleted'=>true])===null,'Omit deleted offers.');
check(InventoryMarketplaceIdentifiers::listing([...$row,'remote_id'=>'order-sku:9'],[])===null,'Order-only observations are not catalog rows.');
check(InventoryMarketplaceIdentifiers::listing([...$row,'provider'=>'Hepsiburada','sku'=>'HBCV001'],['sourceCatalogId'=>'HBCV001'])['sku']===null,'A catalog reference is not a seller SKU.');
check(InventoryMarketplaceIdentifiers::listing([...$row,'provider'=>'PTT AVM','remote_id'=>'25:VARIANT-1'],
    ['stockHasVariants'=>true,'sourceBarcode'=>'VARIANT-1','stockBarcode'=>'PARENT'])['barcode']==='VARIANT-1','Never substitute a parent barcode for a variant.');
check(InventoryMarketplaceIdentifiers::capture(['displayIdentifiers'=>['sku'=>'<script>','ean'=>['invalid'],'privateNote'=>'not visible','barcode'=>"A\nB"]])===[],'Reject control characters and unexpected values.');
$references=InventoryMarketplaceIdentifiers::mirakl(['product_sku'=>'Operator-001','product_references'=>[
    ['reference_type'=>'EAN','reference'=>'0001'],['reference_type'=>'EAN','reference'=>'0002'],['reference_type'=>'GTIN','reference'=>'00003']]]);
check($references===['catalogId'=>'Operator-001','gtin'=>'00003'],'Do not choose among ambiguous references.');
echo "Marketplace identifier checks passed.\n";

<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{ConnectionHealth,Database,InventorySchema,MarketplacePriceQueue,MarketplaceStockSchema,Repository};

function check(bool $ok,string $message):void
{
    if(!$ok)throw new RuntimeException($message);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$schema=file_get_contents(__DIR__.'/schema.sqlite.sql');
if($schema===false)throw new RuntimeException('SQLite test schema could not be read.');
$db->pdo->exec($schema);
InventorySchema::install($db);
MarketplaceStockSchema::installAccess($db);
MarketplaceStockSchema::install($db);
(new MarketplacePriceQueue($db))->install();
$company=(new Repository($db))->createCompany('Test mağazası');
$db->run('INSERT INTO marketplace_model_access VALUES(?,1)',[$company]);
$time=time()-120;
$fresh=gmdate('c',$time+90);
$db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(?,'integration_pazarama','{}',?)",[$company,$fresh]);
$db->run("INSERT INTO inventory_catalog_jobs(company_id,provider,last_success) VALUES(?,'pazarama',?)",[$company,$fresh]);
$health=new ConnectionHealth($db);
$read=static fn():array=>array_column($health->report(['id'=>1,'role'=>'admin'],0,$company)['items'],null,'channel')['Pazarama'];
$cancel='Kullanıcı isteğiyle fiyat gönderimi durduruldu.';
$add=static function(string $request,int $created,string $state,?string $receipt,?string $message)use($company,$db):void{
    $db->run("INSERT INTO marketplace_price_jobs(company_id,request_id,listing_key,product_key,provider,sku,remote_id,
        price,actor_id,connection_version,state,due,created,receipt,message)
        VALUES(?,?,'listing','product','pazarama','sku','remote',4900,1,1,?,0,?,?,?)",
        [$company,$request,$state,$created,$receipt,$message]);
};
$add('cancel-null',$time+2,'failed',null,$cancel);
$add('cancel-empty',$time+2,'failed','',$cancel);
check($read()['updateResult']===null,'An unsent cancellation must not count as a price failure or success.');
$db->run("INSERT INTO marketplace_stock_requests(company_id,request_id,product_key,listing_key,sku,remote_id,
    quantity,source_quantity,connection_version,request_hash,state,receipt_id,actor_id,created,updated)
    VALUES(?,'pilot:pazarama:stock','product','listing','sku','remote',4,4,1,'hash','succeeded','stock-1',1,?,?)",
    [$company,$fresh,$fresh]);
$stock=$read();
check($stock['updateResult']==='stock_only'&&$stock['updateOperations']===['stock'=>'succeeded','price'=>'unverified'],
    'Successful stock cannot confirm a cancelled price.');
check(($stock['marketplaceReadAt']??null)===$fresh,'A valid catalogue read remains current.');
$add('previous-error',$time,'failed',null,null);
check($read()['updateResult']==='error','A later cancellation must not hide an earlier failure with no message.');
$add('same-second',$time+2,'succeeded','price-1',null);
check($read()['updateResult']==='ready','An acknowledged price at the same timestamp remains visible.');
$add('with-receipt',$time+3,'failed','price-2',$cancel);
check($read()['updateResult']==='error','A failed job with a receipt is not an unsent cancellation.');
$add('older-success',$time+4,'succeeded','price-3',null);
$add('similar',$time+5,'failed','',$cancel.' ');
check($read()['updateResult']==='error','Message comparison must be exact, including trailing spaces.');
$add('unknown',$time+6,'uncertain',null,$cancel);
check($read()['updateOperations']['price']==='uncertain','Uncertain operations retain their original state.');
$add('checking',$time+7,'checking',null,$cancel);
check($read()['updateResult']==='updating','An ongoing verification is not a cancellation.');
$db->run("UPDATE inventory_catalog_jobs SET last_success=? WHERE company_id=?", [gmdate('c',time()-1900),$company]);
check(!isset($read()['marketplaceReadAt']),'Stale catalogue data must not look current.');
$history=$db->all("SELECT state,receipt,message FROM marketplace_price_jobs WHERE request_id LIKE 'cancel-%' ORDER BY request_id");
check($history===[['state'=>'failed','receipt'=>'','message'=>$cancel],['state'=>'failed','receipt'=>null,'message'=>$cancel]],
    'Connection health must leave the price history untouched.');
echo "Fiyat gönderimi iptal kayıtları ve gerçek hata ayrımı doğrulandı.\n";

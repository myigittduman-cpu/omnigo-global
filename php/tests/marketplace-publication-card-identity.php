<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{Database,DirectMarketplaceStore,DirectMarketplaceSyncAdapter,InventoryImageFile,InventoryListingPrefill,
    InventoryMarketplaceStatus,InventoryProductContent,InventoryProgress,InventorySchema,MarketplacePublicationBatch,MarketplacePublicationQueue};

function check(bool $ok,string $message):void
{
    if(!$ok)throw new RuntimeException($message);
}

function blocked(callable $action):void
{
    try{$action();}catch(DomainException|InvalidArgumentException|OutOfBoundsException){return;}
    throw new RuntimeException('An unverified listing was accepted.');
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'FIESTA ANKASTRE'),(2,'TERZİOĞLU SHOP'),(3,'Vizyona')");
$key=hash('sha256','card');
$merged=hash('sha256','merged');
$linked=hash('sha256','linked');
$other=hash('sha256','other');
$now=time();
$stamp=gmdate('c',$now);
$ean='4006381333931';
foreach([1,2,3] as $company){
    foreach(['hepsiburada'=>'Hepsiburada','n11'=>'n11','pazarama'=>'Pazarama','pttavm'=>'PTT AVM'] as $id=>$label){
        $db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(?,'channels',?,?),(?,?,'{}',?)",
            [$company,json_encode(['name'=>$label,'status'=>'active','selected'=>true]),$stamp,$company,'integration_'.$id,gmdate('c',$now-300)]);
        $db->run('INSERT INTO inventory_catalog_jobs(company_id,provider,last_success) VALUES(?,?,?)',[$company,$id,$stamp]);
        InventoryProgress::recordVerifiedPass($db,$company,$id,$now-120,$now);
    }
    foreach([$key=>'S-1',$merged=>'S-1',$linked=>'S-3',$other=>'S-4'] as $id=>$sku){
        $db->run("INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,updated)
            VALUES(?,?,'Product',?,?, '',?)",[$company,$id,$sku,$sku==='S-1'?$ean:'',$stamp]);
    }
}
$db->run('INSERT INTO company_profiles(company_id,payload) VALUES(1,?)',
    [json_encode(['inventoryStockCodeIdentity'=>['members'=>[$merged=>$key]]],JSON_THROW_ON_ERROR)]);
$db->run("INSERT INTO inventory_links(company_id,product_key,provider,source_product,match_code,state,reason,requested_at)
    VALUES(1,?,'n11',?,'S-3','active','',?)",[$key,$linked,$stamp]);
$add=static function(string $provider,string $card,string $sku,string $listing,int $qty,array $fields)use($db,$stamp):void{
    $db->run('INSERT INTO inventory_listings(company_id,provider,listing_key,remote_id,product_key,sku,evidence,source_quantity,observed_at)
        VALUES(1,?,?,?,?,?,?,?,?)',[$provider,$listing,$listing,$card,$sku,json_encode($fields,JSON_THROW_ON_ERROR),$qty,$stamp]);
};
$proof=['sourceTitle'=>'Current product','sourceBarcode'=>$ean,'identityVerified'=>true,'saleActive'=>1,'offerPriceCents'=>14000];
$add('Hepsiburada',$merged,'S-1','active',6,$proof);
$add('Hepsiburada',$key,'S-1','closed',0,[...$proof,'saleActive'=>0,'offerPriceCents'=>100]);
$add('n11',$linked,'S-3','manual',1,[]);
$add('Pazarama',$other,'S-4','different',1,[]);
$add('PTT AVM',$key,'S-1','order-sku:old',1,[]);
$queue=new MarketplacePublicationQueue($db,static function(){throw new RuntimeException('No live connection expected.');});
$content=new InventoryProductContent($db,new InventoryImageFile(sys_get_temp_dir()));
$batch=new MarketplacePublicationBatch($db,$queue,$content);
$card=InventoryProductContent::product($db,1,$key);
$input=['version'=>0,'channels'=>array_map(static fn($id)=>['provider'=>$id],['hepsiburada','n11','pazarama','pttavm']),'confirmed'=>true];
$read=static fn()=>(new InventoryListingPrefill($db))->read(1,$merged,$content->configuration(1,$merged),'hepsiburada','pazarama');
$before=$db->one('SELECT total_changes() n');
$prefill=$read();
check($prefill['quantity']===6&&$prefill['priceCents']===14000,'Only the active, identity-matched offer can populate a draft.');
check($db->one('SELECT total_changes() n')===$before,'Reading prefill must never write.');
$db->run("UPDATE inventory_listings SET evidence=? WHERE listing_key='closed'",[json_encode([...$proof,'saleActive'=>0,'sourceBarcode'=>'5901234123457'])]);
blocked($read);
$db->run("DELETE FROM inventory_listings WHERE listing_key='closed'");
foreach([false,true] as $submit){
    $result=$batch->run(1,$card,1,$input,$submit);
    check(array_column($result['rows'],'state')===['existing','existing','blocked','blocked'],
        'Merged and linked seller offers must count. Other products and order-only references must not count.');
}
check(!$batch->status(1,$card)['rows'],'Duplicate prevention must not issue a new request.');
check(array_column($batch->run(2,$card,1,$input,false)['rows'],'state')===array_fill(0,4,'blocked'),'Seller data leaked between stores.');
blocked(fn()=>$batch->run(3,$card,1,$input,true));
blocked(fn()=>$batch->run(1,[...$card,'barcode'=>'5901234123457'],1,$input,true));
blocked(fn()=>$batch->run(1,$card,1,[...$input,'channels'=>[['provider'=>'shopify']]],true));
$db->run("INSERT INTO marketplace_publications(company_id,provider,barcode,product_key,actor_id,connection_version,payload,state,receipt,due,created)
    VALUES(1,'pazarama',?,?,1,1,'{}','waiting','pending-test',?,?)",[$ean,$merged,$now,$now]);
$retry=$batch->run(1,$card,1,$input,true);
check($retry['rows'][2]['state']==='waiting'&&$retry['rows'][2]['receipt']==='pending-test','A merged job must not be replayed.');
check($batch->status(1,$card)['rows'][0]['receipt']==='pending-test'&&!$batch->status(2,$card)['rows'],'Only the owning store may read the original request.');

// An explicit listing preparation can use Fiesta's visible pilot. Normal reporting keeps its original scope.
$configuration=$content->configuration(1,$key);
$configuration['channels'][]=['id'=>'teknosa','label'=>'Teknosa'];
$file=tempnam(sys_get_temp_dir(),'listing-pilot-');
if($file===false)throw new RuntimeException('Unable to prepare temporary fixture.');
try{
    if(file_put_contents($file,random_bytes(32))!==32)throw new RuntimeException('Unable to store temporary fixture.');
    $store=new DirectMarketplaceStore($db,$file);
    $db->run("INSERT INTO users VALUES(1,'admin@example.test','Admin','x','admin',NULL)");
    $store->save(1,'teknosa',0,['storeName'=>'Fixture','shopId'=>'123'],['id'=>1],'Fixture');
    $db->run("INSERT INTO inventory_catalog_jobs(company_id,provider,last_success) VALUES(1,'teknosa',?)",[$stamp]);
    $state=['lastCompletedAt'=>$stamp,'catalogPassStartedAt'=>$now-120,'connectionVersion'=>1,'catalogFullCoverage'=>false];
    $stateKey=DirectMarketplaceSyncAdapter::stateKey(1,'teknosa','stock');
    $db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,?)',
        [$stateKey,json_encode($state,JSON_THROW_ON_ERROR),$now]);
    $details=new InventoryMarketplaceStatus($db,$store);
    $prefill=new InventoryListingPrefill($db,$store);
    $prepare=static fn(int $company=1)=>$prefill->read($company,$key,$configuration,'hepsiburada','teknosa');
    check(!isset($details->card(1,$key)['markets']['Teknosa']),'Reporting visibility must remain unchanged.');
    blocked($prepare);
    $state['catalogFullCoverage']=true;
    $db->run('UPDATE application_preferences SET preference_value=? WHERE preference_key=?',[json_encode($state,JSON_THROW_ON_ERROR),$stateKey]);
    check($prepare()['quantity']===6,'A complete, current scan can establish the absence of a Teknosa offer.');
    blocked(fn()=>$prepare(2));
    $add('Teknosa',$merged,'S-1','tek-1',3,$proof);
    blocked($prepare);
    $db->run("DELETE FROM marketplace_publications WHERE company_id=1 AND provider='pazarama' AND receipt='pending-test'");
    check($prefill->read(1,$key,$configuration,'teknosa','pazarama')['quantity']===3,'The explicit source must supply its own current stock.');
    $state['connectionVersion']=2;
    $db->run('UPDATE application_preferences SET preference_value=? WHERE preference_key=?',[json_encode($state,JSON_THROW_ON_ERROR),$stateKey]);
    blocked(fn()=>$prefill->read(1,$key,$configuration,'teknosa','pazarama'));
    $store->save(1,'teknosa',1,['hidden'=>true],['id'=>1],'Fixture');
    check(!isset($details->card(1,$key,true)['markets']['Teknosa']),'Hidden Teknosa stores must stay hidden.');
    blocked($prepare);
}finally{
    unlink($file);
}
echo "Merged listing identity, pilot coverage and channel isolation passed.\n";

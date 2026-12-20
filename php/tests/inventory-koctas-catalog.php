<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,InventoryCommonStock,InventoryImageFile,InventoryMarketplaceStatus,InventoryProductContent,
    InventoryProgress,InventorySchema,InventorySourceStock,MarketplacePublicationBatch,MarketplacePublicationQueue};

function check(bool $ok,string $message):void {if(!$ok)throw new RuntimeException($message);}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
MarketplacePublicationQueue::install($db);
$now=time();
$stamp=gmdate('c',$now);
$key=hash('sha256','TEST-1');
$db->run("INSERT INTO companies VALUES(1,'FIESTA ANKASTRE'),(2,'Other')");
$db->run("INSERT INTO users VALUES(1,'admin@example.test','Admin','x','admin',NULL)");
$db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(1,'integration_koctas','{}',?),(1,'channels',?,?)",
    [gmdate('c',$now-400),json_encode(['name'=>'Koçtaş','status'=>'active','selected'=>true],JSON_THROW_ON_ERROR),$stamp]);
$db->run("INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,updated)
    VALUES(1,?,'Test product','TEST-1','8421152151167','',?)",[$key,$stamp]);
$db->run("INSERT INTO inventory_catalog_jobs(company_id,provider,last_success) VALUES(1,'koctas',?)",[$stamp]);
InventoryProgress::recordVerifiedPass($db,1,'koctas',$now-120,$now);
$add=static function(string $remote,?int $qty,string $provider='Koçtaş',int $age=0)use($db,$key,$now):void{
    $proof=['identityVerified'=>true,'sourceTitle'=>'Preserve catalogue data','saleActive'=>$qty===null?null:1];
    $db->run("INSERT INTO inventory_listings(company_id,provider,listing_key,remote_id,product_key,sku,evidence,source_quantity,observed_at)
        VALUES(1,?,?,?,?,'TEST-1',?,?,?)",[$provider,hash('sha256',$remote),$remote,$key,json_encode($proof,JSON_THROW_ON_ERROR),$qty,gmdate('c',$now-$age)]);
};
$placeholder='catalog-koctas:'.hash('sha256','original');
$add($placeholder,null,age:3600);
$source=new InventorySourceStock($db);
$status=new InventoryMarketplaceStatus($db);
$queue=new MarketplacePublicationQueue($db);
$content=new InventoryProductContent($db,new InventoryImageFile(dirname(__DIR__).'/storage/inventory-images'));
$batch=new MarketplacePublicationBatch($db,$queue,$content);
$card=InventoryProductContent::product($db,1,$key);
$preview=static fn()=>$batch->run(1,$card,1,['version'=>0,'channels'=>[['provider'=>'koctas']]],false)['rows'][0];
check(!$source->forKeys(1,[$key]),'A catalogue reference has no seller stock.');
check(!$status->card(1,$key)['markets']['Koçtaş']['offers'],'A reference alone cannot be a seller offer.');
check($preview()['state']==='blocked'&&$queue->status(1,$key,'koctas')===null,'A missing draft is not an existing or queued offer.');

$add('1234',4);
$stocks=$source->forKeys(1,[$key],includeIdentifiers:true)[$key];
check(count($stocks)===1&&$stocks[0]['quantity']===4,'Exactly one seller stock entry is expected.');
$market=$status->card(1,$key)['markets']['Koçtaş'];
check($market['status']==='active'&&count($market['offers'])===1,'Old catalogue data must not cause an offer conflict.');
check($preview()['state']==='existing','An actual offer must still block duplicate publication.');
$change=['listing'=>'1234','changes'=>['quantity'=>['before'=>5,'after'=>4]]];
$db->run("INSERT INTO audit(company_id,action,after_value,created) VALUES(1,'catalog_observed:Koçtaş',?,?)",
    [json_encode($change,JSON_THROW_ON_ERROR),$stamp]);
$pending=['product_key'=>$key,'provider'=>'Koçtaş','observed_after'=>$now-5,'next_run'=>0,'event_from'=>$now-10,'movement'=>-1];
$common=new InventoryCommonStock($db);
check($common->sourceQuantity(1,$pending)===4,'One sale reduces stock once despite an old reference on the same SKU.');
$add('1235',3);
check($common->sourceQuantity(1,$pending)===null,'Multiple real offers must remain ambiguous.');
check($status->card(1,$key)['markets']['Koçtaş']['status']==='conflict','Conflicting real offers remain visible.');
$add($placeholder,null,'n11');
$add('catalog-koctas:invalid',null);
$add('catalog-koctas:'.hash('sha256','quantity'),0);
check(count($source->forKeys(1,[$key])[$key])===5,'Other providers, malformed references and zero quantities are preserved.');
$saved=$db->one("SELECT evidence FROM inventory_listings WHERE company_id=1 AND provider='Koçtaş' AND remote_id=?",[$placeholder]);
check(json_decode($saved['evidence'],true,16,JSON_THROW_ON_ERROR)['sourceTitle']==='Preserve catalogue data','Catalogue metadata was lost.');
echo "Koctas catalogue and seller offer separation passed.\n";

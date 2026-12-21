<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{AuditLookupSchema,Database,HttpError,InventoryMarketplaceChanges,InventoryRoutes,InventorySchema,MarketplaceCatalogChanges,Security};
function check(bool $valid,string $why):void{if(!$valid)throw new RuntimeException($why);}
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
AuditLookupSchema::install($db);
$db->run("INSERT INTO companies VALUES(2,'Fixture'),(3,'Other')");
$db->run("INSERT INTO users VALUES(1,'admin@example.test','Admin','x','admin',NULL),(2,'client@example.test','Client','x','client',2)");
$at=gmdate('c',time()-86400);
foreach(['hepsiburada'=>'Hepsiburada','n11'=>'n11','pazarama'=>'Pazarama','idefix'=>'idefix'] as $code=>$label){
    $db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(2,'channels',?,?),(2,?,'{}',?)",
        [json_encode(['name'=>$label,'status'=>'active','selected'=>true,'hidden'=>$code==='idefix']),$at,'integration_'.$code,$at]);
}
$key=hash('sha256','primary');$alias=hash('sha256','alias');
$db->run("INSERT INTO company_profiles(company_id,payload,version) VALUES(2,?,1)",
    [json_encode(['inventoryStockCodeIdentity'=>['members'=>[$alias=>$key]]])]);
$db->run("INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,updated) VALUES(2,?,'Ürün','ST-2','1234','',?)",[$key,$at]);
$db->run("INSERT INTO inventory_listings(company_id,provider,listing_key,remote_id,product_key,sku,evidence,source_quantity,observed_at)
    VALUES(2,'Hepsiburada','first','id-1',?,'ST-2','{}',2,?),(2,'n11','second','id-2',?,'ST-2','{}',2,?)",[$alias,$at,$key,$at]);
$add=function(string $name,array $changes,string $listing='id-1',string $status='changed',int $company=2,string $prefix='catalog_observed:')use($db,$at):void{
    $data=['provider'=>$name,'sku'=>'ST-2','title'=>'Ürün '.$listing,'listing'=>$listing,'status'=>$status,'changes'=>$changes,'reason'=>'do not disclose'];
    $db->run("INSERT INTO audit(company_id,action,after_value,created) VALUES(?,?,?,?)",[$company,$prefix.$name,json_encode($data),$at]);
};
$quantity=['quantity'=>['before'=>4,'after'=>0]];
for($i=0;$i<11;++$i)$add('n11',$quantity,'old-'.$i);
$add('Pazarama',['saleActive'=>['before'=>null,'after'=>true]]);
$add('Pazarama',['saleActive'=>['before'=>1,'after'=>null]]);
$add('Pazarama',['saleActive'=>['before'=>false,'after'=>true]]);
$add('Hepsiburada',['catalogPresent'=>['before'=>true,'after'=>false]],'id-1','removed',2,'catalog_readback:');
$removedId=(int)$db->pdo->lastInsertId();
$add('n11',[],'id-2','resolved');
$add('n11',[],'id-2','review');
$add('n11',['offerPriceCents'=>['before'=>null,'after'=>12995]],'id-2');
$priceId=(int)$db->pdo->lastInsertId();
$source=['id'=>'id-1','title'=>'Süzgeçli %100 evye','sku'=>'ST-2','quantity'=>5,'saleActive'=>true,'offerPriceCents'=>123456,
    'imageCandidates'=>['https://private.invalid/secret?token=key'],'sourceContent'=>['description'=>'private','category'=>'Evye','images'=>['private']]];
(new MarketplaceCatalogChanges($db))->record(2,'Hepsiburada',$source,null,null);
foreach(['idefix','Shopify','Teknosa','Trendyol'] as $hidden)$add($hidden,$quantity);
$add('Hepsiburada',$quantity,'other','changed',3);
$add('Hepsiburada',['privateToken'=>['before'=>'','after'=>'do not disclose']]);
$db->run("INSERT INTO audit(company_id,action,after_value,created) VALUES(2,'catalog_observed:n11','{bad json',?),(2,'catalog_observed:n11','[]',?)",[$at,$at]);
$history=new InventoryMarketplaceChanges($db);
$before=$db->one('SELECT total_changes() n');
$first=$history->listing(2,[],true);
$second=$history->listing(2,['page'=>'1'],true);
$wide=$history->listing(2,['pageSize'=>'20'],true);
check(count($wide['items'])===17&&!$wide['hasMore'],'Larger pages retain all visible changes');
check(count($first['items'])===10&&$first['hasMore']&&$second['page']===1&&!$second['hasMore']&&count($second['items'])===7,'Paginate all valid events and exclude hidden channels');
$entry=$first['items'][0];
check($entry['status']==='added'&&$entry['provider']==='Hepsiburada'&&$entry['title']===$source['title'],'Read existing audit writer');
$details=array_column($entry['changes'],'after','field');
check($details['Stok adedi']==='5 adet'&&$details['Satış fiyatı']==='1.234,56 ₺'&&$details['Satış durumu']==='Açık','Readable current values');
check(isset($details['Kategori'],$details['Açıklama'])&&$details['Görseller']==='1 görsel','Category, description and media changes');
check(!preg_match('/[a-f0-9]{64}|private|do not disclose|token/i',json_encode($first)),'No content hashes, reasons, media URLs or unknown fields');
$card=$history->listing(2,['key'=>$key],true);
check(array_column($card['items'],'status')===['added','changed','review','resolved','removed'],'Only matching provider/listing pairs, including aliases and readbacks');
check($card['items'][4]['changes'][0]['after']==='Katalogdan çıkarıldı','Human-readable removal');
check($history->listing(2,['key'=>hash('sha256','other')],true)['items']===[],'No fallback to unrelated cards');
check($history->listing(2,['key'=>$alias],true)['items']===[],'A retired alias cannot substitute for its visible primary card');
check(count($history->listing(2,['provider'=>'Pazarama'],true)['items'])===1,'No false sale transitions between partial scans');
check(count($history->listing(2,['query'=>'SÜZGEÇLİ %100'],true)['items'])===1&&$history->listing(2,['query'=>'_'],true)['items']===[],'Turkish text and literal wildcards');
$hiddenPrices=$history->listing(2,['key'=>$key],false);
check(count($hiddenPrices['items'])===4&&!str_contains(json_encode($hiddenPrices,JSON_UNESCAPED_UNICODE),'Satış fiyatı'),'Redact sales values and skip price-only changes');
check($db->one('SELECT total_changes() n')===$before,'Read-only history');
$audit=new MarketplaceCatalogChanges($db);
$metadata=['identityVerified'=>true,'sourceTitle'=>'Ürün','metadataContent'=>['category'=>'Coffee','description'=>'private']];
$audit->metadata(2,['remote_id'=>'id-1','sku'=>'ST-2'], $metadata, array_replace($metadata,['metadataContent'=>['category'=>'Kitchen','description'=>'private changed']]));
$supplement=$history->listing(2,['provider'=>'Hepsiburada','key'=>$key],true)['items'][0];
check($supplement['status']==='changed'&&in_array('Kategori',array_column($supplement['changes'],'field'),true)
    &&str_contains(json_encode($supplement,JSON_UNESCAPED_UNICODE),'Değişti')&&!preg_match('/private|[a-f0-9]{64}/',json_encode($supplement)),'Metadata readback hides content hashes');
for($i=0;$i<11;++$i)$add('Hepsiburada',$quantity);
$notice=['key'=>$key,'provider'=>'Hepsiburada','auditId'=>(string)$removedId];
$opened=$history->listing(2,$notice,true);
$older=$history->listing(2,$notice+['page'=>1],true);
check($opened['items'][0]['highlighted']&&$opened['items'][0]['status']==='removed'&&$opened['hasMore'],'Pin the notified event ahead of newer pages');
$statuses=array_column([...$opened['items'],...$older['items']],'status');
check(count($statuses)===14&&array_count_values($statuses)['removed']===1&&!$older['hasMore'],'No duplicate or skipped rows across pages');
foreach([['key'=>hash('sha256','not-linked')],['provider'=>'n11'],['auditId'=>$priceId]] as $other)
    check(!array_column($history->listing(2,$other+$notice,true)['items'],'highlighted'),'Do not substitute a different card, provider or audit');
check(!array_column($history->listing(2,['provider'=>'n11','auditId'=>$priceId]+$notice,false)['items'],'highlighted'),'Keep price-only events private');
$routes=new InventoryRoutes($db,new Security($db,[]));
$client=['id'=>2,'role'=>'client','company_id'=>2];$admin=['id'=>1,'role'=>'admin'];
foreach([[$client,'GET',[],403],[$client,'GET',['company'=>3],403],[$admin,'POST',[],405],[$admin,'GET',['provider'=>'Shopify'],400],
    [$admin,'GET',['auditId'=>1],400],[$admin,'GET',['auditId'=>0]+$notice,400],[$admin,'GET',['page'=>-1],400],[$admin,'GET',['key'=>[]],400],[$admin,'GET',['provider'=>'idefix'],400]] as [$user,$method,$fields,$expected]){
    $_GET=$fields+['company'=>2];
    try{$routes->handle('/api/inventory/marketplace-changes',$method,$user);throw new RuntimeException('Expected route rejection');}
    catch(HttpError $error){check($error->getCode()===$expected,'HTTP '.$expected.' expected, got '.$error->getCode());}
}
echo "Inventory marketplace changes passed\n";

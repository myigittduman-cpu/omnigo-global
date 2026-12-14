<?php
declare(strict_types=1);

require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{BackupFiles,Database,InventoryCategories,InventoryImageFile,InventoryListingDelivery,InventoryManual,InventoryProductContent,
    InventoryProductSource,InventoryPublicationProfile,InventorySchema,MarketplacePublicationBatch,MarketplacePublicationQueue,TrendyolListingPublication};

function check(bool $condition,string $message):void
{
    if(!$condition)throw new RuntimeException($message);
}

function rejects(callable $action,string $class):void
{
    try{$action();}
    catch(Throwable $failure){check($failure instanceof $class,$failure->getMessage());return;}
    throw new RuntimeException('The operation should have failed.');
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'Başka mağaza'),(2,'FIESTA ANKASTRE')");
$db->run("INSERT INTO users VALUES(1,'admin@example.test','Yetkili','x','admin',NULL)");
$db->run("INSERT INTO inventory_jobs(company_id,enabled) VALUES(2,1)");
foreach(['trendyol','n11'] as $provider)
    $db->run('INSERT INTO records(company_id,kind,payload,updated) VALUES(2,?,?,?)',['integration_'.$provider,'{}',gmdate('c')]);
$category=(new InventoryCategories($db))->save(2,['name'=>'Mutfak']);
$manual=new InventoryManual($db);
$publication=['active'=>false,'productType'=>'standard','quantity'=>3,'vatRate'=>20,'purchaseCents'=>null,
    'criticalPriceCents'=>150000,'providers'=>['trendyol'],'prices'=>['trendyol'=>175000]];
$request=['title'=>'Örnek detaylı ürün','sku'=>'TEST-DETAIL-1','barcode'=>'8421152151167','brand'=>'Örnek marka',
    'categoryId'=>$category['id'],'connect'=>false,'quantity'=>null,'requestId'=>'11111111-2222-4333-8444-555555555555',
    'descriptions'=>['Ana açıklama','','','','',''],'details'=>['origin'=>'TR','hsCode'=>'123456789012','secondarySubtitle'=>'Ek başlık'],
    'publication'=>$publication];
$created=$manual->create(2,$request,1);
$key=$created['key'];
check($manual->create(2,$request,1)['replayed']&&$created['quantity']===null,'Creation replay must preserve the marketplace stock model.');
check((int)$db->one('SELECT COUNT(*) AS n FROM inventory_products WHERE company_id=2')['n']===1,'One request creates exactly one stock card.');
rejects(fn()=>$manual->create(1,[...$request,'quantity'=>0],1),DomainException::class);
rejects(fn()=>$manual->create(2,[...$request,'publication'=>[...$publication,'providers'=>['shopify']]],1),InvalidArgumentException::class);

$folder=sys_get_temp_dir().'/omnigo-detailed-product-'.bin2hex(random_bytes(8));
try{
    $content=new InventoryProductContent($db,new InventoryImageFile($folder));
    $image=file_get_contents(dirname(__DIR__,2).'/public/assets/app-192.png');
    $upload='8017ba6f-4ec9-4df4-90b5-59fa5f94dae1';
    $saved=$content->update(2,$key,1,null,[],$image,$upload);
    $same=$content->update(2,$key,1,null,[],$image,$upload);
    check($same===$saved&&count($same['images'])===1,'An upload retry must not create a duplicate photo, even with the old version.');
    $values=$content->configuration(2,$key)['publicationProduct'];
    check($values['profile']['quantity']===3&&$values['details']['secondarySubtitle']==='Ek başlık'&&$values['description']==='Ana açıklama',
        'Common defaults must remain attached to the stock card.');
    $draft=['provider'=>'trendyol','title'=>'Örnek detaylı ürün','description'=>'Ana açıklama','categoryId'=>'123','brandId'=>'42',
        'quantity'=>3,'vatRate'=>20,'priceCents'=>175000,'submissionFields'=>['origin'=>'TR','images'=>['https://example.test/image.jpg']]];
    $config=$content->configure(2,$key,['version'=>$same['version'],'section'=>'listingDraft','draft'=>$draft]);
    $configuration=static fn($company)=>['enabled'=>true,'supplierId'=>'42','apiKey'=>'fixture','apiSecret'=>'fixture'];
    $transport=static function(){throw new RuntimeException('Queueing must not contact a marketplace.');};
    $queue=new MarketplacePublicationQueue($db,$configuration,new TrendyolListingPublication($transport));
    $batch=new MarketplacePublicationBatch($db,$queue,$content);
    $card=InventoryProductContent::product($db,2,$key);
    $submit=['confirmed'=>true,'channels'=>[['provider'=>'trendyol']],'version'=>$config['version']];
    $blocked=$batch->run(2,$card,1,$submit,true);
    check($blocked['rows'][0]['state']==='blocked'&&$queue->status(2,$key,'trendyol')===null,'A passive product must never queue remotely.');
    $active=$content->configure(2,$key,['version'=>$config['version'],'section'=>'publicationSettings','active'=>true,'providers'=>['trendyol']]);
    $profile=$active['publicationProduct']['profile'];
    rejects(fn()=>InventoryPublicationProfile::requireChannel($profile,'n11',$draft),DomainException::class);
    rejects(fn()=>InventoryPublicationProfile::requireChannel($profile,'trendyol',[...$draft,'quantity'=>2]),DomainException::class);
    rejects(fn()=>InventoryPublicationProfile::requireChannel($profile,'trendyol',[...$draft,'priceCents'=>149999]),DomainException::class);
    $sent=$batch->run(2,$card,1,[...$submit,'version'=>$active['version']],true);
    check($sent['rows'][0]['state']==='queued'&&$queue->status(2,$key,'n11')===null,'Only the selected authorized channel should queue.');
    $repeat=$batch->run(2,$card,1,[...$submit,'version'=>$active['version']],true);
    check($repeat['rows'][0]['state']==='queued'&&$queue->status(2,$key,'trendyol')['state']==='queued','Repeating the action must reuse the job.');
}finally{
    BackupFiles::removeStaging($folder);
}

$json=['@graph'=>[['@type'=>'Product','name'=>'Televizyon','sku'=>'TEST-TV','description'=>'<p>Ürün açıklaması</p>',
    'brand'=>['name'=>'Örnek marka'],'gtin13'=>'8421152151167','offers'=>['priceCurrency'=>'TRY','price'=>'1750.25'],
    'image'=>['https://cdn.dsmcdn.com/sample.jpg','https://127.0.0.1/private.jpg']]]];
$parsed=InventoryProductSource::parse('<script type="application/ld+json">'.json_encode($json,JSON_THROW_ON_ERROR).'</script>');
check($parsed['values']['description0']==='Ürün açıklaması'&&$parsed['sourceSku']==='TEST-TV'&&$parsed['priceCents']===175025&&
    $parsed['images']===['https://cdn.dsmcdn.com/sample.jpg'],'Only public product fields and approved image hosts are imported.');
rejects(fn()=>(new InventoryProductSource())->read('https://www.n11.com@127.0.0.1/private'),InvalidArgumentException::class);
rejects(fn()=>InventoryProductSource::parse('<html>no product</html>'),DomainException::class);
$templates=InventoryListingDelivery::templates('<Envelope><Body><GetShipmentTemplateListResponse><result><status>success</status></result>'.
    '<shipmentTemplates><shipmentTemplate><templateName>Merkez</templateName></shipmentTemplate></shipmentTemplates>'.
    '</GetShipmentTemplateListResponse></Body></Envelope>');
check($templates===[['value'=>'Merkez','label'=>'Merkez']],'The n11 SOAP response must produce the provider’s template name.');
echo "Fiesta: detailed product, gallery replay, provider selection, queue isolation and source parsing verified.\n";

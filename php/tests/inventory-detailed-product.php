<?php
declare(strict_types=1);

require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{BackupFiles,Database,InventoryCategories,InventoryImageFile,InventoryListingDelivery,InventoryManual,InventoryProductContent,
    InventoryProductSource,InventoryPublicationProfile,InventorySchema,MarketplacePublicationBatch,MarketplacePublicationQueue,MarketplacePrice,TrendyolListingPublication,
    InventoryDescriptionMarkup,InventoryExchangeRate,N11ListingPublication,N11PublicationCatalog,HepsiburadaListingPublication};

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
$priceProfile=InventoryPublicationProfile::normalize([...$publication,'active'=>true,'currency'=>'EUR','rateUnits'=>36412300,
    'purchaseCents'=>200,'criticalPriceCents'=>800,'prices'=>['n11'=>1000],'n11Discount'=>['type'=>'percent','value'=>1500],
    'providers'=>['n11']],[['id'=>'n11']]);
check($priceProfile['purchaseCents']===7282&&$priceProfile['prices']['n11']===36412&&
    $priceProfile['priceInput']['prices']['n11']===1000,'FX amounts should convert once and keep their original values.');
check(InventoryPublicationProfile::normalize([...$priceProfile,...$priceProfile['priceInput']],[['id'=>'n11']])===$priceProfile,
    'A platform setting change must not convert TRY twice.');
check(N11ListingPublication::discountedPrice(36412,$priceProfile['n11Discount'])===30950&&
    N11ListingPublication::discountedPrice(200000,['type'=>'amount','value'=>10000])===190000&&
    N11ListingPublication::discountedPrice(200000,['type'=>'sale_price','value'=>180000])===180000,'All three n11 discount inputs are applied.');
rejects(fn()=>N11ListingPublication::discountedPrice(100,['type'=>'amount','value'=>100]),InvalidArgumentException::class);
rejects(fn()=>InventoryPublicationProfile::requireChannel([...$priceProfile,'criticalPriceCents'=>34000],'n11',
    ['quantity'=>3,'priceCents'=>36412]),DomainException::class);
$date=(new DateTimeImmutable('today',new DateTimeZone('Europe/Istanbul')))->format('d.m.Y');
$quote=InventoryExchangeRate::parse('<Tarih_Date Tarih="'.$date.'"><Currency CurrencyCode="JPY"><Unit>100</Unit>'.
    '<ForexSelling>29.2851</ForexSelling></Currency></Tarih_Date>','JPY');
check($quote['rateUnits']===292851,'Convert the TCMB quote per single unit before rounding.');
$markup=InventoryDescriptionMarkup::clean('<p style="text-align:center;color:#123968;position:fixed" onclick="alert(1)">Ürün'.
    '<a href="javascript:alert(1)"> bağlantısı</a><img src="https://example.test/photo.jpg" onerror="alert(1)">.'.
    '<script>alert(1)</script></p>');
check($markup==='<p style="text-align:center;color:#123968">Ürün<a> bağlantısı</a><img src="https://example.test/photo.jpg" alt="">.</p>',
    'Preserve safe formatting and strip executable content.');

$barcode='8421152151167';
$catalogXml='<Envelope><Body><SearchCatalogResponse><result><status>success</status></result><searchResponses><searchResponse>'.
    '<searchRequest><usc>'.$barcode.'</usc></searchRequest><products><product><catalogId>42</catalogId><categoryId>51</categoryId>'.
    '<productTitle>Örnek ürün</productTitle></product></products></searchResponse></searchResponses></SearchCatalogResponse></Body></Envelope>';
check(N11PublicationCatalog::parse($catalogXml,$barcode)[0]['id']==='42'&&N11PublicationCatalog::parse($catalogXml,'4006381333931')===[],
    'An unrelated barcode response cannot supply a catalogue match.');
$n11Posted=[];
$n11=new N11ListingPublication(function($method,$url,$headers,$body)use(&$n11Posted){
    if($method==='GET')return ['status'=>200,'body'=>'{"totalElements":0,"totalPages":0,"content":[]}'];
    $n11Posted[]=json_decode($body,true,32,JSON_THROW_ON_ERROR);
    return ['status'=>200,'body'=>'{"type":"PRODUCT_CREATE","status":"IN_QUEUE","id":42}'];
},static fn()=>['status'=>200,'body'=>$catalogXml]);
$n11Item=N11ListingPublication::payload(['sku'=>'N11-FIXTURE','barcode'=>$barcode],['categoryId'=>'51','title'=>'Örnek katalog ürünü',
    'description'=>'Test açıklaması','priceCents'=>200000,'quantity'=>3,'vatRate'=>20,'n11Discount'=>['type'=>'amount','value'=>5000],
    'sellerFields'=>['catalogId'=>'42','shippingChoice'=>'İkinci şablon','secondShippingTemplate'=>'İkinci Sevkiyat']],2,[]);
$n11Config=['enabled'=>true,'sellerId'=>'42','apiKey'=>'fixture','apiSecret'=>'fixture'];
$n11->submit($n11Config,$n11Item,time()+20);
$wire=$n11Posted[0]['payload']['skus'][0];
check($wire['catalogId']===42&&$wire['shipmentTemplate']==='İkinci Sevkiyat'&&MarketplacePrice::cents($wire['salePrice'])===195000&&
    !isset($wire['verifyOffer'],$wire['images'],$wire['attributes']),'Use the verified catalogue ID, selected template and discounted sale price.');
rejects(fn()=>$n11->submit($n11Config,[...$n11Item,'catalogId'=>43],time()+20),DomainException::class);
check(count($n11Posted)===1,'A wrong catalogue ID must never be sent.');

$merchant='6fc6d90d-ee1d-4372-b3a6-264b1275e9ff';
$hbConfig=['enabled'=>true,'environment'=>'sandbox','merchantId'=>$merchant,'username'=>'fixture','serviceKey'=>'fixture','userAgent'=>'fixture'];
$db->run('INSERT INTO records(company_id,kind,payload,version,updated) VALUES(2,?,?,1,?)',['integration_hepsiburada','{}',gmdate('c')]);
$db->run('INSERT INTO records(company_id,kind,payload,version,updated) VALUES(2,?,?,1,?)',['hepsiburada_publication_access',
    '{"approved":true,"connectionVersion":1,"integrator":"fixture","stageVerified":true}',gmdate('c')]);
$hbPayload=HepsiburadaListingPublication::payload(['sku'=>'HB-FIXTURE','barcode'=>$barcode],['categoryId'=>'51','title'=>'Örnek Hepsiburada ürünü',
    'description'=>'Test açıklaması','priceCents'=>175000,'quantity'=>3,'vatRate'=>20,'brandId'=>'Örnek marka',
    'sellerFields'=>['dispatchDays'=>'3','dispatchAddress'=>'Merkez','returnAddress'=>'İade','deliveryProfile'=>'Hızlı teslimat',
        'videoUrl'=>'https://example.test/demo.mp4']],24,2,['https://example.test/photo.jpg']);
check($hbPayload['attributes']['Video1']==='https://example.test/demo.mp4','The documented HB video field belongs to the catalog payload.');
$hbPosted=[];$shippingPhase='new';$saleChanges=[];
$hb=new HepsiburadaListingPublication(function($method,$url,$headers,$body)use(&$hbPosted,&$shippingPhase,$merchant,$barcode,&$saleChanges){
    check(in_array(parse_url($url,PHP_URL_HOST),['mpop-sit.hepsiburada.com','listing-external-sit.hepsiburada.com'],true),'Sandbox stays isolated.');
    $path=parse_url($url,PHP_URL_PATH);
    if(str_contains($path,'/products/status/'))$data=['success'=>true,'code'=>0,'data'=>[['merchant'=>$merchant,'merchantSku'=>'HB-FIXTURE',
        'hbSku'=>'HB-CODE','importStatus'=>'SUCCESS','productStatus'=>'MATCHED','barcode'=>$barcode]]];
    elseif(str_ends_with($path,'/shipping-info-uploads')){
        check($method==='POST','Shipping fields use the shipping-only operation.');
        $hbPosted[]=json_decode($body,true,32,JSON_THROW_ON_ERROR);
        $data=['id'=>'SHP-42'];
    }elseif(str_contains($path,'/shipping-info-uploads/id/')){
        $data=['id'=>'SHP-42','status'=>$shippingPhase==='new'?'InProgress':'Done','errors'=>[]];
    }else $data=['listings'=>[['merchantSku'=>'HB-FIXTURE','hepsiburadaSku'=>'HB-CODE','price'=>1750,'availableStock'=>3,'isSalable'=>true,...$saleChanges,
        'dispatchTime'=>$shippingPhase==='updated'?3:2,'shippingAddressLabel'=>'Merkez','claimAddressLabel'=>'İade','shippingProfileName'=>'Hızlı teslimat']]];
    return ['status'=>200,'body'=>json_encode($data,JSON_THROW_ON_ERROR)];
});
$otherKey=str_repeat('f',64);
$db->run("INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,quantity,updated) VALUES(2,?,'HB fixture','HB-FIXTURE',?,'',0,?)",
    [$otherKey,$barcode,gmdate('c')]);
$db->run("INSERT INTO marketplace_publications(company_id,provider,barcode,product_key,actor_id,connection_version,payload,state,receipt,due,created)
    VALUES(2,'hepsiburada',?,?,1,1,?,'waiting','CAT-42',0,?)",[$barcode,$otherKey,json_encode($hbPayload,JSON_THROW_ON_ERROR),time()]);
$hbQueue=new MarketplacePublicationQueue($db,static fn()=>$hbConfig,hepsiburadaGateway:$hb);
// Keep the earlier queued Trendyol fixture out of the shipping worker's clock window.
$db->run("UPDATE marketplace_publications SET due=? WHERE company_id=2 AND product_key=? AND provider='trendyol'",[time()+3600,$key]);
$tick=static function()use($db,$hbQueue){
    $db->run("UPDATE marketplace_publications SET due=0 WHERE provider='hepsiburada'");
    check($hbQueue->tick(time()+20),'Queue must advance.');
};
$tick();
check($hbQueue->status(2,$otherKey,'hepsiburada')['catalogSku']==='HB-CODE'&&$hbPosted===[],
    'Catalog SKU is shown before the shipping update and no write happens in a review.');
$saleChanges=['availableStock'=>1];
$tick();
check($hbQueue->status(2,$otherKey,'hepsiburada')['state']==='shipping_required'&&$hbPosted===[],
    'Do not send shipping settings after a concurrent stock change.');
$saleChanges=[];
$tick();
check($hbQueue->status(2,$otherKey,'hepsiburada')['state']==='shipping_waiting'&&$hbPosted===[[[
    'hepsiburadaSku'=>'HB-CODE','merchantSku'=>'HB-FIXTURE','dispatchTime'=>3,'shippingAddressLabel'=>'Merkez',
    'claimAddressLabel'=>'İade','shippingProfileName'=>'Hızlı teslimat']]],'Send only the selected shipping settings once.');
$tick();
check($hbQueue->status(2,$otherKey,'hepsiburada')['state']==='shipping_waiting','A pending shipping job has not taken effect.');
$shippingPhase='done';
$tick();
check($hbQueue->status(2,$otherKey,'hepsiburada')['state']==='shipping_waiting','A completed job still needs a storefront read-back.');
$shippingPhase='updated';
foreach([['isSalable'=>false],['isFrozen'=>true],['price'=>1750.01],['availableStock'=>2]] as $saleChanges){
    $tick();
    check($hbQueue->status(2,$otherKey,'hepsiburada')['state']==='shipping_waiting'&&count($hbPosted)===1,
        'A shipping receipt must not approve a closed offer or stale stock and price.');
}
$saleChanges=[];
$tick();
check($hbQueue->status(2,$otherKey,'hepsiburada')['state']==='approved'&&count($hbPosted)===1,'Approval requires all submitted shipping values to match.');
echo "Fiesta: creation, FX, discounts, safe copy, n11 catalogue matching and HB shipping read-back verified.\n";

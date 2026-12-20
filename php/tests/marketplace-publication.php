<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{Database,InventoryProductContent,InventorySchema,MarketplacePublicationQueue,TrendyolListingPayload,TrendyolListingPublication};

function verify(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'FIESTA ANKASTRE'),(2,'Diğer')");
$db->run("INSERT INTO users VALUES(1,'admin@example.test','Yetkili','x','admin',NULL)");
$db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(1,'integration_trendyol','{}',?)",[gmdate('c')]);
$db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(1,'integration_n11','{}',?)",[gmdate('c')]);
$key=str_repeat('a',64);$ean='8421152151167';
$db->run('INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,quantity,updated) VALUES (1,?,?,?,?,?,3,?)',[$key,'Örnek ocak','SKU-1',$ean,'',gmdate('c')]);
$path=dirname(__DIR__).'/storage/inventory-images';
$content=new InventoryProductContent($db,new Omnigo\InventoryImageFile($path));
$content->configure(1,$key,['section'=>'listingDraft','version'=>0,'draft'=>['provider'=>'trendyol','title'=>'Örnek ocak','description'=>'Teknik açıklama','categoryId'=>'123',
    'brandId'=>'55','quantity'=>1,'priceCents'=>649000,'vatRate'=>20,'attributes'=>[['name'=>'45','value'=>'119']],
    'submissionFields'=>['origin'=>'TR','images'=>['https://example.test/image.jpg']]]]);
$posts=[];$phase='absent';$expectedTrendyolBarcode=$ean;
$transport=function(string $method,string $url,array $headers,?string $body)use(&$phase,&$posts,&$expectedTrendyolBarcode):array{
    verify(parse_url($url,PHP_URL_HOST)==='apigw.trendyol.com','Üretim için doğru kanal alan adı.');
    if($method==='POST'){
        $posts[]=json_decode($body,true,16,JSON_THROW_ON_ERROR);
        return ['status'=>200,'body'=>'{"batchRequestId":"example-1"}'];
    }
    if(str_ends_with($url,'/product-categories'))$response=['categories'=>[['id'=>1,'name'=>'Beyaz Eşya','subCategories'=>[['id'=>123,'name'=>'Buzdolabı','subCategories'=>[]]]]]];
    elseif(str_ends_with($url,'/attributes'))$response=['id'=>123,'categoryAttributes'=>[
        ['attribute'=>['id'=>45,'name'=>'Malzeme'],'required'=>true,'allowCustom'=>false,'allowMultipleAttributeValues'=>true]]];
    elseif(str_contains($url,'/attributes/45/values?'))$response=['totalPages'=>2,'content'=>[
        ['attributeValueId'=>119,'attributeValue'=>'Çelik']]];
    elseif(str_ends_with($url,'/batch-requests/example-1'))$response=['batchRequestId'=>'example-1','batchRequestType'=>'ProductV2OnBoarding','items'=>[['requestItem'=>['barcode'=>$expectedTrendyolBarcode],'status'=>'SUCCESS','failureReasons'=>[]]]];
    elseif(str_contains($url,'/products/approved?')){
        $payload=$posts[0]['items'][0];
        parse_str((string)parse_url($url,PHP_URL_QUERY),$filters);
        verify($filters['stockCode']===$payload['stockCode'],'Onaylı varyant yalnız satıcı stok koduyla okunur.');
        $variant=['supplierId'=>42,'stockCode'=>$payload['stockCode'],'barcode'=>$phase==='otherBarcode'?'OTHER':$payload['barcode'],
            'stock'=>['quantity'=>$phase==='wrongQuantity'?4:$payload['quantity']],'onSale'=>true,'locked'=>$phase==='locked',
            'price'=>['salePrice'=>$phase==='wrongPrice'?111:$payload['salePrice'],'listPrice'=>$payload['listPrice']]];
        $response=['totalElements'=>1,'totalPages'=>1,'size'=>100,'page'=>0,'content'=>[['title'=>$payload['title'],'variants'=>[$variant]]]];
    }
    else{
        verify(str_ends_with($url,'/product/'.rawurlencode($expectedTrendyolBarcode)),'Barkod aynı kodlanmış yol parçasıyla sorgulanır.');
        if($phase==='absent')return ['status'=>404,'body'=>'{}'];
        $response=['barcode'=>$expectedTrendyolBarcode,'approved'=>$phase==='approved'];
        if(in_array($phase,['approved','locked','wrongPrice','wrongQuantity','otherBarcode'],true))$response=['barcode'=>$expectedTrendyolBarcode,'approved'=>true,'archived'=>false];
    }
    return ['status'=>200,'body'=>json_encode($response,JSON_THROW_ON_ERROR)];
};
$queue=new MarketplacePublicationQueue($db,static fn($company)=>['enabled'=>true,'supplierId'=>'42','apiKey'=>'fixture','apiSecret'=>'fixture'],new TrendyolListingPublication($transport));
$rules=$queue->categoryFields(1,'trendyol','123');
verify($rules===[['id'=>'45','label'=>'Malzeme','required'=>true,'custom'=>false,'options'=>[],'remoteOptions'=>true,'multiple'=>true]],
    'Trendyol zorunlu ve çoklu özellikleri kategori servisinden alınır.');
verify($queue->trendyolCategoryValues(1,'123','45',0)===['items'=>[['id'=>'119','label'=>'Çelik']],'nextPage'=>1]&&$posts===[],
    'Trendyol özellik değeri güncel V2 şemasıyla ve ilan oluşturmadan okunur.');
$bulkKey=str_repeat('e',64);
$db->run('INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,quantity,updated) VALUES (1,?,?,?,?,?,0,?)',[$bulkKey,'Ortak ürün','BULK-DRAFT',$ean,'',gmdate('c')]);
$newDraft=['title'=>'Ortak ürün','description'=>'Açıklama','quantity'=>0,'priceCents'=>175000,'vatRate'=>20];
$bulk=$content->configure(1,$bulkKey,['section'=>'newListingDrafts','version'=>0,'drafts'=>[
    [...$newDraft,'provider'=>'trendyol','submissionFields'=>['origin'=>'ES','images'=>['https://example.test/preview.jpg']]],
    [...$newDraft,'provider'=>'n11']
]]);
verify($bulk['version']===1&&array_column($bulk['listingDrafts'],'provider')===['trendyol','n11']&&$queue->status(1,$bulkKey)===null,
    'Ortak taslaklar tek sürümde aynı ürüne yazılır ve ilan kuyruğu açılmaz.');
try{
    $content->configure(1,$bulkKey,['section'=>'newListingDrafts','version'=>1,'drafts'=>[[...$newDraft,'provider'=>'trendyol','priceCents'=>1]]]);
    throw new RuntimeException('Toplu hazırlama önceki taslağın üstüne yazdı.');
}catch(DomainException){}
verify($content->configuration(1,$bulkKey)['listingDrafts']===$bulk['listingDrafts'],'Mevcut taslaklar toplu hazırlamada korunur.');
$db->run('INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,quantity,updated) VALUES (2,?,?,?,?,?,0,?)',[$bulkKey,'Ayrı ürün','OTHER-BULK',$ean,'',gmdate('c')]);
try{
    $content->configure(2,$bulkKey,['section'=>'newListingDrafts','version'=>0,'drafts'=>[[...$newDraft,'provider'=>'trendyol']]]);
    throw new RuntimeException('Fiesta dışındaki mağaza toplu taslak hazırlayabildi.');
}catch(OutOfBoundsException){}
$input=['provider'=>'trendyol','confirmed'=>true,'version'=>1,'origin'=>'TR','images'=>['https://example.test/image.jpg']];
$card=InventoryProductContent::product($db,1,$key);
$fixture=imagecreatetruecolor(160,120);
ob_start();imagepng($fixture);$original=(string)ob_get_clean();imagedestroy($fixture);
$adapted=Omnigo\MarketplacePublicationImages::jpeg($original,true);
verify(getimagesizefromstring($adapted)[0]===1200&&getimagesizefromstring($adapted)[1]===1800,'Trendyol görseli oranı bozulmadan doğru tuvale hazırlanır.');
try{
    Omnigo\MarketplacePublicationImages::fields($db,1,$card,'trendyol',['images'=>['gallery:'.str_repeat('f',48)]]);
    throw new RuntimeException('Başka karttan görsel kullanılamaz.');
}catch(DomainException){}
$batch=new Omnigo\MarketplacePublicationBatch($db,$queue,$content);
$batchArgs=['version'=>1,'channels'=>[['provider'=>'trendyol'],['provider'=>'n11']]];
$preview=$batch->run(1,$card,1,$batchArgs,false);
verify(array_column($preview['rows'],'state')===['ready','blocked']&&$queue->status(1,$key)===null&&$posts===[],
    'Önizleme taslakları ayrı doğrular ve canlı ilan işi açmaz.');
$catalog=new Omnigo\InventoryCatalog($db);
$catalog->ingest(1,'n11',['id'=>'n11-existing-preview','sku'=>'SKU-1','title'=>'Örnek ocak','quantity'=>3,'saleActive'=>true]);
$existing=$batch->run(1,$card,1,$batchArgs,false);
verify(array_column($existing['rows'],'state')===['ready','existing']&&$queue->status(1,$key)===null,
    'Kataloğa bağlı ilan, yerel taslak olmadan da mevcut olarak görünür.');
try{$batch->run(1,$card,1,$batchArgs,true);throw new RuntimeException('Toplu ilan onaysız gönderilemez.');}
catch(InvalidArgumentException){}
try{$batch->run(1,$card,1,[...$batchArgs,'version'=>0,'confirmed'=>true],true);throw new RuntimeException('Eski önizleme gönderilemez.');}
catch(DomainException){}
$queued=$batch->run(1,$card,1,[...$batchArgs,'confirmed'=>true],true);
verify(array_column($queued['rows'],'state')===['queued','existing']&&$posts===[],'Uygun ilan kuyruğa alınır, eksik taslak aktarımı engellemez.');
verify($batch->status(1,$card)['rows'][0]['state']==='queued','Kuyruk sonucu aynı stok kartından okunur.');
verify($queue->enqueue(1,$key,1,$input)['state']==='queued','Aynı barkod ikinci iş oluşturmaz.');
verify($queue->status(2,$key)===null,'Başka mağaza ilan sonucunu okuyamaz.');
verify(!$queue->dispatchQueued(2,$key,'trendyol',time()+20)
    &&!$queue->dispatchQueued(1,$key,'n11',time()+20)
    &&!$queue->dispatchQueued(1,hash('sha256','other-card'),'trendyol',time()+20)
    &&!$queue->dispatchQueued(1,$key,'trendyol',time())&&!$posts,'Yanlış kapsam veya yetersiz süre başka bir ilanı göndermez.');
verify($queue->dispatchQueued(1,$key,'trendyol',time()+20),'Kuyruk sadece seçili ilanı işler.');
verify(!$queue->dispatchQueued(1,$key,'trendyol',time()+20),'Aynı görev tekrar gönderilmez.');
verify(count($posts)===1&&$posts[0]['items'][0]['barcode']===$ean&&$posts[0]['items'][0]['quantity']===1,'Yalnız seçilen stok kartı ve kayıtlı miktar gönderilir.');
foreach([1,999] as $invalidCategory){
    $item=array_replace($posts[0]['items'][0],['categoryId'=>$invalidCategory]);
    try{
        (new TrendyolListingPublication($transport))->submit(['enabled'=>true,'supplierId'=>'42','apiKey'=>'fixture','apiSecret'=>'fixture'],$item,time()+10);
        throw new RuntimeException('Geçersiz kategori ile gönderim engellenmedi.');
    }catch(DomainException $error){
        verify(str_contains($error->getMessage(),'kategori')||str_contains($error->getMessage(),'Kategori'),'Kategori hatası bekleniyordu.');
    }
}
verify(count($posts)===1,'Üst kategori ve bilinmeyen kategori için yazma isteği yapılmamalı.');
verify($queue->status(1,$key)['state']==='waiting','API işlem numarası satış onayı değildir.');
$db->run("UPDATE marketplace_publications SET due=0 WHERE company_id=1");
$phase='pending';
verify($queue->tick(time()+20)&&$queue->status(1,$key)['state']==='waiting','Onaysız ürünün eksik arşiv alanı onay takibini durdurmaz.');
$db->run("UPDATE marketplace_publications SET due=0 WHERE company_id=1");
foreach(['locked','wrongPrice','wrongQuantity','otherBarcode'] as $phase){
    verify($queue->tick(time()+20)&&$queue->status(1,$key)['state']==='waiting'&&count($posts)===1,'Trendyol onayı tek başına satış kanıtı değildir.');
    $db->run("UPDATE marketplace_publications SET due=0 WHERE company_id=1");
}
$phase='approved';
verify($queue->tick(time()+20)&&$queue->status(1,$key)['state']==='approved','İlan onayı aynı barkodla doğrulanır.');
try{
 (new TrendyolListingPublication($transport))->submit(['enabled'=>true,'supplierId'=>'42','apiKey'=>'fixture','apiSecret'=>'fixture'],$posts[0]['items'][0],time()+10);
 throw new RuntimeException('Listelenmiş ürün gönderilmemeli.');
}catch(DomainException){verify(count($posts)===1,'Listelenmiş barkod için POST gönderilmez.');}
$content->configure(1,$key,['section'=>'listingDraft','version'=>1,'draft'=>['provider'=>'n11','title'=>'Örnek mutfak ocağı','description'=>'Teknik açıklama',
    'categoryId'=>'123','shippingTemplate'=>'Test kargo','quantity'=>1,'priceCents'=>649000,'vatRate'=>20,'attributes'=>[['name'=>'45','value'=>'119']]]]);
$n11Requests=[];$n11Phase='absent';$taskChecks=0;
$n11Transport=function(string $method,string $url,array $headers,?string $body)use(&$n11Requests,&$n11Phase,&$taskChecks,$ean):array{
    verify(parse_url($url,PHP_URL_HOST)==='api.n11.com','n11 bağlantısı doğru alanda kalır.');
    $path=parse_url($url,PHP_URL_PATH);
    $data=match($path){
        '/cdn/category/123/attribute'=>['id'=>123,'categoryAttributes'=>[
            ['attributeId'=>45,'isMandatory'=>true,'isCustomValue'=>false,'attributeValues'=>[['id'=>119]]]]],
        '/ms/product/tasks/product-create'=>['id'=>1092,'type'=>'PRODUCT_CREATE','status'=>'IN_QUEUE'],
        '/ms/product/task-details/page-query'=>['taskId'=>1092,'status'=>'PROCESSED','skus'=>['totalElements'=>1,'content'=>[
            ['taskId'=>1092,'ownerId'=>42,'itemCode'=>'SKU-1','status'=>'SUCCESS']]]],
        '/ms/product-query'=>['totalElements'=>0,'totalPages'=>0,'content'=>[]],
        default=>throw new RuntimeException('Beklenmeyen n11 isteği: '.$path),
    };
    if($path==='/ms/product/tasks/product-create')$n11Requests[]=json_decode($body,true,16,JSON_THROW_ON_ERROR);
    if($path==='/ms/product/task-details/page-query')$taskChecks++;
    if($path==='/ms/product-query'&&$n11Phase!=='absent'){
        parse_str((string)parse_url($url,PHP_URL_QUERY),$filters);
        if($n11Phase!=='duplicate'||!isset($filters['stockCode']))
            $data=['totalElements'=>1,'totalPages'=>1,'content'=>[['sellerId'=>42,'stockCode'=>$n11Phase==='duplicate'?'OTHER-SKU':'SKU-1',
                'barcode'=>$n11Phase==='sellerCode'||$n11Phase==='stockMismatch'?null:$ean,
                'quantity'=>$n11Phase==='stockMismatch'?2:1,'shipmentTemplate'=>'Test kargo','listPrice'=>6490,'salePrice'=>6490,
                'n11ProductId'=>$n11Phase==='differentId'?12346:12345,
                'saleStatus'=>$n11Phase==='closed'?'Out_Of_Stock':'On_Sale',
                'status'=>match($n11Phase){'pending'=>'InApproval','catalog'=>'InCatalogApproval',default=>'Active'}]]];
    }
    return ['status'=>200,'body'=>json_encode($data,JSON_THROW_ON_ERROR)];
};
$n11Gateway=new Omnigo\N11ListingPublication($n11Transport);
$n11Config=['enabled'=>true,'sellerId'=>'42','apiKey'=>'fixture','apiSecret'=>'fixture'];
$n11Queue=new MarketplacePublicationQueue($db,static fn()=>$n11Config,null,$n11Gateway);
$fields=$n11Queue->categoryFields(1,'n11','123');
verify($fields[0]['id']==='45'&&$fields[0]['required']&&$fields[0]['options'][0]['id']==='119'&&!$n11Requests,'Kategori sorgusu ilan oluşturmadan zorunlu seçenekleri döndürür.');
$n11Input=['provider'=>'n11','confirmed'=>true,'version'=>2,'preparingDay'=>3,'images'=>['https://example.test/image.jpg']];
verify($n11Queue->connectionStatus(1,'n11')!==null,'Test edilmemiş n11 yazma bağlantısı kapalı kalır.');
try{
    $n11Queue->enqueue(1,$key,1,$n11Input);
    throw new RuntimeException('Onaysız n11 gönderilemez.');
}catch(DomainException){}
$db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(1,'n11_publication_access',?,?)",
    [json_encode(['approved'=>true,'connectionVersion'=>1,'integrator'=>'omnigo_dev'],JSON_THROW_ON_ERROR),gmdate('c')]);

verify($n11Queue->enqueue(1,$key,1,$n11Input)['state']==='queued','n11 isteği sıraya alınır.');
verify($n11Queue->status(1,$key)['state']==='approved','Trendyol sonucu n11 sonucu ile karışmaz.');
verify($n11Queue->refreshPending(1,time()+20)===0&&!$n11Requests,'Onay takibi sıradaki ilan gönderimini başlatmaz.');
$n11Phase='duplicate';
verify($n11Queue->tick(time()+20)&&$n11Queue->status(1,$key,'n11')['state']==='rejected'&&!$n11Requests,
    'Aynı barkod başka stok koduyla listeliyse gönderim yapılmaz.');
$n11Phase='absent';
verify($n11Queue->enqueue(1,$key,1,$n11Input)['state']==='queued','Reddedilen n11 işi yeniden kontrol edilebilir.');
verify($n11Queue->tick(time()+20)&&$n11Queue->status(1,$key,'n11')['state']==='waiting','n11 görev makbuzu sırada izlenir.');
$sent=$n11Requests[0]['payload']??[];$item=$sent['skus'][0]??[];
verify(count($n11Requests)===1&&$sent['integrator']===Omnigo\N11StockGateway::INTEGRATOR&&$item['barcode']===$ean&&$item['shipmentTemplate']==='Test kargo'
    &&$item['attributes']===[['id'=>45,'valueId'=>119]],'n11 istek gövdesi doğrulanır.');

$n11Phase='catalog';
$db->run("UPDATE marketplace_publications SET due=0,created=? WHERE provider='n11'",[time()-90000]);
verify($n11Queue->tick(time()+20)&&$n11Queue->status(1,$key,'n11')['state']==='waiting'&&$taskChecks===1,
    'Katalog onayındaki n11 ilanı bir günden sonra da izlenir, satışta sayılmaz.');
foreach(['differentId','closed'] as $n11Phase){
    $db->run("UPDATE marketplace_publications SET due=0 WHERE provider='n11'");
    verify($n11Queue->tick(time()+20)&&$n11Queue->status(1,$key,'n11')['state']==='waiting',
        'Ürün numarası değişen veya satışa kapalı n11 ilanı onaylanmaz.');
}
$n11Phase='pending';
$db->run("UPDATE marketplace_publications SET due=0 WHERE provider='n11'");
verify($n11Queue->refreshPending(2,time()+20)===0&&$n11Queue->refreshPending(1,time()+20)===1&&$n11Queue->status(1,$key,'n11')['state']==='waiting','Ürün onayını bekleyen n11 kaydı, satıcı müdahalesi veya satış başarısı sayılmaz.');
$n11Phase='approved';
$db->run("UPDATE marketplace_publications SET due=0 WHERE provider='n11'");
verify($n11Queue->tick(time()+20)&&$n11Queue->status(1,$key,'n11')['state']==='approved','n11 ürün onayı aynı mağaza, SKU ve barkodla doğrulanır.');
verify($taskChecks===1&&count($n11Requests)===1,'Başarılı görevden sonra sadece satıcı ilanı izlenir, ilan tekrar gönderilmez.');
$merchantCode='MERCHANT-01';
$customDraft=['title'=>'Örnek mutfak ocağı','description'=>'Teknik açıklama','categoryId'=>'123','shippingTemplate'=>'Test kargo',
    'quantity'=>1,'priceCents'=>649000,'vatRate'=>20,'attributes'=>[['name'=>'45','value'=>'119']],
    'submissionFields'=>Omnigo\InventoryProductConfiguration::submissionFields(['n11Barcode'=>$merchantCode])];
$customItem=Omnigo\N11ListingPublication::payload(['sku'=>'SKU-1','barcode'=>''],$customDraft,2,$n11Input['images']);
verify($customItem['barcode']===$merchantCode&&Omnigo\N11ListingPublication::queueKey($customItem)===$merchantCode,'Satıcı barkodu korunur.');
foreach(['01İ_2','00İğ.Ş_10-ı','çğıöşüÇĞİÖŞÜ',str_repeat('İ',40)] as $code){
    $fields=Omnigo\InventoryProductConfiguration::submissionFields(['n11Barcode'=>$code]);
    $draftWithCode=[...$customDraft,'submissionFields'=>$fields];
    $prepared=Omnigo\N11ListingPublication::payload(['sku'=>'SKU-1','barcode'=>''],$draftWithCode,2,$n11Input['images']);
    verify($prepared['barcode']===$code&&Omnigo\N11ListingPublication::queueKey($prepared)===$code,'Türkçe satıcı barkodu aynen korunur.');
    try{
        Omnigo\N11ListingPublication::payload(['sku'=>'SKU-1','barcode'=>$code],[...$draftWithCode,'sellerFields'=>['catalogId'=>'42']],2,[]);
        throw new RuntimeException('Satıcı barkodu GTIN yerine katalog eşleştirmesinde kullanılmamalı.');
    }catch(InvalidArgumentException){}
}
foreach([str_repeat('İ',41),'4006381333932','123','.-',"A\u{0410}","A\u{0391}","A\u{212A}","A\u{0307}",
    "A\u{200B}","İ\n","\tİ","A\0B","A\u{202E}",'Ａ1'] as $invalid){
    verify(!Omnigo\N11ListingPublication::validBarcode($invalid),'Geçersiz satıcı barkodu reddedilir.');
    try{
        Omnigo\InventoryProductConfiguration::submissionFields(['n11Barcode'=>$invalid]);
        throw new RuntimeException('Geçersiz barkod taslağa kaydedilmemeli.');
    }catch(InvalidArgumentException){}
}
$n11Phase='sellerCode';
verify($n11Gateway->review($n11Config,'1092',$merchantCode,time()+10,$customItem)==='approved','n11 boş barkod dönerse görev, SKU, satıcı ve teklif birlikte doğrulanır.');
$n11Phase='stockMismatch';
verify($n11Gateway->review($n11Config,'1092',$merchantCode,time()+10,$customItem)==='waiting','Farklı stok onaylanamaz.');
$n11Phase='approved';
try{$n11Gateway->review($n11Config,'1092',$merchantCode,time()+10,$customItem);throw new RuntimeException('Farklı barkod onaylanmamalı.');}
catch(Omnigo\MarketplaceStockFailure){}
try{Omnigo\N11ListingPublication::payload(['sku'=>'SKU-1','barcode'=>''],[...$customDraft,'sellerFields'=>['catalogId'=>'42']],2,[]);
    throw new RuntimeException('Katalog eşleşmesi için GTIN gerekir.');}catch(InvalidArgumentException){}
unset($customDraft['submissionFields']);
$skuOnly=Omnigo\N11ListingPublication::payload(['sku'=>'SKU-1','barcode'=>''],$customDraft,2,$n11Input['images']);
verify(!isset($skuOnly['barcode'])&&strlen(Omnigo\N11ListingPublication::queueKey($skuOnly))===40,'Kuyruk anahtarı barkod olarak gönderilmez.');
$db->run("UPDATE records SET version=version+1 WHERE company_id=1 AND kind='integration_n11'");
verify($n11Queue->connectionStatus(1,'n11')!==null,'Bağlantı değiştiğinde eski yazma onayı kullanılamaz.');
echo "Trendyol ve n11 ilan kuyruğu, aynı barkod koruması, kiracı ayrımı ve onay akışı örnek API yanıtlarıyla doğrulandı.\n";

$db->run("INSERT INTO records(company_id,kind,payload,version,updated) VALUES(1,'integration_hepsiburada','{}',2,?)",[gmdate('c')]);
$hbQueue=new MarketplacePublicationQueue($db,static fn()=>['enabled'=>true,'userAgent'=>'vizyona_dev']);
$hbWarning=$hbQueue->connectionStatus(1,'hepsiburada');
verify(is_string($hbWarning)&&str_contains($hbWarning,'vizyona_dev')&&!str_contains($hbWarning,'omnigo_dev'),
    'Hepsiburada uyarısı mağazanın kayıtlı User-Agent bilgisini kullanır.');
$approval=['approved'=>true,'connectionVersion'=>2,'integrator'=>'omnigo_dev','stageVerified'=>true];
$db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(1,'hepsiburada_publication_access',?,?)",
    [json_encode($approval,JSON_THROW_ON_ERROR),gmdate('c')]);
verify($hbQueue->connectionStatus(1,'hepsiburada')!==null,'Başka bir bağlantı adına verilen onay gönderimi açamaz.');
$approval['integrator']='vizyona_dev';
$db->run("UPDATE records SET payload=? WHERE company_id=1 AND kind='hepsiburada_publication_access'",[json_encode($approval,JSON_THROW_ON_ERROR)]);
verify($hbQueue->connectionStatus(1,'hepsiburada')===null,'Güncel bağlantıyı ve Stage testini doğrulayan onay geçerlidir.');
$db->run("UPDATE records SET version=3 WHERE company_id=1 AND kind='integration_hepsiburada'");
verify($hbQueue->connectionStatus(1,'hepsiburada')!==null,'Eski bağlantı sürümündeki onay yeni bağlantıda kullanılamaz.');

$db->run("INSERT INTO companies VALUES(4,'FIESTA ANKASTRE')");
$db->run('INSERT INTO company_profiles(company_id,payload,version) VALUES(4,?,1)',[
    json_encode(['workspacePolicy'=>['inventory'=>['mode'=>'both']]],JSON_THROW_ON_ERROR)]);
$db->run('INSERT INTO inventory_jobs(company_id,enabled) VALUES(4,1)');
$key=(new Omnigo\InventoryManual($db))->create(4,[
    'title'=>'TEST – Eviye','sku'=>'OMNIGO-TEST-EVIYE','barcode'=>'4006381333931','requestId'=>'product-publish-test-0001',
    'quantity'=>2,'connect'=>false,
],1)['key'];
$catalog=new Omnigo\InventoryCatalog($db);
$providers=[...array_values(Omnigo\CustomerMarketplaces::PROVIDERS),
    ...array_values(array_intersect_key(Omnigo\DirectMarketplaceTransfers::LABELS,array_flip(['amazontr','ciceksepeti','mediamarkt','teknosa'])))];
foreach($providers as $provider){
    $listing=['id'=>'offer-'.$provider,'title'=>'Eviye','sku'=>'OMNIGO-TEST-EVIYE','barcode'=>'4006381333931','quantity'=>2,'saleActive'=>true];
    verify($catalog->ingestReplay(4,$provider,$listing)===$key&&$catalog->ingestReplay(4,$provider,$listing)===$key,
        $provider.' katalog okuması aynı Fiesta test stok kartında kalır.');
}
verify((int)$db->one('SELECT COUNT(*) n FROM inventory_products WHERE company_id=4')['n']===1
    &&(int)$db->one('SELECT COUNT(*) n FROM inventory_listings WHERE company_id=4 AND product_key=?',[$key])['n']===11
    &&(int)$db->one('SELECT COUNT(*) n FROM inventory_ledger WHERE company_id=4')['n']===1,
    'Tek Fiesta stok kartı, on bir kanal ilanı ve yalnız manuel başlangıç hareketi kalmalıdır.');
echo "Fiesta test kartında 11 örnek katalog ilanı tek karta bağlandı; tekrar okuma stok hareketi üretmedi.\n";

$expectedTrendyolBarcode='FA-ÇĞİÖŞÜçğıöşü_42.1';
verify(TrendyolListingPayload::validBarcode($expectedTrendyolBarcode)&&TrendyolListingPayload::validBarcode(str_repeat('İ',40)),
    'Trendyol barkodunda Türkçe harf, rakam ve izinli işaretler kullanılabilir.');
foreach(['BÖLÜM 42','A/B',str_repeat('İ',41),123] as $invalidBarcode){
    verify(!TrendyolListingPayload::validBarcode($invalidBarcode),'Geçersiz Trendyol barkodu kabul edilmez.');
}
$firstTrendyolCard=str_repeat('c',64);
$secondTrendyolCard=str_repeat('d',64);
$trendyolDraft=['provider'=>'trendyol','title'=>'Barkodu ayrı ürün','description'=>'Teknik açıklama','categoryId'=>'123',
    'brandId'=>'55','quantity'=>1,'priceCents'=>649000,'vatRate'=>20,'attributes'=>[['name'=>'45','value'=>'119']],
    'submissionFields'=>['origin'=>'TR','images'=>['https://example.test/image.jpg'],'trendyolBarcode'=>$expectedTrendyolBarcode]];
foreach([$firstTrendyolCard=>'SKU-TR-2',$secondTrendyolCard=>'SKU-TR-3'] as $productKey=>$sku){
    $db->run('INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,quantity,updated) VALUES (1,?,?,?,?,?,3,?)',
        [$productKey,$trendyolDraft['title'],$sku,'','',gmdate('c')]);
    $content->configure(1,$productKey,['section'=>'listingDraft','version'=>0,'draft'=>$trendyolDraft]);
}
$posts=[];$phase='absent';
$submitted=$queue->enqueue(1,$firstTrendyolCard,1,[...$input,'trendyolBarcode'=>'POST-OVERRIDE']);
verify($submitted['barcode']===$expectedTrendyolBarcode&&$queue->status(1,$firstTrendyolCard)['barcode']===$expectedTrendyolBarcode,
    'Kuyruk, istek gövdesindeki barkod yerine kaydedilen Trendyol taslağının barkodunu kullanır.');
try{
    $queue->enqueue(1,$secondTrendyolCard,1,$input);
    throw new RuntimeException('Aynı Trendyol barkodu farklı karta gönderilemez.');
}catch(DomainException $error){
    verify(str_contains($error->getMessage(),'başka bir stok kartından'),'Aynı barkodun diğer karta atanması engellenir.');
}
$alternateDraft=$trendyolDraft;
$alternateDraft['submissionFields']['trendyolBarcode']='FA-DIGER-42';
$content->configure(1,$firstTrendyolCard,['section'=>'listingDraft','version'=>1,'draft'=>$alternateDraft]);
try{
    $queue->enqueue(1,$firstTrendyolCard,1,[...$input,'version'=>2]);
    throw new RuntimeException('Aynı kartta ikinci Trendyol barkoduyla ilan açılmamalı.');
}catch(DomainException $error){
    verify(str_contains($error->getMessage(),'farklı barkodla'),'Kuyruğa alınmış kart için ikinci Trendyol isteği engellenir.');
}
// An overdue poll for another store must not exhaust the short lifetime of a new submission.
$db->run("INSERT INTO marketplace_publications (company_id,provider,barcode,product_key,actor_id,connection_version,payload,state,receipt,due,created)
    VALUES (2,'trendyol','POLL',?,1,1,'{}','waiting','original',1,?)",[hash('sha256','poll-card'),time()-7200]);
verify($queue->tick(time()+20)&&count($posts)===1,'Kısa gönderim süresi olan yeni ilan, eski onay sorgusundan önce yalnızca bir kez gönderilir.');
verify($queue->status(2,hash('sha256','poll-card'))['state']==='waiting','Bekleyen onay başka bir ilanın gönderimiyle değişmez.');
$db->run("DELETE FROM marketplace_publications WHERE company_id=2 AND provider='trendyol' AND barcode='POLL'");
$sent=$posts[0]['items'][0];
verify($sent['barcode']===$expectedTrendyolBarcode&&$sent['stockCode']==='SKU-TR-2'&&$sent['productMainId']==='SKU-TR-2',
    'Trendyol ilan barkodu gönderilirken stok ve ana ürün kodu korunur.');
$db->run("UPDATE marketplace_publications SET due=0 WHERE company_id=1 AND provider='trendyol' AND barcode=?",[$expectedTrendyolBarcode]);
$phase='approved';
$storedTrendyolCard=InventoryProductContent::product($db,1,$firstTrendyolCard);
verify($queue->tick(time()+20)&&$queue->status(1,$firstTrendyolCard)['state']==='approved'&&
    InventoryProductContent::product($db,1,$firstTrendyolCard)===$storedTrendyolCard,
    'Trendyol onayı ilan barkoduyla doğrulanır ve stok kartı değişmez.');
$catalogPage=Omnigo\TrendyolCatalogPage::normalize(['content'=>[['title'=>$trendyolDraft['title'],'variants'=>[
    ['barcode'=>$expectedTrendyolBarcode,'stockCode'=>'SKU-TR-2','stock'=>['quantity'=>1],'onSale'=>true],
]]],'totalElements'=>1,'totalPages'=>1,'size'=>100,'page'=>0],0,0);
$listing=$catalogPage['items'][0];
verify($listing['id']===$expectedTrendyolBarcode&&$catalog->ingest(1,'Trendyol',$listing)===$firstTrendyolCard
    &&InventoryProductContent::product($db,1,$firstTrendyolCard)['barcode']==='',
    'Katalogdan gelen Trendyol barkodu ilan kimliği olarak okunur, ortak GTIN alanına yazılmaz.');
$content->configure(1,$secondTrendyolCard,['section'=>'listingDraft','version'=>1,'draft'=>$alternateDraft]);
$catalog->ingest(1,'Trendyol',['id'=>'existing-trendyol','sku'=>'SKU-TR-3','title'=>$trendyolDraft['title'],'quantity'=>3,'saleActive'=>true]);
try{
    $queue->enqueue(1,$secondTrendyolCard,1,[...$input,'version'=>2]);
    throw new RuntimeException('Bağlı Trendyol ilanı olan karta yeni barkod gönderilemez.');
}catch(DomainException $error){
    verify(str_contains($error->getMessage(),'zaten bu stok kartına bağlı'),'Tekli gönderim de bağlı Trendyol ilanını korur.');
}
echo "Trendyol taslak barkodu, kuyruk kimliği, tekrar gönderim koruması ve onay akışı doğrulandı.\n";

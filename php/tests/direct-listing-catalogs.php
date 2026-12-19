<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{Database,HepsiburadaListingPublication,IdefixListingPublication,InventoryProductContent,InventoryImageFile,InventorySchema,KoctasListingPublication,MarketplacePublicationQueue,PttavmListingPublication};
function check(bool $condition,string $message):void{if(!$condition)throw new RuntimeException($message);}
function reply(array $body,int $status=200):array{return ['status'=>$status,'body'=>json_encode($body,JSON_THROW_ON_ERROR)];}

$barcode='8421152151167';$key=str_repeat('a',64);
$card=['sku'=>'SAMPLE-SKU','barcode'=>$barcode];
$draft=['title'=>'Tekil test ürünü','description'=>'Örnek açıklama','categoryId'=>'34','brandId'=>'12','quantity'=>2,'priceCents'=>12500,'vatRate'=>20];
$images=['https://example.test/product.jpg'];$writes=[];$idefixState='waiting_vendor_approve';$stock=0;$alreadyListed=false;
$idefix=new IdefixListingPublication(function($method,$url,$headers,$body)use($barcode,&$writes,&$idefixState,&$stock,&$alreadyListed){
    check(parse_url($url,PHP_URL_HOST)==='ide-pimapi.idefiks.net','İdefix Stage işlemleri canlıya sapmaz.');
    $path=parse_url($url,PHP_URL_PATH);
    $row=['barcode'=>$barcode,'vendorStockCode'=>'SAMPLE-SKU','status'=>$idefixState,
        'matchedProduct'=>['barcode'=>$barcode,'name'=>'Tekil test ürünü','brand'=>'Örnek marka','category'=>'Örnek kategori']];
    if($method==='POST'){
        $writes[]=json_decode($body,true,32,JSON_THROW_ON_ERROR);
        if(str_ends_with($path,'/inventory-upload'))return reply(['batchRequestId'=>'4b-stock']);
        if(str_ends_with($path,'/pool/954/approve-item'))return reply(['success'=>true]);
        check(str_ends_with($path,'/pool/954/create'),'İdefix test satıcısının oluşturma servisi kullanılır.');
        return reply(['batchRequestId'=>'4b-123']);
    }
    if(str_ends_with($path,'/pool/954/list'))return reply(['products'=>($alreadyListed||$writes)?[$row]:[]]);
    if(str_ends_with($path,'/inventory/list'))return reply(['items'=>$writes?[['barcode'=>$barcode,'stockCode'=>'SAMPLE-SKU','price'=>125,'inventoryQuantity'=>$stock]]:[]]);
    if(str_ends_with($path,'/inventory-result/4b-stock'))return reply(['status'=>'COMPLETED','batchRequestId'=>'4b-stock',
        'items'=>[['barcode'=>$barcode,'status'=>'completed']]]);
    if(str_ends_with($path,'/brand/12'))return reply(['id'=>12]);
    if(str_ends_with($path,'/category-attribute/34'))return reply(['id'=>34,'categoryAttributes'=>[
        ['attributeId'=>45,'required'=>true,'allowCustom'=>false,'attributeValues'=>[['id'=>119]]]]]);
    if(str_ends_with($path,'/batch-result/4b-123'))return reply(['status'=>'COMPLETED','batchRequestId'=>'4b-123','products'=>[$row]]);
    throw new RuntimeException('Beklenmeyen İdefix fixture isteği.');
});
$idefixConfig=['enabled'=>true,'environment'=>'stage','vendorId'=>'954','apiKey'=>'fake','apiSecret'=>'fake','_publicationApproved'=>true];
$item=IdefixListingPublication::payload($card,$draft+['attributes'=>[['name'=>'45','value'=>'119']]],2,$images);
$alreadyListed=true;
try{$idefix->submit($idefixConfig,$item,time()+20);throw new RuntimeException('Mevcut ürün gönderilmemeli.');}
catch(DomainException){check($writes===[],'Mevcut İdefix ürünü için yazma yapılmaz.');}
$alreadyListed=false;
$receipt=$idefix->submit($idefixConfig,$item,time()+20);
check($receipt==='4b-123'&&$writes[0]['products'][0]['attributes']===[['attributeId'=>45,'attributeValueId'=>119]],'İdefix kategori özellikleri ve takip numarası doğru.');
check($idefix->review($idefixConfig,$receipt,$barcode,time()+20,$item)==='action_required','Katalog eşleşmesi başarı sayılmaz.');
$idefixState='ready_for_sale';
check($idefix->review($idefixConfig,$receipt,$barcode,time()+20,$item)==='stock_required','İdefix katalog onayı stok-fiyat doğrulamasından ayrılır.');
$stockReceipt=$idefix->submitStock($idefixConfig,$receipt,$item,time()+20);
check($stockReceipt==='4b-stock'&&$writes[1]===['items'=>[['barcode'=>$barcode,'price'=>125,'inventoryQuantity'=>2]]],
    'İdefix yalnız yeni ve onaylı ilan için stok ve fiyat gönderir.');
check($idefix->reviewStock($idefixConfig,$stockReceipt,$item,time()+20)==='stock_waiting','Envanter yansıması beklenir.');
$stock=2;
check($idefix->reviewStock($idefixConfig,$stockReceipt,$item,time()+20)==='approved','İdefix stok/fiyat makbuzu ve değerleri eşleşir.');
check($idefix->submitStock($idefixConfig,$receipt,$item,time()+20)===null&&count($writes)===2,'Aynı doğrulanmış stok ve fiyat yeniden gönderilmez.');
check($idefix->review($idefixConfig,$receipt,$barcode,time()+20,$item)==='approved','İdefix envanter değeri aynı stok kodu, barkod, fiyat ve adet ile doğrulanır.');

$pttWrites=[];$pttPhase='duplicate';$target='42';
$ptt=new PttavmListingPublication(function($method,$url,$headers,$body)use($barcode,&$pttWrites,&$pttPhase,&$target){
    check(parse_url($url,PHP_URL_HOST)==='integration-api.pttavm.com','PttAVM bağlantısı sabit sağlayıcıda kalır.');
    $path=parse_url($url,PHP_URL_PATH);
    if(str_ends_with($path,'/products/search'))return reply([['shopId'=>$target]]);
    if(str_ends_with($path,'/categories/34'))return reply(['success'=>true,'category'=>['id'=>'34','children'=>[]]]);
    if(str_ends_with($path,'/products/upsert')){
        check($method==='POST','PttAVM ürün gönderme yöntemi doğrulanır.');
        $pttWrites[]=json_decode($body,true,32,JSON_THROW_ON_ERROR);
        return reply(['success'=>true,'countOfProductsToBeProcessed'=>1,'trackingId'=>'test-ptt']);
    }
    if(str_ends_with($path,'/tracking-result/test-ptt')){
        check($method==='GET','PttAVM katalog sonucu stok-fiyat POST servisiyle karışmaz.');
        return reply(['trackingId'=>'test-ptt','status'=>'Completed','productsSubTrackingResult'=>['countOfTotalProducts'=>1,
            'productBasedInfos'=>[['barcode'=>'SAMPLE-SKU','productId'=>54,'status'=>'Completed']]]]);
    }
    if(str_ends_with($path,'/products')){
        if($pttPhase==='auth_error')return reply([],401);
        if($pttPhase==='absent')return reply([],404);
        if(in_array($pttPhase,['new','inconsistent'],true))return reply([
            'urunId'=>0,'shopId'=>0,'durum'=>'Yeni','barkod'=>null,'urunAdi'=>null,'aktif'=>false,'mevcut'=>false,
            'urunKodu'=>null,'gtin'=>$pttPhase==='inconsistent'?$barcode:null,'ean'=>null,
        ]);
        return reply(['shopId'=>42,'urunId'=>54,'barkod'=>'SAMPLE-SKU','urunKodu'=>'SAMPLE-SKU','gtin'=>$barcode,'aktif'=>true]);
    }
    throw new RuntimeException('Beklenmeyen PttAVM fixture isteği.');
});
$config=['enabled'=>true,'sellerId'=>'42','apiKey'=>'fake','accessToken'=>'fake','_publicationApproved'=>true];
$pttItem=PttavmListingPublication::payload($card,$draft,5,$images);
$channelItem=PttavmListingPublication::payload(['sku'=>'SAMPLE-SKU','barcode'=>''],[...$draft,'sellerFields'=>['barcode'=>$barcode]],5,$images);
check($channelItem===$pttItem,'PTT AVM kanal EAN değeri kart barkodundan bağımsız kullanılabilir.');
try{PttavmListingPublication::payload($card,[...$draft,'sellerFields'=>['barcode'=>'NOT-AN-EAN']],5,$images);
    throw new RuntimeException('Geçersiz EAN ile gönderim yapılamaz.');}catch(InvalidArgumentException){}
try{$ptt->submit($config,$pttItem,time()+20);throw new RuntimeException('PttAVM var olan ürün güncellenmemeli.');}
catch(DomainException){check($pttWrites===[],'Mevcut ilan üzerinde upsert yapılmaz.');}
$pttPhase='auth_error';
try{$ptt->submit($config,$pttItem,time()+20);throw new RuntimeException('PttAVM 401 yokluk kabul edilmemeli.');}
catch(Omnigo\MarketplaceStockFailure $error){check($error->httpStatus===401&&$pttWrites===[],'Kimlik hatasında PttAVM engellenir.');}
$pttPhase='absent';$target='43';
try{$ptt->submit($config,$pttItem,time()+20);throw new RuntimeException('PttAVM diğer mağazası kullanılmamalı.');}
catch(DomainException){check($pttWrites===[],'Yanlış mağazada yazma yapılmaz.');}
$target='42';
$pttPhase='inconsistent';
try{$ptt->submit($config,$pttItem,time()+20);throw new RuntimeException('Barkod taşıyan boş PttAVM kaydı kabul edilmemeli.');}
catch(DomainException){check($pttWrites===[],'Çelişkili katalog yanıtında PttAVM yazması engellenir.');}
$pttPhase='new';
$pttReceipt=$ptt->submit($config,$pttItem,time()+20);
check($pttReceipt==='test-ptt'&&$pttWrites[0]['items'][0]['ean']===$barcode&&$pttWrites[0]['items'][0]['barcode']==='SAMPLE-SKU'&&
    $pttWrites[0]['items'][0]['brand']===$draft['brandId'],'PTT AVM yeni ürün yanıtı, ticari barkod, satıcı kodu ve marka korunur.');
$pttPhase='active';
check($ptt->review($config,$pttReceipt,$barcode,time()+20,$pttItem)==='approved','PttAVM mağaza, barkod, satıcı kodu ve ürün kimliği eşleşir.');

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'Ayrı Test Mağazası'),(2,'Diğer')");
$approvalRecord=['approved'=>true,'stageVerified'=>true,'connectionVersion'=>3,'integrator'=>'omnigo_dev'];
\Omnigo\AccountSettingsSchema::install($db);
$db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,0)',[
    \Omnigo\MarketplacePublicationAccess::preferenceKey(1,'ciceksepeti'),json_encode($approvalRecord,JSON_THROW_ON_ERROR),
]);
check(\Omnigo\DirectListingRoutes::approved($db,1,'ciceksepeti',3),'Çiçeksepeti mağaza onayını kayıt türü genişletmeden okuyabilir.');
check(!\Omnigo\DirectListingRoutes::approved($db,2,'ciceksepeti',3)&&!\Omnigo\DirectListingRoutes::approved($db,1,'ciceksepeti',4),
    'İlan onayı başka mağazaya veya bağlantı sürümüne taşınmamalı.');
$db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(1,'ciceksepeti_publication_access','{}',?)",[gmdate('c')]);
check(!\Omnigo\DirectListingRoutes::approved($db,1,'ciceksepeti',3),'Mevcut onay kaydı iptali alternatif kayda üstün gelmeli.');
$db->run("INSERT INTO users VALUES(1,'integration@example.test','Yetkili','x','admin',NULL)");
$db->run('INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,quantity,updated) VALUES(1,?,?,?,?,?,2,?)',
    [$key,$draft['title'],$card['sku'],$barcode,'',gmdate('c')]);
foreach(['idefix','pttavm'] as $provider)$db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(1,?,'{}',?)",['integration_'.$provider,gmdate('c')]);
$service=new InventoryProductContent($db,new InventoryImageFile(dirname(__DIR__).'/storage/inventory-images'));
$service->configure(1,$key,['section'=>'listingDraft','version'=>0,'draft'=>['provider'=>'pttavm']+$draft]);
$queue=new MarketplacePublicationQueue($db,static fn($company,$provider)=>$provider==='pttavm'?$config:$idefixConfig,idefixGateway:$idefix,pttavmGateway:$ptt);
$input=['provider'=>'pttavm','version'=>1,'desi'=>5,'images'=>$images,'confirmed'=>true];
check($queue->connectionStatus(1,'idefix')!==null&&$queue->connectionStatus(1,'pttavm')!==null,'Var olan katalog bağlantısı ilan yazma yetkisi değildir.');
try{$queue->enqueue(1,$key,1,$input);throw new RuntimeException('Onaysız PttAVM iş kuyruğuna girmemeli.');}catch(DomainException){}
$db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(1,'pttavm_publication_access',?,?)",
    [json_encode(['approved'=>true,'stageVerified'=>true,'connectionVersion'=>1,'integrator'=>'omnigo_dev'],JSON_THROW_ON_ERROR),gmdate('c')]);
check($queue->enqueue(1,$key,1,$input)['state']==='queued','PttAVM onaylı iş kuyruğa alınır.');
check($queue->status(1,$key,'pttavm')['barcode']===$barcode,'PttAVM kuyruk anahtarı ortak GTIN olarak tutulur.');
$pttPhase='absent';
check($queue->tick(time()+20)&&$queue->status(1,$key,'pttavm')['state']==='waiting','PttAVM işçi gönderiminden sonra makbuz bekleme durumunda kalır.');
$db->run("UPDATE marketplace_publications SET due=0 WHERE provider='pttavm'");
$pttPhase='active';
check($queue->tick(time()+20)&&$queue->status(1,$key,'pttavm')['state']==='approved','PttAVM işçi sonucu katalogdan doğrular.');
check($queue->status(2,$key,'pttavm')===null,'Başka mağazada ilan işi görünmez.');

$idefixState='waiting_vendor_approve';$stock=0;$writes=[];
$service->configure(1,$key,['section'=>'listingDraft','version'=>1,'draft'=>[
    'provider'=>'idefix','attributes'=>[['name'=>'45','value'=>'119']]]+$draft]);
$approval=['approved'=>true,'stageVerified'=>true,'connectionVersion'=>1,'integrator'=>'omnigo_dev'];
foreach(['idefix_publication_access','idefix_write_access'] as $kind)
    $db->run('INSERT INTO records(company_id,kind,payload,updated) VALUES(1,?,?,?)',[$kind,json_encode($approval,JSON_THROW_ON_ERROR),gmdate('c')]);
check($queue->enqueue(1,$key,1,['provider'=>'idefix','version'=>2,'preparingDay'=>2,'images'=>$images,'confirmed'=>true])['state']==='queued',
    'İdefix ayrı katalog ve eş zamanlı yazma onayıyla sıraya girer.');
$tickIdefix=function(string $expected)use($db,$queue,$key):void{
    $db->run("UPDATE marketplace_publications SET due=0 WHERE provider='idefix'");
    check($queue->tick(time()+20)&&$queue->status(1,$key,'idefix')['state']===$expected,'İdefix sıra durumu: '.$expected);
};
$tickIdefix('waiting');
$tickIdefix('action_required');
$match=$queue->matchDetails(1,$key,'idefix');
check($match['barcode']===$barcode&&$match['name']==='Tekil test ürünü','İdefix katalog eşleşmesi satıcıya gösterilir.');
$input=['confirmed'=>true,'fingerprint'=>str_repeat('1',64)];
check($queue->approveMatch(1,$key,1,'idefix',$input)['state']==='match_queued','İdefix katalog onayı kuyruklanır.');
$tickIdefix('action_required');
check(count($writes)===1,'Görüntülenen eşleşme ile uyuşmayan onay pazaryerine gitmez.');
$input['fingerprint']=$match['fingerprint'];
$queue->approveMatch(1,$key,1,'idefix',$input);
$tickIdefix('match_waiting');
$tickIdefix('match_waiting');
check(count($writes)===2&&$writes[1]===['items'=>[['barcode'=>$barcode]]],'Onay bekleyen eşleşme tek kez onaylanır.');
$idefixState='ready_for_sale';
$tickIdefix('stock_required');
$tickIdefix('stock_waiting');
$stock=2;
$tickIdefix('approved');
check(count($writes)===3,'İdefix bir katalog oluşturma, bir eşleşme onayı ve bir stok/fiyat yazması yapar.');
$seller='12345678-aaaa-4bbb-8ccc-123456789abc';
$brand='12345678-aaaa-4bbb-8ccc-123456789abd';
$category='12345678-aaaa-4bbb-8ccc-123456789abe';
$attribute='12345678-aaaa-4bbb-8ccc-123456789abf';
$value='12345678-aaaa-4bbb-8ccc-123456789aba';
$pzConfig=['enabled'=>true,'sellerId'=>$seller,'apiKey'=>'fake','apiSecret'=>'fake','_publicationApproved'=>true];
$pzAuth=new Omnigo\PazaramaAuthClient(static fn()=>reply(['access_token'=>'header.'.base64_encode(json_encode(['client_seller_id'=>$seller])).'.signature','token_type'=>'Bearer','expires_in'=>300]));
$pzState='unapproved';$pzWrites=[];
$pz=new Omnigo\PazaramaListingPublication(function($method,$url,$headers,$body)use($barcode,$category,$attribute,$value,&$pzState,&$pzWrites){
    check(parse_url($url,PHP_URL_HOST)==='isortagimapi.pazarama.com','Pazarama doğru API konağını kullanır.');
    $path=parse_url($url,PHP_URL_PATH);
    $row=['code'=>$barcode,'stockCode'=>'SAMPLE-SKU','status'=>'Reddedildi'];
    return match($path){
        '/product/products/approved'=>reply(['success'=>true,'data'=>['nextCursor'=>null,'sellerProducts'=>$pzState==='approved'?[$row]:[]]]),
        '/product/products/unapproved'=>reply(['success'=>true,'data'=>$pzState==='unapproved'?[$row]:[],'hasNextPage'=>false]),
        '/category/getCategoryWithAttributes'=>reply(['success'=>true,'data'=>['id'=>$category,'attributes'=>[
            ['id'=>$attribute,'isRequired'=>true,'attributeValues'=>[['id'=>$value]]]]]]),
        '/product/create'=>(function()use(&$pzWrites,$method,$body){
            check($method==='POST','Pazarama oluşturma yöntemi doğrulanır.');
            $pzWrites[]=json_decode($body,true,32,JSON_THROW_ON_ERROR);
            return reply(['success'=>true,'data'=>['batchRequestId'=>'00000000-0000-0000-0000-000000000000','error'=>['errors'=>[]]]]);
        })(),
        default=>throw new RuntimeException('Beklenmeyen Pazarama fixture isteği.'),
    };
},$pzAuth);
$pzDraft=array_replace($draft,['brandId'=>$brand,'categoryId'=>$category,'attributes'=>[['name'=>$attribute,'value'=>$value]]]);
$pzItem=Omnigo\PazaramaListingPublication::payload($card,$pzDraft,4,$images);
try{$pz->submit($pzConfig,$pzItem,time()+20);throw new RuntimeException('Pazarama onaysız mevcut ilan atlanmamalı.');}
catch(DomainException){check($pzWrites===[],'Onay bekleyen veya reddedilmiş Pazarama ilanı yeniden oluşturulmaz.');}
$pzState='absent';
$pzReceipt=$pz->submit($pzConfig,$pzItem,time()+20);
check($pzReceipt===''&&$pzWrites[0]['products'][0]['Code']===$barcode&&$pzWrites[0]['products'][0]['Desi']===4&&
    $pzWrites[0]['products'][0]['attributes']===[['attributeId'=>$attribute,'attributeValueId'=>$value]],
    'Tek ürün sıfır BatchId ile kabul edilir, kategori ve desi gönderilir.');
check($pz->review($pzConfig,$pzReceipt,$barcode,time()+20,$pzItem)==='waiting','Sıfır BatchId ilan onayı anlamına gelmez.');
$pzState='approved';
check($pz->review($pzConfig,$pzReceipt,$barcode,time()+20,$pzItem)==='approved','Pazarama satıcı listesinden barkod ve stok kodu doğrulanır.');
$hbMerchant='6fc6d90d-ee1d-4372-b3a6-264b1275e9ff';
$hbConfig=['enabled'=>true,'environment'=>'sandbox','merchantId'=>$hbMerchant,'username'=>'fake',
    'serviceKey'=>'fake','userAgent'=>'test','_publicationApproved'=>true];
$hbDraft=array_replace($draft,['brandId'=>'Örnek marka','attributes'=>[['name'=>'00000MU','value'=>$images[0]]]]);
$hbItem=HepsiburadaListingPublication::payload($card,$hbDraft,24,1.25,$images);
$hbWrites=[];$hbStatus='PRE_MATCHED';$hbListed=false;$hbStock=0;$hbName='Tekil test ürünü';
$hb=new HepsiburadaListingPublication(function($method,$url,$headers,$body)use(
    $hbMerchant,$barcode,&$hbWrites,&$hbStatus,&$hbListed,&$hbStock,&$hbName
){
    check(in_array(parse_url($url,PHP_URL_HOST),['mpop-sit.hepsiburada.com','listing-external-sit.hepsiburada.com'],true),
        'Hepsiburada sandbox canlı ortama sapmaz.');
    $path=parse_url($url,PHP_URL_PATH);
    $row=['merchant'=>$hbMerchant,'merchantSku'=>'SAMPLE-SKU','hbSku'=>'HBTEST000001','productStatus'=>$hbStatus,
        'importStatus'=>'SUCCESS','barcode'=>$barcode,'productName'=>$hbName,'brand'=>'Örnek marka'];
    $success=['success'=>true,'code'=>0];
    if(str_contains($path,'/listings/')){
        if(!$hbListed&&str_contains($url,'merchantSkuList='))return ['status'=>404];
        return reply(['totalCount'=>$hbListed?1:0,'listings'=>$hbListed?[[
        'merchantSku'=>'SAMPLE-SKU','hepsiburadaSku'=>'HBTEST000001','availableStock'=>$hbStock,'price'=>125.00,
        ]]:[]]);
    }
    if(str_contains($path,'/all-products-of-merchant/'))return reply($success+['data'=>[],'number'=>0,'last'=>true]);
    if(str_ends_with($path,'/categories/34/attributes'))return reply($success+['data'=>['attributes'=>[['id'=>'00000MU','mandatory'=>true]]]]);
    if(str_ends_with($path,'/products/import')){
        check($method==='POST'&&str_contains($body,'filename="products.json"'),'Hepsiburada JSON dosyasını multipart form olarak alır.');
        preg_match('/\r\n\r\n(\[.*\])\r\n/sU',$body,$contents);
        $hbWrites[]=json_decode($contents[1],true,32,JSON_THROW_ON_ERROR);
        return reply($success+['data'=>['trackingId'=>'HB-TEST-1']]);
    }
    if(str_ends_with($path,'/products/approve-prematch')){
        $hbWrites[]=json_decode($body,true,32,JSON_THROW_ON_ERROR);
        return reply($success);
    }
    if(str_ends_with($path,'/products/status/HB-TEST-1')||str_ends_with($path,'/products/products-by-merchant-and-status'))
        return reply($success+['data'=>[$row],'last'=>true]);
    throw new RuntimeException('Beklenmeyen Hepsiburada fixture isteği.');
});
$hbListed=true;
try{$hb->submit($hbConfig,$hbItem,time()+20);throw new RuntimeException('Mevcut Hepsiburada ilanı yeniden gönderilmemeli.');}
catch(DomainException){check($hbWrites===[],'Mevcut Hepsiburada ilanına yazılmaz.');}
$hbListed=false;
$hbReceipt=$hb->submit($hbConfig,$hbItem,time()+20);
check($hbReceipt==='HB-TEST-1'&&$hbWrites[0][0]['merchant']===$hbMerchant&&
    $hbWrites[0][0]['attributes']['price']==='125,00','Hepsiburada doğru mağazaya fiyatı beklenen biçimde iletir.');
check($hbWrites[0][0]['attributes']['Image1']===$images[0]&&$hbWrites[0][0]['attributes']['00000MU']===$images[0],
    'Hepsiburada görsel adresini metin olarak alır ve rakamla başlayan zorunlu özellikler desteklenir.');
check($hb->review($hbConfig,$hbReceipt,$barcode,time()+20,$hbItem)==='action_required','Eşleşen Hepsiburada ürünü açık onay bekler.');
$hbMatch=$hb->matchDetails($hbConfig,$hbReceipt,$hbItem,time()+20);
$hbName='Değişen ürün';
try{$hb->approveMatch($hbConfig,$hbReceipt,$hbItem,$hbMatch['fingerprint'],time()+20);throw new RuntimeException('Değişen eşleşme onaylanmamalı.');}
catch(DomainException){check(count($hbWrites)===1,'Değişmiş Hepsiburada eşleşmesine onay gönderilmez.');}
$hbName=$hbMatch['name'];
$hb->approveMatch($hbConfig,$hbReceipt,$hbItem,$hbMatch['fingerprint'],time()+20);
check($hbWrites[1]===[['merchant'=>$hbMerchant,'merchantSkuList'=>['SAMPLE-SKU']]],'Onay yalnız doğrulanmış stok koduna gider.');
$hbStatus='MATCHED';$hbListed=true;
check($hb->review($hbConfig,$hbReceipt,$barcode,time()+20,$hbItem)==='waiting','Onay tek başına stok doğrulaması değildir.');
$hbStock=2;
check($hb->review($hbConfig,$hbReceipt,$barcode,time()+20,$hbItem)==='approved','Hepsiburada satıcı ilanında stok ve fiyat doğrulanır.');

$koctasConfig=['enabled'=>true,'apiKey'=>'00000000-0000-0000-0000-000000000042','shopId'=>'42','_publicationApproved'=>true];
$koctasDraft=array_replace($draft,['shippingTemplate'=>'SAMPLE-LOGISTICS']);
$koctasItem=KoctasListingPublication::payload($card,$koctasDraft,'SAMPLE-NEW',2);
$koctasCatalog=false;$koctasExisting=false;$koctasStock=0;$koctasWrites=[];
$koctas=new KoctasListingPublication(function($method,$url,$headers,$body)use(
    $barcode,&$koctasCatalog,&$koctasExisting,&$koctasStock,&$koctasWrites
){
    check(parse_url($url,PHP_URL_HOST)==='koctas.mirakl.net','Koçtaş yalnız resmi Mirakl konağını kullanır.');
    parse_str(parse_url($url,PHP_URL_QUERY),$query);
    check(($query['shop_id']??null)==='42','Koçtaş her istekte test satıcısı ile sınırlanır.');
    $path=parse_url($url,PHP_URL_PATH);
    if($path==='/api/products'){
        check(($query['product_references']??null)==='EAN|'.$barcode,'Koçtaş kataloğu barkodla aranır.');
        return reply(['products'=>$koctasCatalog?[[
            'product_id'=>$barcode,'product_id_type'=>'EAN','product_title'=>'Tekil test ürünü',
            'category_label'=>'Örnek kategori','product_sku'=>'KOCTAS-CATALOG-1',
        ]]:[]]);
    }
    if($method==='POST'&&$path==='/api/offers'){
        $koctasWrites[]=json_decode($body,true,32,JSON_THROW_ON_ERROR);
        return reply(['import_id'=>131],201);
    }
    if($path==='/api/offers/imports/131')return reply([
        'import_id'=>131,'status'=>'COMPLETE','lines_in_error'=>0,'lines_in_pending'=>0,'lines_in_success'=>1,
    ]);
    if($path==='/api/offers')return reply(['total_count'=>$koctasExisting?1:0,'offers'=>$koctasExisting?[[
        'shop_sku'=>'SAMPLE-SKU','product_sku'=>'KOCTAS-CATALOG-1','currency_iso_code'=>'TRY','quantity'=>$koctasStock,'price'=>125,
    ]]:[]]);
    throw new RuntimeException('Beklenmeyen Koçtaş fixture isteği.');
});
$catalogReceipt=$koctas->submit($koctasConfig,$koctasItem,time()+20);
check($koctas->review($koctasConfig,$catalogReceipt,$barcode,time()+20,$koctasItem)==='catalog_required'&&$koctasWrites===[],
    'Katalogda bulunmayan Koçtaş ürünü için teklif gönderilmez.');
$koctasCatalog=true;
$catalogReceipt=$koctas->submit($koctasConfig,$koctasItem,time()+20);
check($koctas->review($koctasConfig,$catalogReceipt,$barcode,time()+20,$koctasItem)==='action_required'&&$koctasWrites===[],
    'Katalog ürünü için teklif açılması açık onay bekler.');
$match=$koctas->matchDetails($koctasConfig,$catalogReceipt,$koctasItem,time()+20);
$koctasExisting=true;
try{$koctas->approveMatch($koctasConfig,$catalogReceipt,$koctasItem,$match['fingerprint'],time()+20);throw new RuntimeException('Mevcut Koçtaş teklifi güncellenmemeli.');}
catch(DomainException){check($koctasWrites===[],'Katalog incelemesinden sonra oluşan Koçtaş teklifi korunur.');}
$koctasExisting=false;
$offerReceipt=$koctas->approveMatch($koctasConfig,$catalogReceipt,$koctasItem,$match['fingerprint'],time()+20);
check(count($koctasWrites)===1&&$koctasWrites[0]===['offers'=>[$koctasItem]],'Koçtaş tek onaylı teklif alır.');
$koctasExisting=true;
check($koctas->review($koctasConfig,$offerReceipt,$barcode,time()+20,$koctasItem)==='waiting','Koçtaş makbuzu tek başına stok doğrulaması değildir.');
$koctasStock=2;
check($koctas->review($koctasConfig,$offerReceipt,$barcode,time()+20,$koctasItem)==='approved','Koçtaş teklifin ürün kimliğini, stoğunu ve fiyatını doğrular.');
echo "İdefix, Hepsiburada, Koçtaş, PttAVM ve Pazarama sözleşmeleri örnek API yanıtlarıyla geçti.\n";

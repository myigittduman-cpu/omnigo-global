<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{PttavmStockGateway,KoctasStockGateway,KoctasOfferPricing,IdefixStockGateway,MarketplaceStockFailure,StockGatewayHttp};
$checks=0;
function check660(bool $condition,string $message):void{global $checks;$checks++;if(!$condition)throw new RuntimeException($message);}
function rejects660(callable $call,string $message):void{try{$call();}catch(DomainException|InvalidArgumentException|MarketplaceStockFailure){check660(true,$message);return;}throw new RuntimeException($message);}
$requests=[];$reply=[];
$transport=function($method,$url,$headers,$body,$deadline)use(&$requests,&$reply){$requests[]=compact('method','url','headers','body');return ['status'=>200,'body'=>json_encode($reply,JSON_THROW_ON_ERROR)];};
$ptt=new PttavmStockGateway($transport,fn($sku,$remote)=>'seller-barcode');
$pttConfig=['enabled'=>true,'sellerId'=>51,'apiKey'=>'fixture-key','accessToken'=>'fixture-token'];
$tokenConfig=['enabled'=>true,'apiKey'=>'fixture-key','accessToken'=>'fixture-token'];
$reply=[['shopId'=>51],['shopId'=>51]];
$resolved=$ptt->configuration($tokenConfig,time()+20);
check660($resolved===[...$tokenConfig,'sellerId'=>'51']&&!isset($tokenConfig['sellerId']),'Token kapsamındaki mağaza katalogdan doğrulanır; kayıtlı anahtarlar değiştirilmez.');
$identityRequest=array_pop($requests);
parse_str(parse_url($identityRequest['url'],PHP_URL_QUERY),$identityQuery);
check660($identityRequest['method']==='GET'&&str_ends_with(parse_url($identityRequest['url'],PHP_URL_PATH),'/products/search')&&$identityQuery===['categoryId'=>'0','subCategoryId'=>'0','isActive'=>'false','isInStock'=>'false','merchantCategoryId'=>'0','searchPage'=>'0'],'Kimlik kontrolü stok dışındaki ürünleri de kapsayan salt okuma isteğidir.');
$reply=[];rejects660(fn()=>$ptt->configuration($tokenConfig,time()+20),'Boş katalog mağaza kimliği kabul edilmez.');array_pop($requests);
$reply=[['shopId'=>51],['shopId'=>52]];rejects660(fn()=>$ptt->configuration($tokenConfig,time()+20),'Karışık mağaza kataloğu gönderime açılmaz.');array_pop($requests);
$reply=[['shopId'=>null]];rejects660(fn()=>$ptt->configuration($tokenConfig,time()+20),'Kimliksiz katalog gönderime açılmaz.');array_pop($requests);
$reply=[['shopId'=>52]];rejects660(fn()=>$ptt->configuration($pttConfig,time()+20),'Yapılandırılmış mağaza kimliği farklı token ile geçersiz kılınmaz.');array_pop($requests);
$legacyRow=['urunId'=>15,'shopId'=>51,'rowCount'=>1,'aktif'=>false,'mevcut'=>false,'miktar'=>0];
foreach([
    ['MODEL-3','model-3-391',null],
    ['MODEL-3','model-3-1','4006381333931'],
    ['MODEL-3','model-3-000001','invalid'],
    ['ÜRÜN-İ','ürün-i-916',null],
    ['ÜRÜN-I','ürün-İ-1018',null],
    ['ÜRÜN-İ',"ürün-i\u{0307}-7",null],
] as [$requestedSku,$legacySku,$legacyEan]){
    $reply=[ $legacyRow+['urunKodu'=>$legacySku,'barkod'=>$legacySku,'ean'=>$legacyEan] ];
    try{
        $ptt->requireMissingOffer($pttConfig,$requestedSku,'8434778029512',time()+20);
        throw new RuntimeException('Eski satıcı kodu varken mükerrer ilan engellenmedi.');
    }catch(DomainException $error){
        check660(str_contains($error->getMessage(),'doğrulayın'),'Son ek kimlik kanıtı sayılmadan inceleme istenir.');
    }
    check660(array_column($requests,'method')===['GET'],'Olası kod çakışmasında sadece katalog okunur.');
    $requests=[];
}
foreach([
    ['model-30-391','model-30-391',null],
    ['model-3-1234567','model-3-1234567',null],
    ['model-3-blue','model-3-blue',null],
    ['model-3-1-2','model-3-1-2',null],
    ['model-3-391','other-seller-code',null],
    ['model-3-391','model-3-391',[['id'=>1]]],
] as [$otherSku,$otherCode,$variants]){
    $reply=[$legacyRow+['urunKodu'=>$otherSku,'barkod'=>$otherCode,'variantListesi'=>$variants]];
    $ptt->requireMissingOffer($pttConfig,'MODEL-3','8434778029512',time()+20);
    check660(array_column($requests,'method')===['GET'],'Farklı model ve varyant kodlarından satıcı eki çıkarılmaz.');
    $requests=[];
}
$reply=['urunId'=>15,'urunKodu'=>'SKU-1','shopId'=>51,'barkod'=>'seller-barcode','miktar'=>5,'aktif'=>true,'kdVsiz'=>19499.166,'kdVli'=>0,'kdvOran'=>20,'iskonto'=>0,'variantListesi'=>null];
$source=$ptt->read($pttConfig,'SKU-1',time()+20,'15');
check660($source['quantity']===5&&$source['salePriceCents']===2339900,'PttAVM güncel adet ve KDV dahil fiyatı okunur.');
check660(str_contains($requests[0]['url'],'barcode=seller-barcode'),'GTIN yerine doğrulanan gerçek güncelleme barkodu okunur.');
$inactive=[...$reply,'aktif'=>false,'mevcut'=>true,'ean'=>'MERCHANT-001'];
$priceRequests=[];
$priceGateway=new PttavmStockGateway(static function($method,$url,$headers,$body)use(&$inactive,&$priceRequests){
    if($method==='GET')return ['status'=>200,'body'=>json_encode($inactive,JSON_THROW_ON_ERROR)];
    $priceRequests[]=json_decode($body,true,16,JSON_THROW_ON_ERROR);
    return ['status'=>200,'body'=>json_encode(['success'=>true,'countOfProductsToBeProcessed'=>1,'trackingId'=>'price-track'],JSON_THROW_ON_ERROR)];
},fn($sku,$remote)=>'seller-barcode');
$prepare=static fn()=>$priceGateway->prepareActivationPrice($pttConfig,'SKU-1','15','MERCHANT-001',5,2300000,time()+20);
$before=$inactive;
foreach([['ean'=>'DIFFERENT'],['gtin'=>'other'],['aktif'=>true],['mevcut'=>false],['miktar'=>4],['iskonto'=>20]] as $difference){
    $inactive=[...$before,...$difference];
    rejects660($prepare,'PTT AVM fiyat hazırlığı ancak kapalı ve tam eşleşen ilanda yapılır.');
}
$inactive=$before;
check660($priceRequests===[]&&$priceGateway->prepareActivationPrice($pttConfig,'SKU-1','15','MERCHANT-001',5,2339900,time()+20)===null,'Aynı fiyata tekrar yazılmaz.');
$prepare();
check660($priceRequests===[['items'=>[['barcode'=>'seller-barcode','priceWithoutVAT'=>19166.667]]]],'Kapalı ilanda yalnız KDV hariç fiyat hazırlanır.');
rejects660(fn()=>$priceGateway->submitPrice($pttConfig,[...$source,'saleActive'=>false],2300000,time()+20),'Normal fiyat komutu kapalı ilanda çalışmaz.');
$priceRequests=[];
$stageQuantity=static fn(int $quantity=3,int $expected=5)=>$priceGateway->prepareActivationQuantity(
    $pttConfig,'SKU-1','15','MERCHANT-001',$expected,2339900,$quantity,time()+20);
foreach([['ean'=>'OTHER'],['gtin'=>'OTHER'],['aktif'=>true],['aktif'=>null],['mevcut'=>false],['miktar'=>6],
    ['kdVsiz'=>35000],['iskonto'=>25],['variantListesi'=>[['variantBarkod'=>'v']]],['shopId'=>52],['urunId'=>16]] as $difference){
    $inactive=[...$before,...$difference];
    rejects660($stageQuantity,'PTT AVM yalnızca teyit edilen kapalı ilan için stok hazırlar.');
}
$inactive=$before;
foreach([0,10000] as $quantity)rejects660(fn()=>$stageQuantity($quantity),'Geçersiz açılış stoğu gönderilmez.');
rejects660(fn()=>$priceGateway->submit($pttConfig,[...$source,'saleActive'=>false],3,time()+20),'Normal stok komutu kapalı ilanda çalışmaz.');
check660($stageQuantity(5)===null&&$priceRequests===[],'Aynı adetle tekrar yazılmaz.');
check660(\Omnigo\StockGatewayReceipt::split($stageQuantity())[1]===3,'Takip kaydı hedef adedi içerir.');
$inactive=[...$before,'miktar'=>0,'mevcut'=>false];
$stageQuantity(2,0);
check660($priceRequests===[['items'=>[['barcode'=>'seller-barcode','quantity'=>3]]],['items'=>[['barcode'=>'seller-barcode','quantity'=>2]]]],
    'Kapalı ve stoksuz ilanlar için sadece adet yazılır, fiyat ve satış durumu korunur.');
$inactive=$before;
$reply['shopId']=52;rejects660(fn()=>$ptt->read($pttConfig,'SKU-1',time()+20,'15'),'Başka mağazaya yazılmaz.');$reply['shopId']=51;
$reply['variantListesi']=[['variantBarkod'=>'v']];rejects660(fn()=>$ptt->read($pttConfig,'SKU-1',time()+20,'15'),'Varyant toplamı tek ürün sayılmaz.');
$reply=['success'=>true,'countOfProductsToBeProcessed'=>1,'trackingId'=>'track-1'];
$receipt=$ptt->submit($pttConfig,$source,0,time()+20);$payload=json_decode(end($requests)['body'],true);
check660($payload===['items'=>[['barcode'=>'seller-barcode','quantity'=>0]]],'PttAVM sıfır stok gönderiminde fiyat ve aktiflik değişmez.');
$ptt->submitPrice($pttConfig,$source,2345678,time()+20);$payload=json_decode(end($requests)['body'],true);
check660($payload===['items'=>[['barcode'=>'seller-barcode','priceWithoutVAT'=>19547.317]]],'Net fiyat kullanan ilanda yalnız net tutar gönderilir.');
$grossListing=$source;$grossListing['netPriceVatRate']=null;
$ptt->submitPrice($pttConfig,$grossListing,2345678,time()+20);$payload=json_decode(end($requests)['body'],true);
check660($payload===['items'=>[['barcode'=>'seller-barcode','priceWithVAT'=>23456.78]]],'PttAVM satış fiyatı KDV dahil gider; stok, KDV ve indirim yazılmaz.');
rejects660(fn()=>$ptt->submit($pttConfig,$source,10000,time()+20),'PttAVM üst sınır sessizce kırpılmaz.');
rejects660(fn()=>$ptt->submitPrice($pttConfig,$source,100,time()+20),'PttAVM fiyat alt sınırı korunur.');
$reply=['trackingId'=>'track-1','status'=>'COMPLETED','productsSubTrackingResult'=>['countOfTotalProducts'=>1,'productBasedInfos'=>[['barcode'=>'seller-barcode','status'=>'COMPLETED','failureReasons'=>[]]]]];
check660($ptt->status($pttConfig,$receipt,time()+20)==='done','PttAVM takip sonucu tekil barkodla doğrulanır.');
check660(end($requests)['method']==='GET'&&end($requests)['body']===null,'PttAVM canlı sonuç uç noktası gövdesiz GET ile sorgulanır.');
$fallbackMethods=[];
$fallback=new PttavmStockGateway(static function($method)use(&$fallbackMethods,$reply){
    $fallbackMethods[]=$method;
    return ['status'=>$method==='GET'?405:200,'body'=>json_encode($reply,JSON_THROW_ON_ERROR)];
});
check660($fallback->status($pttConfig,$receipt,time()+20)==='done'&&$fallbackMethods===['GET','POST'],
    'GET desteklenmeyen ortamda dokümandaki salt okuma yöntemi kullanılır.');
$reply['productsSubTrackingResult']['productBasedInfos'][0]['barcode']='other';rejects660(fn()=>$ptt->status($pttConfig,$receipt,time()+20),'Başka barkodun sonucu başarı sayılmaz.');
$reply=['trackingId'=>'track-1','status'=>'InProgress'];check660($ptt->status($pttConfig,$receipt,time()+20)==='pending','İşleniyor sonucu kesin başarı sayılmaz.');
$reply=['trackingId'=>'track-1','status'=>'Cancelled'];check660($ptt->status($pttConfig,$receipt,time()+20)==='failed','PttAVM reddi görünür.');

$offer=['offer_id'=>91,'shop_sku'=>'SKU-1','quantity'=>5,'active'=>true,'currency_iso_code'=>'TRY','price'=>120,
 'all_prices'=>[['channel_code'=>null,'unit_origin_price'=>120,'unit_discount_price'=>null,'volume_prices'=>[['quantity_threshold'=>1,'unit_origin_price'=>120,'unit_discount_price'=>null]]]],'warehouses'=>null];
$koctasTransport=function($method,$url,$headers,$body,$deadline)use(&$requests,&$reply,&$offer){$requests[]=compact('method','url','headers','body');return ['status'=>200,'body'=>json_encode(str_contains($url,'/account?')?['shop_id'=>73]:($method==='GET'&&str_contains($url,'/offers/91?')?$offer:$reply),JSON_THROW_ON_ERROR)];};
$koctas=new KoctasStockGateway($koctasTransport);$kc=['enabled'=>true,'shopId'=>73,'apiKey'=>'00000000-0000-0000-0000-000000000001'];
$ks=$koctas->read($kc,'SKU-1',time()+20,'91');check660($ks['salePriceCents']===12000,'Koçtaş fiyatı TL olarak doğrulanır.');
$offer['shop_sku']='other';rejects660(fn()=>$koctas->read($kc,'SKU-1',time()+20,'91'),'Koçtaş farklı SKU reddedilir.');$offer['shop_sku']='SKU-1';
$reply=['import_id'=>'import-1'];$kr=$koctas->submit($kc,$ks,0,time()+20);$request=end($requests);
check660(str_contains($request['url'],'/stock/imports?shop_id=73')&&str_contains($request['body'],'SKU-1;0;;update'),'Koçtaş stok yalnız seçili mağazanın tek SKU kaydına gider.');
check660(!str_contains($request['body'],'price')&&!str_contains($request['body'],'leadtime'),'Koçtaş stok aktarımı fiyat veya kargo kuralını sıfırlamaz.');
$offer['active']=false;$offer['quantity']=0;$offer['inactivity_reasons']=['SHOP_NOT_OPEN','ZERO_QUANTITY'];
$closed=$koctas->read($kc,'SKU-1',time()+20,'91');$koctas->submit($kc,$closed,5,time()+20);
check660(!$closed['saleActive']&&$closed['writeEligible']&&!str_contains(end($requests)['body'],'active'),'Kapalı mağazanın adedi güncellenirken açma komutu gönderilmez.');
$offer['inactivity_reasons'][]='UNKNOWN_REASON';$blocked=$koctas->read($kc,'SKU-1',time()+20,'91');
rejects660(fn()=>$koctas->submit($kc,$blocked,5,time()+20),'Bilinmeyen kapanma nedeni atlanamaz.');
$offer['active']=true;$offer['quantity']=5;$offer['inactivity_reasons']=[];
$koctas->submitPrice($kc,$ks,12345,time()+20);$request=end($requests);
check660(str_contains($request['url'],'/pricing/imports?shop_id=73')&&str_contains($request['body'],'SKU-1;123.45;'),'Koçtaş fiyat ayrı CSV servisine gider.');
check660(!str_contains($request['body'],'quantity')&&!str_contains($request['body'],'logistic'),'Koçtaş fiyat aktarımı stok ve lojistik bilgilerini değiştirmez.');
$complex=$ks;$complex['offer']['all_prices'][]=$complex['offer']['all_prices'][0];$before=count($requests);
rejects660(fn()=>$koctas->submitPrice($kc,$complex,12345,time()+20),'Çoklu fiyatlar sessizce silinmez.');check660(count($requests)===$before,'Koruma yazmadan önce çalışır.');
$reply=['import_id'=>'import-1','shop_id'=>73,'status'=>'COMPLETE','lines_in_error'=>0,'lines_in_success'=>1];check660($koctas->status($kc,$kr,time()+20)==='done','Koçtaş stok sonucu doğrulanır.');
$reply['shop_id']=74;rejects660(fn()=>$koctas->status($kc,$kr,time()+20),'Koçtaş sonuç mağazası da eşleşmelidir.');
$reply=['data'=>[['import_id'=>'import-1','shop_id'=>73,'status'=>'COMPLETE','lines_in_error'=>1,'lines_in_success'=>0]]];check660($koctas->priceStatus($kc,$kr,12345,time()+20)==='failed','Koçtaş fiyat satır hatası başarı sayılmaz.');
$discount=$ks;$discount['offer']['all_prices'][0]=['unit_origin_price'=>120,'unit_discount_price'=>100,'discount_start_date'=>'2020-01-01T00:00:00Z','discount_end_date'=>'2099-01-01T00:00:00Z'];
check660(str_contains(KoctasOfferPricing::csv($discount,11000),'SKU-1;120.00;110.00;2020-01-01T00:00:00Z;2099-01-01T00:00:00Z'),'Koçtaş kampanya tarihleri ve temel fiyat korunur.');

$idefix=new IdefixStockGateway($transport);$ic=['enabled'=>true,'vendorId'=>12,'apiKey'=>'stage-key','apiSecret'=>'stage-secret'];
$reply=['items'=>[['barcode'=>'bar-1','stockCode'=>'SKU-1','price'=>123.45,'inventoryQuantity'=>5]],'totalCount'=>1];
$is=$idefix->read($ic,'SKU-1',time()+20,'bar-1');check660($is['quantity']===5&&$is['salePriceCents']===12345,'İdefix havuz yerine envanter fiyat ve stoğunu okur.');
$stockOnly=['_idefixStockApproved'=>true,'_requireOpenListing'=>true]+$ic;
rejects660(fn()=>$idefix->read($stockOnly,'SKU-1',time()+20,'bar-1'),'Missing listing status');
$reply['items'][0]['active']=false;
rejects660(fn()=>$idefix->read($stockOnly,'SKU-1',time()+20,'bar-1'),'Closed listing');
$reply['items'][0]['active']=true;
$active=$idefix->read($stockOnly,'SKU-1',time()+20,'bar-1');
$reply=['batchRequestId'=>'stock-test'];
$before=count($requests);
rejects660(fn()=>$idefix->submitPrice($stockOnly,$active,12000,time()+20),'Stock approval cannot set a price');
rejects660(fn()=>$idefix->submit(['_requireOpenListing'=>false]+$stockOnly,$active,0,time()+20),'Unchecked listing');
rejects660(fn()=>$idefix->read(['vendorId'=>'954']+$ic,'SKU-1',time()+20,'bar-1'),'Test seller on production');
rejects660(fn()=>$idefix->read(['environment'=>'stgae']+$ic,'SKU-1',time()+20,'bar-1'),'Unsupported environment');
check660(count($requests)===$before,'Rejected requests never reach the transport');
$idefix->submit($stockOnly,$active,0,time()+20);
check660(json_decode(end($requests)['body'],true)===['items'=>[['barcode'=>'bar-1','inventoryQuantity'=>0]]],'Only the exact stock field is written');
$before=count($requests);rejects660(fn()=>$idefix->submit($ic,$is,3,time()+20),'Entegra aktif canlı bağlantısında onaysız İdefix gönderimi yapılmaz.');check660(count($requests)===$before,'İdefix onayı yoksa HTTP yazma isteği çıkmaz.');
$stage=[...$ic,'environment'=>'stage'];$reply=['batchRequestId'=>'batch-1'];$ir=$idefix->submit($stage,$is,0,time()+20);$request=end($requests);
check660(str_starts_with($request['url'],'https://ide-pimapi.idefiks.net/api/connector/')&&json_decode($request['body'],true)===['items'=>[['barcode'=>'bar-1','inventoryQuantity'=>0]]],'Stage stoğu ayrı domaine ve yalnız değişen alanla gider.');
$idefix->submitPrice($stage,$is,15000,time()+20);check660(json_decode(end($requests)['body'],true)===['items'=>[['barcode'=>'bar-1','price'=>150]]],'İdefix fiyat gönderimi teslimat, karşılaştırma fiyatı ve stok alanlarına dokunmaz.');
$reply=['batchRequestId'=>'batch-1','status'=>'COMPLETED','items'=>[['barcode'=>'bar-1','status'=>'decline','failureReasons'=>'CATALOG_PRICE_LOCKED']]];check660($idefix->status($stage,$ir,time()+20)==='failed','İdefix kilitli fiyat hatası görünür.');
$reply['items'][0]=['barcode'=>'bar-1','status'=>'completed'];check660($idefix->status($stage,$ir,time()+20)==='done','İdefix takip barkodu doğrulanır.');
rejects660(fn()=>(new StockGatewayHttp($transport))->request('GET','https://koctas.mirakl.net.evil.test/api',[],null,time()+10),'Anahtarlar başka sunucuya gönderilmez.');
echo "Ek pazaryeri gönderimleri: $checks kontrol geçti.\n";

<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{CiceksepetiStockGateway,MediaMarktStockGateway,TrendyolStockGateway,N11StockGateway,MarketplaceStockFailure};

$checks=0;
function check(bool $condition,string $label):void{
    global $checks;if(!$condition)throw new RuntimeException($label);$checks++;
}
function blocked(callable $call,string $label):void{
    try{$call();}catch(DomainException|MarketplaceStockFailure){check(true,$label);return;}
    throw new RuntimeException($label);
}
final class StockFixtureHttp
{
    public array $response=[],$requests=[];
    public int $status=200,$retryAfter=25;
    public function call(string $method,string $url,array $headers,?string $json,int $deadline):array{
        $this->requests[]=[$method,$url,$headers,$json===null?null:json_decode($json,true,64,JSON_THROW_ON_ERROR)];
        return ['status'=>$this->status,'body'=>json_encode($this->response,JSON_THROW_ON_ERROR),'retryAfter'=>$this->retryAfter];
    }
    public function last():array{return end($this->requests);}
}

$deadline=time()+60;$sku='STK/İ 01';$barcode='01234X';
$tr=['enabled'=>true,'supplierId'=>'101','apiKey'=>'test-key','apiSecret'=>'test-secret'];
$trHttp=new StockFixtureHttp();$trGateway=new TrendyolStockGateway($trHttp->call(...));
$variant=['supplierId'=>101,'stockCode'=>$sku,'barcode'=>$barcode,'onSale'=>true,'stock'=>['quantity'=>4],'price'=>['salePrice'=>120.50]];
$product=['title'=>'Örnek ürün','variants'=>[$variant]];
$catalog=['totalElements'=>1,'totalPages'=>1,'page'=>0,'size'=>100,'content'=>[$product]];
$trHttp->response=$catalog;$listing=$trGateway->read($tr,$sku,$deadline);
[$method,$url,$headers]=$trHttp->last();parse_str(parse_url($url,PHP_URL_QUERY),$query);
check($method==='GET'&&str_starts_with($url,'https://apigw.trendyol.com/integration/product/sellers/101/products/approved?')&&$query['stockCode']===$sku&&$query['supplierId']==='101','Trendyol V2 mağaza ve tam kod sorgusu');
check(in_array('Authorization: Basic '.base64_encode('test-key:test-secret'),$headers,true)&&in_array('User-Agent: 101 - OmnigoGlobal',$headers,true),'Trendyol satıcı doğrulaması');
check($listing['quantity']===4&&$listing['saleActive']===true&&$listing['remoteIds']===[$barcode]&&$listing['merchantSku']===$sku,'Trendyol katalog kimliği ve satılabilir stok');
$id='c57e3453-2c00-11f0-aa3a-be9298facace-1746718627';$trHttp->response=['batchRequestId'=>$id];$receipt=$trGateway->submit($tr,$listing,0,$deadline);
[$method,$url,,$body]=$trHttp->last();
check($method==='POST'&&$url==='https://apigw.trendyol.com/integration/inventory/sellers/101/products/price-and-inventory'&&$body===['items'=>[['barcode'=>$barcode,'quantity'=>0]]],'Trendyol gerçek barkod ile sıfır stok; fiyat alanları yollanmaz');
check(strlen($receipt)<=100,'Makbuz veri tabanı sınırına sığmalı');
foreach([[2100000,21000],[1800099,20000]] as [$sale,$expectedList]){
    $trHttp->response=['batchRequestId'=>$id];
    $trGateway->submitPrice($tr,array_replace($listing,['listPriceCents'=>2000000]),$sale,$deadline);
    $sent=$trHttp->last()[3]['items'][0];
    check($sent===['barcode'=>$barcode,'salePrice'=>$sale/100,'listPrice'=>$expectedList],'Satış fiyatı listeyi yalnız gerektiğinde yükseltir; stok gönderilmez');
}
blocked(fn()=>$trGateway->submitPrice($tr,$listing,2100000,$deadline),'Kaynak liste fiyatı eksikse mevcut liste fiyatı ezilmez');
$batch=['batchRequestId'=>$id,'batchRequestType'=>'ProductInventoryUpdate','failedItemCount'=>0,'items'=>[['requestItem'=>['barcode'=>$barcode,'quantity'=>0],'status'=>'SUCCESS','failureReasons'=>[]]]];
$trHttp->response=$batch;
check($trGateway->status($tr,$receipt,$deadline)==='done'&&$trHttp->last()[1]==='https://apigw.trendyol.com/integration/product/sellers/101/products/batch-requests/'.$id,'Üst durum olmayan barkod bazlı Trendyol başarısı');
$trHttp->response['items'][0]['status']='IN_PROGRESS';check($trGateway->status($tr,$receipt,$deadline)==='pending','Trendyol sırada');
$trHttp->response['items'][0]['status']='FAILED';check($trGateway->status($tr,$receipt,$deadline)==='failed','Trendyol satır hatası');
$trHttp->response=$batch;$trHttp->response['items'][0]['requestItem']['barcode']='BASKA';
blocked(fn()=>$trGateway->status($tr,$receipt,$deadline),'Başka varyantın sonucu kabul edilmedi');
$trHttp->response=$batch;$trHttp->response['items'][0]['requestItem']['quantity']=1;
blocked(fn()=>$trGateway->status($tr,$receipt,$deadline),'Yanlış adetli Trendyol makbuzu');
$trHttp->response=$catalog;$trHttp->response['content'][0]['variants'][0]['stock']['quantity']=0;$trHttp->response['content'][0]['variants'][0]['onSale']=false;
$zero=$trGateway->read($tr,$sku,$deadline);check($zero['quantity']===0&&$zero['saleActive']===false&&$zero['remoteIds']===$listing['remoteIds'],'Trendyol sıfırlanan pasif ilan geri okundu');
blocked(fn()=>$trGateway->submit($tr,$zero,1,$deadline),'Pasif Trendyol ilanı değiştirilemez');
$trHttp->response=$catalog;$trHttp->response['content'][0]['variants'][]=[...$variant,'barcode'=>'ikinci'];
blocked(fn()=>$trGateway->read($tr,$sku,$deadline),'Aynı stockCode iki barkoda ait');
$trHttp->response=$catalog;$trHttp->response['content'][0]['variants'][0]['supplierId']=999;
blocked(fn()=>$trGateway->read($tr,$sku,$deadline),'Yabancı Trendyol mağazası');
$trHttp->response=$catalog;$trHttp->response['content'][0]['variants'][0]['barcode']=' '.$barcode;
blocked(fn()=>$trGateway->read($tr,$sku,$deadline),'Kaynak barkodu kırparak yazma kimliği oluşturulamaz');
$trHttp->response=$catalog;$trHttp->response['content'][0]['variants'][0]['stock']['quantity']=null;
blocked(fn()=>$trGateway->read($tr,$sku,$deadline),'Eksik adet sıfır gibi alınmaz');

// Each closed sibling must resolve independently without opening a listing.
foreach (['CLOSED1','CLOSED2'] as $sibling) {
    $trHttp->response=$catalog;
    $trHttp->response['content'][0]['variants'][0]=array_replace($variant,['barcode'=>$sibling,'onSale'=>false]);
    $closed=Omnigo\MarketplaceStockJob::read($trGateway,$tr,$sku,$sibling,$deadline);
    check($closed['barcode']===$sibling&&!$closed['saleActive']&&$trHttp->last()[0]==='GET'
        &&str_contains($trHttp->last()[1],'barcode='.$sibling),'Read only the selected closed sibling');
}

// Exercise the exact shared preflight used by stock and price workers without sending live requests.
$empty=['content'=>[],'totalPages'=>0,'totalElements'=>0,'page'=>0,'size'=>100];
$padded=$catalog;
$padded['content'][0]['variants'][0]['stockCode']=$sku.' ';
$padded['content'][0]['variants'][0]['price']['listPrice']=150;
$lookup=new TrendyolStockGateway(static function($method,$url,$headers,$body,$deadline)use(&$empty,&$padded,$sku,$barcode,$trHttp){
    if($method==='GET'){
        parse_str(parse_url($url,PHP_URL_QUERY),$params);
        if(($params['stockCode']??null)===$sku&&!isset($params['barcode']))$trHttp->response=$empty;
        elseif(($params['barcode']??null)===$barcode&&!isset($params['stockCode']))$trHttp->response=$padded;
        else throw new RuntimeException('Unexpected lookup');
    }
    return $trHttp->call($method,$url,$headers,$body,$deadline);
});
$readVariant=fn()=>Omnigo\MarketplaceStockJob::read($lookup,$tr,$sku,$barcode,$deadline);
$start=count($trHttp->requests);
$resolved=$readVariant();
check(count($trHttp->requests)===$start+1&&str_contains($trHttp->last()[1],'barcode='.$barcode),'A known barcode must not resolve a sibling by shared SKU');
check($resolved['barcode']===$barcode&&$resolved['merchantSku']===$sku&&$resolved['quantity']===4&&$resolved['salePriceCents']===12050,'Padded SKU verified by stored barcode');
$trHttp->response=['batchRequestId'=>$id];
$lookup->submit($tr,$resolved,4,$deadline);
check($trHttp->last()[3]['items']===[['barcode'=>$barcode,'quantity'=>4]],'Stock request preserves price');
$lookup->submitPrice($tr,$resolved,12050,$deadline);
$sent=$trHttp->last()[3]['items'][0];
check($sent['barcode']===$barcode&&!isset($sent['quantity'])&&(float)$sent['salePrice']===120.50,'Price request preserves stock');
$original=$padded;
foreach([['supplierId'=>102],['barcode'=>' '.$barcode],['barcode'=>'OTHER','stockCode'=>$sku],['stockCode'=>'OTHER '],['stockCode'=>$sku."\t"]] as $invalid){
    $padded=$original;
    $padded['content'][0]['variants'][0]=array_replace($padded['content'][0]['variants'][0],$invalid);
    blocked($readVariant,'Reject invalid variant identity');
}
$padded=$original;
$padded['content'][0]['variants'][]=array_replace($variant,['barcode'=>'OTHER']);
blocked($readVariant,'Reject duplicate SKU');
$padded=$original;
$padded['totalPages']=2;
blocked($readVariant,'Do not retry ambiguous responses');
blocked(fn()=>$lookup->read($tr,$sku,$deadline),'No barcode fallback without stored identity');

$n11=['enabled'=>true,'apiKey'=>'test-key','apiSecret'=>'test-secret','sellerId'=>'103'];
$nHttp=new StockFixtureHttp();$nGateway=new N11StockGateway($nHttp->call(...));
$item=['n11ProductId'=>10203040506,'sellerId'=>103,'stockCode'=>$sku,'quantity'=>9,'sender'=>'SELLER','status'=>'Active','saleStatus'=>'On_Sale'];
$nPage=['content'=>[$item],'totalElements'=>1,'totalPages'=>1];$nHttp->response=$nPage;
$listing=$nGateway->read($n11,$sku,$deadline);[$method,$url,$headers]=$nHttp->last();parse_str(parse_url($url,PHP_URL_QUERY),$query);
check($method==='GET'&&str_starts_with($url,'https://api.n11.com/ms/product-query?')&&$query['sender']==='SELLER'&&$query['stockCode']===$sku,'n11 yalnız satıcı deposu ve tam stok kodu');
check(in_array('appKey: test-key',$headers,true)&&in_array('appSecret: test-secret',$headers,true),'n11 satıcı anahtarları');
check($listing['quantity']===9&&$listing['saleActive']===true&&$listing['remoteIds']===['10203040506']&&$listing['merchantSku']===$sku,'n11 ürün kimliği ve stok');
$nHttp->response=['id'=>362,'type'=>'SKU_UPDATE','status'=>'IN_QUEUE'];$nReceipt=$nGateway->submit($n11,$listing,0,$deadline);
[$method,$url,,$body]=$nHttp->last();
check($method==='POST'&&$url==='https://api.n11.com/ms/product/tasks/price-stock-update'&&$body===['payload'=>['integrator'=>'OmnigoGlobal','skus'=>[['stockCode'=>$sku,'quantity'=>0]]]],'n11 yalnız stok, döviz ve fiyat alanı yok');
$detail=['taskId'=>362,'status'=>'PROCESSED','skus'=>['totalElements'=>1,'content'=>[['taskId'=>362,'ownerId'=>103,'itemCode'=>$sku,'status'=>'SUCCESS','reasons'=>['Başarılı'],'sku'=>['stock'=>0]]]]];
$nHttp->response=['taskId'=>362,'status'=>'IN_QUEUE'];check($nGateway->status($n11,$nReceipt,$deadline)==='pending','n11 kuyruğa alındı henüz sonuç değil');
[$method,$url,,$body]=$nHttp->last();check($method==='POST'&&$url==='https://api.n11.com/ms/product/task-details/page-query'&&$body['taskId']===362,'n11 salt okunur görev sorgusunun POST biçimi');
$nHttp->response=$detail;check($nGateway->status($n11,$nReceipt,$deadline)==='done','n11 görev ve satır başarılı');
$nHttp->response['skus']['content'][0]['status']='FAIL';check($nGateway->status($n11,$nReceipt,$deadline)==='failed','n11 genel işlem tamamlandığı halde satır başarısız');
$nHttp->response=$detail;$nHttp->response['skus']['content'][0]['ownerId']=555;blocked(fn()=>$nGateway->status($n11,$nReceipt,$deadline),'n11 başka satıcının görev satırı');
$nHttp->response=$detail;$nHttp->response['skus']['content'][0]['itemCode']='S-OTHER';blocked(fn()=>$nGateway->status($n11,$nReceipt,$deadline),'n11 başka stok koduna ait görev');
$nHttp->response=$detail;$nHttp->response['skus']['content'][0]['sku']['stock']=7;blocked(fn()=>$nGateway->status($n11,$nReceipt,$deadline),'n11 başka adede ait görev');
$nHttp->response=['id'=>362,'type'=>'PRODUCT_UPDATE','status'=>'IN_QUEUE'];
$saleReceipt=$nGateway->switchSale($n11,$listing,false,$deadline);
[$method,$url,,$body]=$nHttp->last();
check($method==='POST'&&$url==='https://api.n11.com/ms/product/tasks/product-update'
    &&$body===['payload'=>['integrator'=>'OmnigoGlobal','skus'=>[['stockCode'=>$sku,'status'=>'Suspended']]]],'n11 kapatırken yalnız satış durumunu değiştirir');
$nHttp->response=$detail;$nHttp->response['skus']['content'][0]['sku']['stock']=9;
check($nGateway->saleReceipt($n11,$saleReceipt,$deadline)==='done','n11 satış durumu takip edilirken stok değiştirilmez');
$nHttp->response=['id'=>363,'type'=>'PRODUCT_UPDATE','status'=>'IN_QUEUE'];
$nGateway->switchSale($n11,[...$listing,'listingStatus'=>'Suspended'],true,$deadline);
check($nHttp->last()[3]['payload']['skus']===[['stockCode'=>$sku,'status'=>'Active']],'n11 açarken yalnız satış durumunu değiştirir');
blocked(fn()=>$nGateway->switchSale($n11,[...$listing,'listingStatus'=>'Prohibited'],true,$deadline),'n11 yasaklı ilan açılmaz');
$nHttp->response=$nPage;$nHttp->response['content'][0]['quantity']=0;$nHttp->response['content'][0]['saleStatus']='Off_Sale';
$zero=$nGateway->read($n11,$sku,$deadline);check($zero['quantity']===0&&$zero['saleActive']===false&&$zero['remoteIds']===$listing['remoteIds'],'n11 sıfır stok pasif ilan tekrar okundu');
blocked(fn()=>$nGateway->submit($n11,$zero,1,$deadline),'n11 pasif ilana stok yazılmaz');
$nHttp->response=$nPage;$nHttp->response['content'][0]['sender']='N11';blocked(fn()=>$nGateway->read($n11,$sku,$deadline),'n11 depo stoğuna yazılamaz');
$nHttp->response=$nPage;$nHttp->response['content'][0]['sellerId']=555;blocked(fn()=>$nGateway->read($n11,$sku,$deadline),'n11 yanlış mağaza');
$nHttp->response=$nPage;$nHttp->response['totalPages']=2;blocked(fn()=>$nGateway->read($n11,$sku,$deadline),'Belirsiz n11 ilanı');
$nHttp->response=$nPage;$nHttp->response['content'][0]['stockCode']=strtolower($sku);blocked(fn()=>$nGateway->read($n11,$sku,$deadline),'n11 kodu tam eşleşmeli');
$before=count($nHttp->requests);$unknown=$n11;unset($unknown['sellerId']);
blocked(fn()=>$nGateway->read($unknown,$sku,$deadline),'n11 mağaza kimliği bağımsız doğrulanmamış');
check(count($nHttp->requests)===$before,'Eksik mağaza eşlemesinde çağrı dahi yapılmaz');
$nHttp->status=503;
try{$nGateway->submit($n11,$listing,2,$deadline);throw new RuntimeException('Ağ hatası bekleniyordu');}catch(MarketplaceStockFailure $e){check($e->uncertain&&!$e->retryable,'Sonucu bilinmeyen stok çağrısı tekrar yollanmaz');}
try{$nGateway->status($n11,$nReceipt,$deadline);throw new RuntimeException('Ağ hatası bekleniyordu');}catch(MarketplaceStockFailure $e){check(!$e->uncertain&&$e->retryable,'POST ile yapılan n11 görev okuması yeniden denenebilir');}
$nHttp->status=429;try{$nGateway->submit($n11,$listing,2,$deadline);throw new RuntimeException('429 bekleniyordu');}catch(MarketplaceStockFailure $e){check(!$e->uncertain&&$e->retryable&&$e->retryAfter===25,'Oran sınırı ve Retry-After korundu');}
$flower=['environment'=>'sandbox','sellerId'=>'701','apiKey'=>'synthetic-key'];
$flowerHttp=new StockFixtureHttp();
$flowers=new CiceksepetiStockGateway($flowerHttp->call(...));
$flowerRow=['productName'=>'Örnek ürün','productCode'=>'kc-test','stockCode'=>$sku,
    'productStatusType'=>'YAYINDA','isActive'=>true,'StockQuantity'=>5,'salesPrice'=>72.50];
$flowerHttp->response=['totalCount'=>1,'products'=>[$flowerRow]];
$target=$flowers->read($flower,$sku,$deadline,'kc-test');
check($target['quantity']===5&&$target['salePriceCents']===7250&&$target['saleActive'],'Çiçeksepeti satış ve stok kaynağı doğrulanır.');
check(parse_url($flowerHttp->last()[1],PHP_URL_HOST)==='sandbox-apis.ciceksepeti.com','Çiçeksepeti test bağlantısı test ortamında kalır.');
blocked(fn()=>$flowers->read($flower,$sku,$deadline,'kc-wrong'),'Çiçeksepeti farklı ilan kimliğine gönderim hazırlanmaz.');
$flowerHttp->response=['batchId'=>'e01bdee8-01e9-41b3-b2f2-041097676983'];
$flowerReceipt=$flowers->submit($flower,$target,0,$deadline);
check($flowerHttp->last()[0]==='PUT'&&$flowerHttp->last()[3]===['items'=>[['stockCode'=>$sku,'stockQuantity'=>0]]],
    'Çiçeksepeti stok isteğinde yalnız satıcı kodu ve stok bulunur.');
$flowers->submitPrice($flower,$target,9999,$deadline);
check($flowerHttp->last()[3]===['items'=>[['stockCode'=>$sku,'salesPrice'=>99.99]]],
    'Çiçeksepeti fiyat isteği liste fiyatını ve stok adedini değiştirmez.');
$flowerHttp->response=['batchId'=>'e01bdee8-01e9-41b3-b2f2-041097676983','itemCount'=>1,'items'=>[['data'=>['stockCode'=>$sku],'status'=>'Pending']]];
check($flowers->status($flower,$flowerReceipt,$deadline)==='pending','Çiçeksepeti sıradaki işlem başarılı sayılmaz.');
$flowerHttp->response['items'][0]['status']='Success';
check($flowers->status($flower,$flowerReceipt,$deadline)==='done','Çiçeksepeti doğru SKU için sonuç kabul edilir.');
$flowerHttp->response['items'][0]['data']['stockCode']='WRONG';
blocked(fn()=>$flowers->status($flower,$flowerReceipt,$deadline),'Çiçeksepeti yanlış SKU takip sonucu kabul edilmez.');
$flowerHttp->response=['totalCount'=>1,'products'=>[[...$flowerRow,'productStatusType'=>'PASİF']]];
$passive=$flowers->read($flower,$sku,$deadline,'kc-test');
blocked(fn()=>$flowers->submit($flower,$passive,5,$deadline),'Çiçeksepeti pasif ilana yazılmaz.');
$flowerHttp->response['products'][0]['productStatusType']='STOĞU BİTENLER';
$depleted=$flowers->read($flower,$sku,$deadline,'kc-test');
check($depleted['saleActive']===false,'Çiçeksepeti tükenen ilan aktif varsayılmaz.');
$flowerHttp->status=400;
$flowerHttp->response=['Message'=>'Limit aşımı! Bu endpointe aynı isteği 10 dakikada 1 kez atabilirsiniz. Kalan Süre: 58 saniye'];
try{
    $flowers->submit($flower,$target,5,$deadline);
    throw new RuntimeException('Çiçeksepeti hız sınırı başarısız istek olarak dönmeli.');
}catch(MarketplaceStockFailure $error){
    check($error->retryable&&!$error->uncertain&&$error->httpStatus===429&&$error->retryAfter===61,
        'Çiçeksepeti HTTP 400 hız sınırı güvenli bekleme süresine dönüştürülmeli.');
}
$flowerHttp->response=['Message'=>'Stok kodu geçersiz.'];
try{
    $flowers->submit($flower,$target,5,$deadline);
    throw new RuntimeException('Çiçeksepeti veri hatası başarısız istek olarak dönmeli.');
}catch(MarketplaceStockFailure $error){
    check(!$error->retryable&&$error->httpStatus===400,'Sıradan veri hatası hız sınırı sayılmamalı.');
}

$mediaConfig=['apiHost'=>'https://mediamarkt-test.mirakl.net','shopId'=>'44','apiKey'=>'fixture'];
$mediaOffer=['offer_id'=>99,'shop_sku'=>$sku,'quantity'=>7,'active'=>true,'warehouses'=>[],
    'price'=>129.95,'currency_iso_code'=>'TRY','all_prices'=>[['unit_origin_price'=>129.95,'unit_discount_price'=>null]]];
$mediaResponse=$mediaOffer;
$mediaCalls=[];
$media=new MediaMarktStockGateway(static function($method,$url,$headers,$body)use(&$mediaResponse,&$mediaCalls){
    $mediaCalls[]=[$method,$url,$headers,$body];
    return ['status'=>200,'body'=>json_encode($mediaResponse,JSON_THROW_ON_ERROR)];
});
$mediaListing=$media->read($mediaConfig,$sku,$deadline,'99');
check($mediaListing['globalStock']&&$mediaListing['simplePricing']&&$mediaListing['salePriceCents']===12995
    &&$mediaCalls[0][1]==='https://mediamarkt-test.mirakl.net/api/offers/99?shop_id=44',
    'MediaMarkt mevcut teklifi seçili mağazada stok koduyla doğrular.');
$basePrice=['price'=>129.95,'unit_origin_price'=>129.95,'unit_discount_price'=>null];
$oneUnit=$basePrice+['quantity_threshold'=>1];
$flat=$basePrice+['channel_code'=>null,'volume_prices'=>[$oneUnit]];
$mediaResponse['all_prices']=[$flat];
check($media->read($mediaConfig,$sku,$deadline,'99')['simplePricing'],'Mirakl repeats the flat price at quantity one');
foreach ([
    ['price'=>120],['channel_code'=>'B2B'],['discount_start_date'=>'2027-01-01'],
    ['volume_prices'=>[$oneUnit,$oneUnit]],['volume_prices'=>'bad'],
    ...array_map(static fn(array $diff)=>['volume_prices'=>[array_replace($oneUnit,$diff)]],
        [['quantity_threshold'=>2],['unit_discount_price'=>100],['price'=>120],['unit_origin_price'=>120],['group'=>'custom']])
] as $diff){
    $mediaResponse['all_prices']=[array_replace($flat,$diff)];
    $restricted=$media->read($mediaConfig,$sku,$deadline,'99');
    blocked(fn()=>$media->submitPrice($mediaConfig,$restricted,13599,$deadline),'Do not replace complex Mirakl prices');
}
$mediaResponse=$mediaOffer;
blocked(fn()=>$media->read($mediaConfig,'OTHER',$deadline,'99'),'MediaMarkt eşleşmeyen stok kodunu kabul etmez.');
$mediaResponse=['import_id'=>'receipt-123'];
$mediaStockReceipt=$media->submit($mediaConfig,$mediaListing,0,$deadline);
$stockCall=end($mediaCalls);
check(str_contains($stockCall[1],'/api/offers/stock/imports?shop_id=44')
    &&str_contains($stockCall[3], "offer-sku;quantity;warehouse-code;update-delete\n\"$sku\";0;;update\n"),
    'MediaMarkt stok dosyası sıfırı ve doğru mağazayı içerir, fiyat içermez.');
$mediaPriceReceipt=$media->submitPrice($mediaConfig,$mediaListing,13599,$deadline);
$priceCall=end($mediaCalls);
check(str_contains($priceCall[1],'/api/offers/pricing/imports?shop_id=44')
    &&str_contains($priceCall[3], "offer-sku;price;discount-price;discount-start-date;discount-end-date\n\"$sku\";135.99;;;\n"),
    'MediaMarkt fiyat dosyası kuruşu korur, stok içermez.');
$mediaResponse=['import_id'=>'receipt-123','shop_id'=>44,'status'=>'RUNNING'];
check($media->status($mediaConfig,$mediaStockReceipt,$deadline)==='pending','MediaMarkt sıradaki işlem başarılı sayılmaz.');
$mediaResponse=[...$mediaResponse,'status'=>'COMPLETE','lines_in_error'=>0,'lines_in_success'=>1];
check($media->status($mediaConfig,$mediaStockReceipt,$deadline)==='done','MediaMarkt tamamlanmış tek stok satırını kabul eder.');
$mediaResponse['shop_id']=45;
blocked(fn()=>$media->status($mediaConfig,$mediaStockReceipt,$deadline),'MediaMarkt farklı mağazanın işlem sonucunu kabul etmez.');
$mediaResponse=['data'=>[['import_id'=>'receipt-123','shop_id'=>44,'status'=>'COMPLETE','has_error_report'=>false]]];
check($media->priceStatus($mediaConfig,$mediaPriceReceipt,13599,$deadline)==='done'
    &&str_ends_with(end($mediaCalls)[1],'/api/offers/pricing/imports?shop_id=44&import_id=receipt-123'),
    'MediaMarkt fiyat takibi doğru işin sonucunu sorgular.');
$mediaResponse=[...$mediaOffer,'warehouses'=>[['warehouse_code'=>'A']],
    'all_prices'=>[['unit_origin_price'=>129.95,'unit_discount_price'=>99.95]]];
$mediaComplex=$media->read($mediaConfig,$sku,$deadline,'99');
blocked(fn()=>$media->submit($mediaConfig,$mediaComplex,5,$deadline),'MediaMarkt depo bazlı stoğa yazmaz.');
blocked(fn()=>$media->submitPrice($mediaConfig,$mediaComplex,13000,$deadline),'MediaMarkt mevcut indirimli planı değiştirmez.');
$mediaResponse=[...$mediaOffer,'active'=>false];
$mediaClosed=$media->read($mediaConfig,$sku,$deadline,'99');
blocked(fn()=>$media->submit($mediaConfig,$mediaClosed,5,$deadline),'MediaMarkt kapalı teklife stok göndermez.');

echo $checks." stok API sözleşmesi doğrulandı. Gerçek pazaryerine çağrı yapılmadı.\n";

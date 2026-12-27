<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{InventoryCatalogPage,MarketplaceStockFailure,MarketplaceStockPilot,PazaramaAuthClient,PazaramaStockGateway};

function must(bool $condition,string $message):void
{
    if(!$condition)throw new RuntimeException($message);
}
function rejects(callable $action):void
{
    try{$action();}
    catch(DomainException|MarketplaceStockFailure){return;}
    throw new RuntimeException('Geçersiz Pazarama işlemi engellenmedi.');
}

$seller='0b13187a-e535-44be-9530-5df03b447f26';
$other='118ade42-fb84-493e-8f73-1ce0c430c4d3';
$batch='f48e4ed1-642f-4766-b36e-472896439579';
$barcode='0123456789012';
$sku='TEST-ÜRÜN-1';
$config=['enabled'=>true,'sellerId'=>$seller,'apiKey'=>'fixture-api-key','apiSecret'=>'fixture-api-secret'];
$deadline=time()+90;
$token='header.'.rtrim(strtr(base64_encode(json_encode(['client_seller_id'=>$seller])),'+/','-_'),'=').'.signature';
$auth=new PazaramaAuthClient(static fn()=>['status'=>200,'body'=>json_encode(['access_token'=>$token,'token_type'=>'Bearer','expires_in'=>600])]);
$requests=[];$gateCalls=0;$httpStatus=200;
$item=['code'=>$barcode,'stockCode'=>$sku,'stockCount'=>4,'listPrice'=>175.00,'salePrice'=>149.95,'state'=>0,'productStatus'=>1];
$response=['success'=>true,'data'=>['sellerProducts'=>[$item],'nextCursor'=>null]];
$gateway=new PazaramaStockGateway(
    static function($method,$url,$headers,$body)use(&$requests,&$response,&$httpStatus){
        $requests[]=[$method,parse_url($url,PHP_URL_PATH),parse_url($url,PHP_URL_QUERY),$body===null?null:json_decode($body,true)];
        return ['status'=>$httpStatus,'body'=>json_encode($response),'retryAfter'=>27];
    },
    $auth,
    static function($deadline,$send)use(&$gateCalls){$gateCalls++;return $send();},
);
$listing=$gateway->read($config,$sku,$deadline,$barcode);
must($listing['quantity']===4&&$listing['salePriceCents']===14995&&$listing['listPriceCents']===17500,'Güncel stok ve iki fiyat okunur.');
must(end($requests)===['GET','/product/products/approved','code='.$barcode,null],'Stok kodu yerine barkodla sorgulanır.');
must($listing['saleActive']===true,'Pazarama satış durumu satırdan okundu.');
foreach([['state'=>1],['productStatus'=>0],['isOnSale'=>false],['isActive'=>false],['status'=>'Onay Bekliyor-İlk Onay'],['sellerProductDetailReason'=>['red']],['productStatus'=>null]] as $change){
    $row=$change+$item;
    $response['data']['sellerProducts']=[$row];
    $sale=$gateway->read($config,$sku,$deadline,$barcode)['saleActive'];
    must($sale!==true&&InventoryCatalogPage::normalize('pazarama',['success'=>true,'data'=>[$row]],0,1,true)['items'][0]['saleActive']===$sale,'Kapalı veya eksik bilgiler açık kabul edilmedi.');
}
$response['data']['sellerProducts']=[$item];
$before=count($requests);
rejects(fn()=>$gateway->read([...$config,'sellerId'=>$other],$sku,$deadline,$barcode));
must(count($requests)===$before,'Kimliği farklı satıcı için katalog isteği gönderilmez.');
$response['data']['sellerProducts'][0]['stockCode']=$sku.' ';
must($gateway->read($config,$sku,$deadline,$barcode)['merchantSku']===$sku,'Pazarama stok kodundaki uç boşluklar eşleşmeyi engellemez.');
rejects(fn()=>$gateway->read($config,'FARKLI-STOK-KODU',$deadline,$barcode));
$response['data']['sellerProducts'][0]['stockCode']=$sku;
$gateway->approvedPage($config,'a+b/c=',$deadline);
must(end($requests)[2]==='Size=100&Cursor=a%2Bb%2Fc%3D','Katalog imleci bir değer olarak aktarılır.');

$authCalls=0;
$renewAuth=new PazaramaAuthClient(static function()use(&$authCalls,$token){
    $authCalls++;
    return ['status'=>200,'body'=>json_encode(['access_token'=>$token.$authCalls,'token_type'=>'Bearer','expires_in'=>600])];
});
$steps=[200,401,200,401,200,401,401,403,401];
$calls=[];
$renewGateway=new PazaramaStockGateway(static function($method,$url,$headers)use(&$steps,&$calls,$response,$token,&$authCalls){
    must(in_array('Authorization: Bearer '.$token.$authCalls,$headers,true),'Sorgu en son doğrulanan bağlantıyı kullanır.');
    $calls[]=[$method,$url];
    return ['status'=>array_shift($steps),'body'=>json_encode($response)];
},$renewAuth);
$renewGateway->approvedPage($config,null,$deadline);
$renewGateway->approvedPage($config,'next',$deadline);
must($authCalls===2&&$calls[1]===$calls[2],'Aynı sayfa bir kez yeni yetkiyle alınır.');
must($renewGateway->read($config,$sku,$deadline,$barcode)===$listing&&$authCalls===3&&$calls[3]===$calls[4],'Aynı barkod yeni yetkiyle okunur.');
rejects(fn()=>$renewGateway->approvedPage($config,null,$deadline));
must($authCalls===4&&count($calls)===7,'İkinci 401 durdurur.');
rejects(fn()=>$renewGateway->approvedPage($config,null,$deadline));
must($authCalls===5&&count($calls)===8,'Reddedilen token saklanmaz, 403 tekrar edilmez.');
rejects(fn()=>$renewGateway->submit($config,$listing,7,$deadline));
must(count($calls)===9&&$calls[8][0]==='POST'&&$authCalls===5,'Stok gönderimi 401 için tekrarlanmaz.');

$legacy=['success'=>true,'data'=>[$item]];
must(InventoryCatalogPage::normalize('pazarama',$legacy,0)['items'][0]['saleActive']===null,'Eski katalog satılabilirlik kanıtı değildir.');
must(InventoryCatalogPage::normalize('pazarama',$legacy,0,1,true)['items'][0]['saleActive']===true,'Satıştaki ürünler kaynağı açık durumu doğrular.');

$response=['success'=>true,'data'=>$batch];
$stockReceipt=$gateway->submit($config,$listing,7,$deadline);
must(end($requests)===['POST','/product/updateStock-v2',null,['items'=>[['code'=>$barcode,'stockCount'=>7]]]],'Stok ayrı istekle gönderilir.');
$priceReceipt=$gateway->submitPrice($config,$listing,15999,$deadline);
must(end($requests)===['POST','/product/updatePrice-v2',null,['items'=>[['code'=>$barcode,'listPrice'=>175,'salePrice'=>159.99]]]],'Liste fiyatı korunur.');
rejects(fn()=>$gateway->submitPrice($config,$listing,17600,$deadline));
must($gateCalls===2,'Geçersiz fiyat gönderilmez.');
$response=['success'=>true,'data'=>['result'=>[['code'=>$barcode,'productStatus'=>10,'success'=>true]]]];
$gateway->switchSale($config,$listing,false,$deadline);
must(end($requests)===['POST','/product/external-status',null,['productItem'=>['code'=>$barcode,'productStatus'=>10]]],'Kapatma yalnız barkod ve durum gönderir.');
$closed=['productStatus'=>10,'saleActive'=>false]+$listing;
$response['data']['result'][0]['productStatus']=1;
$gateway->switchSale($config,$closed,true,$deadline);
must(end($requests)===['POST','/product/external-status',null,['productItem'=>['code'=>$barcode,'productStatus'=>1]]],'Açma fiyat veya stok göndermez.');
rejects(fn()=>$gateway->switchSale($config,['productStatus'=>0]+$closed,true,$deadline));
rejects(fn()=>$gateway->switchSale($config,['sellerId'=>$other]+$closed,true,$deadline));
must($gateCalls===4,'Başka mağaza veya bekleyen ilan için istek yapılmaz.');
$detail=['productStatus'=>10,'state'=>3]+$item;
$closedGateway=new PazaramaStockGateway(static function($method,$url,$headers,$body)use(&$detail,$barcode){
    if($method==='GET')$data=['nextCursor'=>null,'sellerProducts'=>[]];
    else{
        must(str_ends_with($url,'/product/getProductDetail')&&json_decode($body,true)===['Code'=>$barcode],'Tek ürün doğrulaması barkoda bağlı.');
        $data=$detail;
    }
    return ['status'=>200,'body'=>json_encode(['success'=>true,'data'=>$data])];
},$auth);
rejects(fn()=>$closedGateway->read($config,$sku,$deadline,$barcode));
$observed=$closedGateway->read($config,$sku,$deadline,$barcode,includeClosed:true);
must($observed['saleActive']===false&&$observed['quantity']===4&&$observed['salePriceCents']===14995,'Kapalı ilan stok ve fiyatı ile doğrulanır.');
foreach([['productStatus'=>1],['stockCode'=>'other'],['code'=>'other'],['sellerId'=>$other]] as $mismatch){
    $detail=$mismatch+['productStatus'=>10,'state'=>3]+$item;
    rejects(fn()=>$closedGateway->read($config,$sku,$deadline,$barcode,includeClosed:true));
}
$response['data']['result'][0]['code']='another-barcode';
try{$gateway->switchSale($config,$closed,true,$deadline);throw new RuntimeException('Farklı barkod onaylanmamalı.');}
catch(MarketplaceStockFailure $error){must($error->uncertain,'Yanlış barkod için tekrar gönderim yapılmamalı.');}
$response['data']['result'][0]=['code'=>$barcode,'productStatus'=>1,'success'=>false];
rejects(fn()=>$gateway->switchSale($config,$closed,true,$deadline));
$httpStatus=429;
try{$gateway->submit($config,$listing,7,$deadline);throw new RuntimeException('Hız sınırı yakalanmadı.');}
catch(MarketplaceStockFailure $error){must($error->retryable&&!$error->uncertain&&$error->retryAfter===27,'Hız sınırı bekleme süresini korur.');}
$httpStatus=503;
try{$gateway->submit($config,$listing,7,$deadline);throw new RuntimeException('Belirsiz yanıt yakalanmadı.');}
catch(MarketplaceStockFailure $error){must(!$error->retryable&&$error->uncertain,'Belirsiz gönderim tekrarlanmaz.');}
$httpStatus=200;

$row=['batchId'=>$batch,'sellerId'=>$seller,'code'=>$barcode,'operationStatusText'=>'Onaya gönderildi','price'=>['status'=>0,'salePrice'=>159.99]];
$response=['success'=>true,'data'=>['data'=>[$row],'totalCount'=>1]];
must($gateway->priceStatus($config,$priceReceipt,15999,$deadline)==='pending','Onay kuyruğu başarı sayılmaz.');
$response['data']['data'][0]['operationStatusText']='Başarılı';
must($gateway->priceStatus($config,$priceReceipt,15999,$deadline)==='done','İşlenen fiyat doğrulanır.');
rejects(fn()=>$gateway->priceStatus($config,$priceReceipt,15998,$deadline));
$response['data']['data'][0]['stock']=['status'=>0,'stockCount'=>7];
must($gateway->status($config,$stockReceipt,$deadline)==='done','İşlenen stok doğrulanır.');
$response['data']['data'][0]['sellerId']=$other;
rejects(fn()=>$gateway->status($config,$stockReceipt,$deadline));
$response['data']['data'][0]['sellerId']=$seller;
$response['data']['data'][0]['operationStatusText']='Tamamlanamadı';
must($gateway->status($config,$stockReceipt,$deadline)==='failed','Pazaryeri reddi ayrı tanınır.');

$pilotFile=tempnam(sys_get_temp_dir(),'pazarama-test-');
try{
    file_put_contents($pilotFile,json_encode(['companies'=>[11=>hash('sha256','VİZYONA')],'pazaramaCompanies'=>[72=>hash('sha256','TERZİOĞLU SHOP')]]));
    $pilot=MarketplaceStockPilot::load($pilotFile);
    must(!$pilot->pazaramaEnabled(['id'=>11,'name'=>'VİZYONA']),'Genel yetki Pazarama gönderimini açmaz.');
    must($pilot->pazaramaEnabled(['id'=>72,'name'=>'TERZİOĞLU SHOP']),'Manuel mağaza ayrı eşleşir.');
    must(!$pilot->pazaramaEnabled(['id'=>73,'name'=>'TERZİOĞLU SHOP']),'İzin başka mağazaya taşınmaz.');
}finally{unlink($pilotFile);}
echo "Pazarama stok ve fiyat kontrolleri başarılı.\n";

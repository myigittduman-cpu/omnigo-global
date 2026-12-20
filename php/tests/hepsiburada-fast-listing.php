<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{HepsiburadaListingPublication, MarketplaceStockFailure};

function verifyFastListing(bool $ok,string $message):void
{
    if(!$ok)throw new RuntimeException($message);
}

$merchant='00000000-0000-4000-8000-000000000001';
$config=['enabled'=>true,'environment'=>'sandbox','merchantId'=>$merchant,'username'=>'sample',
    'serviceKey'=>'fixture','userAgent'=>'example_dev','_publicationApproved'=>true];
$item=['fastListing'=>true,'catalogSku'=>'HBCV0000ABCDEF','attributes'=>[
    'merchantSku'=>'EXAMPLE-SKU','Barcode'=>'SELLER-REF-123','UrunAdi'=>'Example Product','price'=>'1234,50','stock'=>'3',
]];
$product=['merchant'=>$merchant,'merchantSku'=>'EXAMPLE-SKU','hbSku'=>'HBCV0000ABCDEF',
    'productStatus'=>'MATCHED','importStatus'=>'SUCCESS'];
$offer=['merchantSku'=>'EXAMPLE-SKU','hepsiburadaSku'=>'HBCV0000ABCDEF','availableStock'=>3,'price'=>1234.50,'isSalable'=>true];
$catalog=[];$listings=[];$status=$product;$reads=[];$writes=0;$postStatus=200;$expectedCode=$item['catalogSku'];
$gateway=new HepsiburadaListingPublication(static function(string $method,string $url,array $headers,?string $body)use(
    $merchant,&$catalog,&$listings,&$status,&$reads,&$writes,&$postStatus,&$expectedCode
):array{
    $reply=static fn(array $data):array=>['status'=>200,'body'=>json_encode($data,JSON_THROW_ON_ERROR)];
    $success=['success'=>true,'code'=>0];
    $endpoint=explode('?',$url,2)[0];
    $base='https://mpop-sit.hepsiburada.com/product/api/products';
    if($method==='GET'){
        if($endpoint==='https://listing-external-sit.hepsiburada.com/listings/merchantid/'.$merchant){
            $reads['listings']=true;
            return $reply(['totalCount'=>count($listings),'listings'=>$listings]);
        }
        if($endpoint===$base.'/all-products-of-merchant/'.$merchant){
            $reads['catalog']=true;
            return $reply($success+['data'=>$catalog,'number'=>0,'last'=>true]);
        }
        if($endpoint===$base.'/status/TRACK-1')return $reply($success+['data'=>[$status],'last'=>true]);
    }
    if($method==='POST'&&$endpoint===$base.'/fastlisting'){
        ++$writes;
        verifyFastListing(isset($reads['listings'],$reads['catalog']),'İlanlar ve satıcı kataloğu gönderimden önce kontrol edilmeli.');
        verifyFastListing(in_array('Content-Type: application/json',$headers,true),'Hızlı ilan JSON olarak gönderilmeli.');
        $payload=json_decode((string)$body,true,16,JSON_THROW_ON_ERROR);
        verifyFastListing(is_array($payload)&&array_is_list($payload)&&count($payload)===1,'Tek ürün gönderilmeli.');
        $expected=['merchant'=>$merchant,'merchantSku'=>'EXAMPLE-SKU','productName'=>'Example Product',
            'hbSku'=>$expectedCode,'stock'=>'3','price'=>'1234,50'];
        ksort($expected);
        ksort($payload[0]);
        verifyFastListing($payload[0]===$expected,'SKU, katalog kodu ve fiyat korunmalı. Satıcı referansı barkod olarak gönderilmemeli.');
        return $postStatus===200?$reply($success+['data'=>['trackingId'=>'TRACK-1']]):['status'=>$postStatus,'body'=>'{}'];
    }
    throw new RuntimeException('Beklenmeyen test isteği '.$method.' '.$endpoint);
});

try{
    $gateway->submit([...$config,'_publicationApproved'=>false],$item,time()+20);
    throw new RuntimeException('İzinsiz gönderim kabul edildi.');
}catch(DomainException){
    verifyFastListing($writes===0&&$reads===[],'Onay olmadan istek yapılmamalı.');
}
foreach([['stock'=>'0'],['price'=>'0,00'],['price'=>'12.34']] as $change){
    $invalid=[...$item,'attributes'=>array_replace($item['attributes'],$change)];
    try{
        $gateway->submit($config,$invalid,time()+20);
        throw new RuntimeException('Geçersiz stok veya fiyatla ilan açılmamalı.');
    }catch(DomainException){
        verifyFastListing($writes===0,'Geçersiz değerler pazaryerine gönderilmemeli.');
    }
}
$reads=[];
$receipt=$gateway->submit($config,$item,time()+20);
verifyFastListing($receipt==='TRACK-1'&&$writes===1,'Tek bir takip numarası bekleniyor.');
$review=static fn():string=>$gateway->review($config,$receipt,'SELLER-REF-123',time()+20,$item);
verifyFastListing($review()==='waiting','Katalog eşleşmesi tek başına satış anlamına gelmez.');
$listings=[$offer];
verifyFastListing($review()==='approved','Eşleşen aktif ilan doğrulanmalı.');
foreach([['isSalable'=>false],['isLocked'=>true],['availableStock'=>2],['price'=>1234.51]] as $change){
    $listings=[array_replace($offer,$change)];
    verifyFastListing($review()==='waiting','Kapalı, kilitli veya farklı stok ve fiyatlı ilan onaylanmamalı.');
}
$listings=[$offer];
$status=[...$product,'importStatus'=>'PROCESSING'];
verifyFastListing($review()==='waiting','İşleme alınan ürün açık sayılamaz.');
$status=[...$product,'productStatus'=>'REJECTED'];
verifyFastListing($review()==='rejected','Pazaryeri reddi görünmeli.');
foreach([['merchant'=>'00000000-0000-4000-8000-000000000002'],['merchantSku'=>'OTHER'],['hbSku'=>'HBCV0000OTHER']] as $change){
    $status=array_replace($product,$change);
    $listings=[[...$offer,'hepsiburadaSku'=>$status['hbSku']]];
    try{$approved=$review()==='approved';}
    catch(MarketplaceStockFailure|DomainException){$approved=false;}
    verifyFastListing(!$approved,'Farklı satıcının veya ürünün sonucu kabul edildi.');
}
verifyFastListing($writes===1,'Durum kontrolleri yeni istek göndermemeli.');

$duplicateCases=[
    [[$offer],[]],
    [[],[[...$product,'merchantSku'=>'OTHER']]],
    [[],[['merchantSku'=>' example-sku ','hbSku'=>'HBCV0000OTHER']]],
    [[],[['merchantSku'=>'OTHER','hbSku'=>'HBCV0000OTHER','barcode'=>'SELLER-REF-123']]],
];
foreach($duplicateCases as [$listings,$catalog]){
    try{
        $gateway->submit($config,$item,time()+20);
        throw new RuntimeException('Aynı ilan veya farklı satıcı koduna bağlı aynı katalog ürünü tekrar gönderildi.');
    }catch(DomainException){
        verifyFastListing($writes===1,'Mükerrer ilanda yeni gönderim yapılmamalı.');
    }
}

$listings=[];$catalog=[];
foreach([403,504] as $postStatus){
    $before=$writes;
    try{
        $gateway->submit($config,$item,time()+20);
        throw new RuntimeException('Başarısız gönderime takip numarası verildi.');
    }catch(MarketplaceStockFailure $failure){
        verifyFastListing($failure->httpStatus===$postStatus&&$failure->uncertain===($postStatus===504),
            'Yetki reddi ile sonucu belirsiz gönderim ayırt edilmeli.');
        verifyFastListing($writes===$before+1,'Başarısız yazma otomatik tekrarlanmamalı.');
    }
}

$created=time()-60;
$history=[['createdDate'=>gmdate('Y-m-d\TH:i:s',$created+4).'.562','trackingId'=>'TRACK-9']];
$result=$product;
$find=new HepsiburadaListingPublication(static function(string $method,string $url)use(&$history,&$result):array{
    verifyFastListing($method==='GET','Takip kaydı aranırken yazma isteği atılmamalı.');
    $data=str_contains($url,'/trackingId-history?')?$history:[$result];
    return ['status'=>200,'body'=>json_encode(['success'=>true,'code'=>0,'last'=>true,'data'=>$data],JSON_THROW_ON_ERROR)];
});
$recover=static fn():?string=>$find->recoverReceipt($config,$item,$created,time()+20);
verifyFastListing($recover()==='TRACK-9','Doğru takip kaydı bulunamadı.');
foreach([['merchant'=>'other'],['merchantSku'=>'OTHER'],['hbSku'=>'OTHER']] as $change){
    $result=array_replace($product,$change);
    verifyFastListing($recover()===null,'İlgisiz işlem eşleşti.');
}
$result=[...$product,'importStatus'=>'FAILED','hbSku'=>null,'importMessages'=>[
    ['severity'=>'ERROR','message'=>'HB product not found by hbSku: HBCV0000ABCDEF']
]];
verifyFastListing($recover()==='TRACK-9'&&$find->review($config,'TRACK-9','SELLER-REF-123',time()+20,$item)==='rejected'&&
    str_contains((string)$find->issue(),'katalog'),'Ürün reddi ile yetki hatası ayırt edilmeli.');
$history[]=[...$history[0],'trackingId'=>'TRACK-2'];
verifyFastListing($recover()===null,'Belirsiz işlem eşleşti.');
$history=[[...$history[0],'createdDate'=>gmdate('Y-m-d\TH:i:s',$created-120)]];
verifyFastListing($recover()===null,'Eski işlem yeni isimle onaylandı.');

$listings=$catalog=[];
$postStatus=200;
$expectedCode='HBC0000EXAMPLE';
$corrected=[...$item,'catalogProof'=>['sellerCatalogSku'=>$expectedCode]];
verifyFastListing($gateway->submit($config,$corrected,time()+20)==='TRACK-1','Satıcı kataloğunun kodu gönderilmeli.');
$status=[...$product,'hbSku'=>$expectedCode];
$listings=[$offer];
verifyFastListing($gateway->review($config,'TRACK-1','SELLER-REF-123',time()+20,$corrected)==='approved',
    'Satışa açılan varyant doğrulanmalı.');
$listings=[[...$offer,'hepsiburadaSku'=>'HBCV0000OTHER']];
try{
    $gateway->review($config,'TRACK-1','SELLER-REF-123',time()+20,$corrected);
    throw new RuntimeException('Başka varyant kabul edildi.');
}catch(MarketplaceStockFailure|DomainException){}
$expectedCode=$item['catalogSku'];
$retry=[...$item,'_hbPrevious'=>['requestSku'=>'HBC0000EXAMPLE','receipt'=>'TRACK-1']];
$before=$writes;
$listings=[];
$status=$product;
try{
    $gateway->submit($config,$retry,time()+20);
    throw new RuntimeException('Önceki istek artık ret durumunda değil.');
}catch(DomainException){verifyFastListing($before===$writes,'Yeniden onaylanmış işlemde yazma yapıldı.');}
$status=[...$product,'importStatus'=>'FAILED','hbSku'=>null,'importMessages'=>[
    ['severity'=>'ERROR','message'=>'HB product not found by hbSku: HBC0000EXAMPLE']
]];
verifyFastListing($gateway->submit($config,$retry,time()+20)==='TRACK-1'&&$writes===$before+1,'Doğrulanan varyant ile tek istek gönderilmeli.');
$scanWrites=0;
$scan=new HepsiburadaListingPublication(static function($method,$url)use($offer,&$scanWrites){
    if($method!=='GET')++$scanWrites;
    if(!str_contains($url,'/listings/'))throw new RuntimeException('İkinci sayfadaki eşleşme kaçırıldı.');
    $row=[...$offer,'merchantSku'=>'OTHER'];
    if(!str_contains($url,'offset=1&'))$row['hepsiburadaSku']='HB-OTHER';
    return ['status'=>200,'body'=>json_encode(['listings'=>[$row],'totalCount'=>2],JSON_THROW_ON_ERROR)];
});
try{
    $scan->submit($config,$item,time()+20);
    throw new RuntimeException('Aynı katalog koduyla ikinci ilan oluşturuldu.');
}catch(DomainException){verifyFastListing($scanWrites===0,'Farklı satıcı kodu aynı katalog ürününü gizledi.');}

echo "Hepsiburada hızlı ilan, mükerrer gönderim ve satış doğrulaması örnek yanıtlarla kontrol edildi.\n";

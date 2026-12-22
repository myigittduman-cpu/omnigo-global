<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{AmazonTurkeyStockGateway,DirectMarketplaceReadClient,MarketplaceStockFailure};

function expect(bool $condition,string $message):void
{
    if(!$condition)throw new RuntimeException($message);
}

function declined(callable $call,string $message):void
{
    try{$call();}
    catch(DomainException|MarketplaceStockFailure){return;}
    throw new RuntimeException($message);
}

$deadline=time()+60;
$sku='MFN / ABC';
$market=DirectMarketplaceReadClient::AMAZON_TURKEY;
$config=['sellerId'=>'AFAKE123','clientId'=>'client','clientSecret'=>'secret','refreshToken'=>'refresh'];
$listing=['sku'=>$sku,'summaries'=>[['marketplaceId'=>$market,'status'=>['BUYABLE'],'productType'=>'APPLIANCE','asin'=>'B001234567']],
    'fulfillmentAvailability'=>[['fulfillmentChannelCode'=>'DEFAULT','quantity'=>10]],
    'offers'=>[['marketplaceId'=>$market,'offerType'=>'B2C','price'=>['currency'=>'TRY','amount'=>'100.01']]],
    'attributes'=>['fulfillment_availability'=>[['fulfillment_channel_code'=>'DEFAULT','quantity'=>9]],'purchasable_offer'=>[['marketplace_id'=>$market,'currency'=>'TRY','audience'=>'ALL',
        'our_price'=>[['schedule'=>[['value_with_tax'=>100.01]]]]]]]];
$requests=[];$failure=false;
$gateway=new AmazonTurkeyStockGateway(static function($method,$url,$headers,$body)use(&$requests,&$listing,&$failure,$sku){
    $requests[]=[$method,$url,$headers,$body];
    if($url==='https://api.amazon.com/auth/o2/token')$response=['access_token'=>'sample-token'];
    elseif($method==='GET')$response=$listing;
    else $response=['sku'=>$sku,'status'=>$failure?'INVALID':'ACCEPTED','submissionId'=>'sample-id'];
    return ['status'=>200,'body'=>json_encode($response,JSON_THROW_ON_ERROR)];
});
$target=$gateway->read($config,$sku,$deadline);
expect($target['quantity']===10&&$target['configuredQuantity']===9&&$target['salePriceCents']===10001&&$target['saleActive'],'Amazon satıcı stoğu ve TRY fiyatı doğrulanmalı.');
expect(str_contains($requests[1][1],'/AFAKE123/MFN%20%2F%20ABC?marketplaceIds='.$market),
    'Satıcı, stok kodu ve Türkiye pazarı birlikte doğrulanmalı.');
$receipt=$gateway->submit($config,$target,0,$deadline);
expect($gateway->status($config,$receipt,$deadline)==='done','Kabul belgesi geri okuma aşamasına geçmeli.');
$stock=json_decode(end($requests)[3],true,64,JSON_THROW_ON_ERROR);
expect($stock===['productType'=>'PRODUCT','patches'=>[['op'=>'merge','path'=>'/attributes/fulfillment_availability',
    'value'=>[['fulfillment_channel_code'=>'DEFAULT','quantity'=>0]]]]],'Stok işlemi yalnız satıcı miktarını değiştirmeli.');
$gateway->submitPrice($config,$target,11029,$deadline);
$price=json_decode(end($requests)[3],true,64,JSON_THROW_ON_ERROR);
$operation=$price['patches'][0];
expect($operation['path']==='/attributes/purchasable_offer'&&$operation['value'][0]['our_price'][0]['schedule'][0]['value_with_tax']===110.29,
    'Fiyat işlemi yalnız mevcut Türkiye fiyatını değiştirmeli.');
$original=$listing;
$start=['value'=>'2025-11-28T14:04:35.79Z'];
$listing['attributes']['purchasable_offer'][0]+=['end_at'=>['value'=>null],'start_at'=>$start];
$dated=$gateway->read($config,$sku,$deadline);
expect($dated['configuredPriceCents']===10001,'An empty end date must not block the base price');
$gateway->submitPrice($config,$dated,11029,$deadline);
$updated=json_decode(end($requests)[3],true,64,JSON_THROW_ON_ERROR)['patches'][0]['value'][0];
expect($updated['start_at']===$start&&!isset($updated['end_at']),'Preserve the start of an open-ended offer');
foreach([['end_at'=>['value'=>'2099-01-01']],['end_at'=>[]],['start_at'=>['value'=>'2099-01-01']],['discounted_price'=>[]]] as $invalid){
    $listing['attributes']['purchasable_offer'][0]=array_replace($original['attributes']['purchasable_offer'][0],$invalid);
    declined(fn()=>$gateway->submitPrice($config,$gateway->read($config,$sku,$deadline),11029,$deadline),'Protect scheduled or complex prices');
}
$listing=$original;
$saleTarget=$gateway->readSale($config,$sku,$deadline);
declined(fn()=>$gateway->switchSale($config,$saleTarget,false,$deadline),'Yayındaki ve kayıtlı miktar farklıysa işlem yapılmamalı.');
$listing['attributes']['fulfillment_availability'][0]['quantity']=10;
$saleTarget=$gateway->readSale($config,$sku,$deadline);
$closedReceipt=$gateway->switchSale($config,$saleTarget,false,$deadline);
$stop=json_decode(end($requests)[3],true,64,JSON_THROW_ON_ERROR)['patches'];
$end=$stop[0]['value'][0]['end_at'];
expect($end['value']<gmdate('Y-m-d')&&$stop===[['op'=>'merge','path'=>'/attributes/purchasable_offer',
    'value'=>[['marketplace_id'=>$market,'currency'=>'TRY','audience'=>'ALL','end_at'=>$end]]]],'Kapatma yalnız Türkiye teklif bitiş tarihini ekler.');
$live=$listing;
$listing['summaries'][0]['status']=['DISCOVERABLE'];
$listing['attributes']['purchasable_offer'][0]['end_at']=$end;
unset($listing['offers'],$listing['fulfillmentAvailability']);
$openTarget=$gateway->readSale($config,$sku,$deadline);
$closure=['amazonEndDate'=>$end['value'],'active'=>false,'receipt'=>$closedReceipt,
    'amazonBefore'=>AmazonTurkeyStockGateway::saleSnapshot($saleTarget)];
declined(fn()=>$gateway->switchSale($config,$openTarget,true,$deadline),'Kapanış kaydı olmayan süreli teklif açılmamalı.');
declined(fn()=>$gateway->switchSale($config,$openTarget,true,$deadline,[...$closure,'amazonEndDate'=>'2020-01-01']),'Farklı bitiş tarihi açılmamalı.');
declined(fn()=>$gateway->switchSale($config,$openTarget,true,$deadline,[...$closure,'receipt'=>Omnigo\StockGatewayReceipt::make('test','OTHER',$sku,0)]),'Başka mağaza belgesi kullanılmamalı.');
declined(fn()=>$gateway->switchSale($config,[...$openTarget,'asin'=>'B009876543'],true,$deadline,$closure),'Başka bir ASIN açılmamalı.');
$gateway->switchSale($config,$openTarget,true,$deadline,$closure);
$start=json_decode(end($requests)[3],true,64,JSON_THROW_ON_ERROR)['patches'];
expect($start===[['op'=>'merge','path'=>'/attributes/purchasable_offer',
    'value'=>[['marketplace_id'=>$market,'currency'=>'TRY','audience'=>'ALL','end_at'=>null]]]],'Açma yalnız teklif bitiş tarihini kaldırır.');
declined(fn()=>$gateway->switchSale($config,[...$saleTarget,'offerEndDate'=>'2099-01-01'],false,$deadline),'Planlı bitiş tarihinin üzerine yazılmamalı.');
$listing=$live;
$listing['attributes']['purchasable_offer'][0]['discounted_price']=$listing['attributes']['purchasable_offer'][0]['our_price'];
declined(fn()=>$gateway->switchSale($config,$gateway->readSale($config,$sku,$deadline),false,$deadline),'Kampanyalı teklif kapanmamalı.');
$listing=$live;
unset($listing['offers']);
declined(fn()=>$gateway->switchSale($config,$gateway->readSale($config,$sku,$deadline),false,$deadline),'Satışa açık ilanda yayındaki fiyat doğrulanmalı.');
$listing=$live;
unset($listing['summaries'][0]['status']);
declined(fn()=>$gateway->readSale($config,$sku,$deadline),'Durum bilgisi yoksa kapalı varsayılmamalı.');
$listing=$live;
$failure=true;
declined(fn()=>$gateway->submit($config,$target,2,$deadline),'Amazon reddi kabul belgesi üretmemeli.');
$failure=false;
$listing['summaries'][0]['status']=['DISCOVERABLE'];
$inactive=$gateway->read($config,$sku,$deadline);
declined(fn()=>$gateway->submit($config,$inactive,2,$deadline),'Satışa kapalı ilana yazılmamalı.');
$listing['fulfillmentAvailability']=[['fulfillmentChannelCode'=>'AMAZON_EU','quantity'=>4]];
declined(fn()=>$gateway->read($config,$sku,$deadline),'Amazon tarafından gönderilen stok, satıcı stoğu sayılmamalı.');
declined(fn()=>$gateway->readSale($config,$sku,$deadline),'Amazon tarafından gönderilen ilan açma/kapama işlemine alınmamalı.');
$listing['fulfillmentAvailability']=[['fulfillmentChannelCode'=>'DEFAULT','quantity'=>10]];
$listing['summaries'][0]['status']=['BUYABLE'];
$listing['attributes']['purchasable_offer'][]=$listing['attributes']['purchasable_offer'][0];
$complex=$gateway->read($config,$sku,$deadline);
declined(fn()=>$gateway->submitPrice($config,$complex,12000,$deadline),'Çoklu fiyat planı üzerine yazılmamalı.');
$publicGateway=new AmazonTurkeyStockGateway(static function($method,$url)use($config){
    $response=str_ends_with($url,'/token')?['access_token'=>'sample-token']:['payload'=>['Offers'=>[
        ['SellerId'=>'OTHER','ListingPrice'=>['CurrencyCode'=>'TRY','Amount'=>90]],
        ['SellerId'=>$config['sellerId'],'ListingPrice'=>['CurrencyCode'=>'TRY','Amount'=>110.29]],
    ]]];
    return ['status'=>200,'body'=>json_encode($response,JSON_THROW_ON_ERROR)];
});
expect($publicGateway->publishedPrice($config,$sku,$deadline)===11029,'Yalnız kendi yayındaki teklifi doğrulanmalı.');
echo "Amazon Türkiye stok ve fiyat sözleşmesi doğrulandı. Canlı yazma yapılmadı.\n";

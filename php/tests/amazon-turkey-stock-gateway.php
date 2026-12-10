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
$listing=['sku'=>$sku,'summaries'=>[['marketplaceId'=>$market,'status'=>['BUYABLE'],'productType'=>'APPLIANCE']],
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
$failure=true;
declined(fn()=>$gateway->submit($config,$target,2,$deadline),'Amazon reddi kabul belgesi üretmemeli.');
$failure=false;
$listing['summaries'][0]['status']=['DISCOVERABLE'];
$inactive=$gateway->read($config,$sku,$deadline);
declined(fn()=>$gateway->submit($config,$inactive,2,$deadline),'Satışa kapalı ilana yazılmamalı.');
$listing['fulfillmentAvailability']=[['fulfillmentChannelCode'=>'AMAZON_EU','quantity'=>4]];
declined(fn()=>$gateway->read($config,$sku,$deadline),'Amazon tarafından gönderilen stok, satıcı stoğu sayılmamalı.');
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

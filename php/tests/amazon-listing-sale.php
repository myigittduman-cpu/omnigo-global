<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/support/MarketplaceStockPilotFixture.php';

use Omnigo\{AmazonTurkeyStockGateway,Database,DirectMarketplaceReadClient,MarketplaceListingSale,MarketplaceStockPilot,MarketplaceStockSchema};

/** Isolate this process from the default connection key and store. */
final class AmazonSaleTestStore
{
    public static int $version=1;
    public function __construct(Database $db){}
    public function version(int $company,string $provider):?int
    {
        return $company===2&&$provider==='amazontr'?self::$version:null;
    }
    public function read(int $company,string $provider):?array
    {
        if($this->version($company,$provider)===null)throw new RuntimeException('Unexpected seller.');
        return ['fields'=>['sellerId'=>'AXTEST123','clientId'=>'test','clientSecret'=>'test','refreshToken'=>'test']];
    }
}
class_alias(AmazonSaleTestStore::class,Omnigo\DirectMarketplaceStore::class);

function assertAmazonSale(bool $valid,string $message):void
{
    if(!$valid)throw new RuntimeException($message);
}

$fixture=new MarketplaceStockPilotFixture();
$db=$fixture->db;
MarketplaceStockSchema::installAccess($db);
$db->run("UPDATE companies SET name='FIESTA ANKASTRE' WHERE id=2");
$db->run('INSERT INTO marketplace_model_access(company_id,enabled) VALUES(2,1)');
$sku='AMZ-SALE';
$target=$fixture->addListing('amazontr',$sku,$sku);
$market=DirectMarketplaceReadClient::AMAZON_TURKEY;
$live=['sku'=>$sku,'summaries'=>[['marketplaceId'=>$market,'status'=>['BUYABLE'],'productType'=>'APPLIANCE','asin'=>'B001234567']],
    'fulfillmentAvailability'=>[['fulfillmentChannelCode'=>'DEFAULT','quantity'=>5]],
    'offers'=>[['marketplaceId'=>$market,'offerType'=>'B2C','price'=>['currency'=>'TRY','amount'=>100.01]]],
    'attributes'=>['fulfillment_availability'=>[['fulfillment_channel_code'=>'DEFAULT','quantity'=>5]],
        'purchasable_offer'=>[['marketplace_id'=>$market,'currency'=>'TRY','audience'=>'ALL','our_price'=>[['schedule'=>[['value_with_tax'=>100.01]]]]]]]];
$remote=$live;
$writes=[];
$gateway=new AmazonTurkeyStockGateway(static function($method,$url,$headers,$body)use(&$writes,&$remote,$sku,$db):array{
    if(str_ends_with($url,'/token'))$result=['access_token'=>'test-token'];
    elseif($method==='GET')$result=$remote;
    else{
        $saved=$db->one('SELECT payload FROM marketplace_listing_transfers WHERE done=0');
        $plan=json_decode($saved['payload'],true,64,JSON_THROW_ON_ERROR);
        assertAmazonSale($plan['lines'][0]['state']==='sending'&&$plan['sale']['amazonBefore']['quantity']===5
            &&$plan['sale']['amazonBefore']['price']===10001,'Koşullar yazma öncesinde kalıcı olarak saklanmalı.');
        $patches=json_decode($body,true,64,JSON_THROW_ON_ERROR)['patches'];
        $value=$patches[0]['value'][0];
        assertAmazonSale($method==='PATCH'&&count($patches)===1&&$patches[0]['op']==='merge'
            &&$patches[0]['path']==='/attributes/purchasable_offer'
            &&array_keys($value)===['marketplace_id','currency','audience','end_at'],'Yalnızca teklif bitiş tarihi gönderilmeli.');
        $writes[]=$value['end_at'];
        $result=['status'=>'ACCEPTED','sku'=>$sku,'submissionId'=>'sample-'.count($writes)];
    }
    return ['status'=>200,'body'=>json_encode($result,JSON_THROW_ON_ERROR)];
});
$service=new MarketplaceListingSale($db,MarketplaceStockPilot::load(),gateway:static fn()=>$gateway);
$queue=static function(bool $active)use($service,$fixture,$target,$db):array{
    static $index=0;
    $id='amazon-listing-sale-'.++$index;
    $service->enqueue(2,$target['productKey'],['listingKey'=>$target['listingKey'],'requestId'=>$id,
        'active'=>$active,'confirmed'=>true],$fixture->actor);
    return $db->one('SELECT * FROM marketplace_listing_transfers WHERE request_id=?',[$id]);
};
$step=static function(array $row,string $expected)use($service,$db):void{
    $saved=$db->one('SELECT payload FROM marketplace_listing_transfers WHERE request_id=?',[$row['request_id']]);
    $plan=json_decode($saved['payload'],true,64,JSON_THROW_ON_ERROR);
    $service->advance($row,$plan);
    $line=$plan['lines'][0];
    assertAmazonSale($line['state']===$expected,$row['request_id'].' '.$expected.' '.$line['state'].' '.$line['message']);
    $db->run('UPDATE marketplace_listing_transfers SET payload=?,done=? WHERE request_id=?',
        [json_encode($plan,JSON_THROW_ON_ERROR),(int)($expected!=='sending'),$row['request_id']]);
};
$closed=$live;
$closed['summaries'][0]['status']=['DISCOVERABLE'];
$closed['attributes']['purchasable_offer'][0]['end_at']=['value'=>AmazonTurkeyStockGateway::closeDate()];
unset($closed['offers'],$closed['fulfillmentAvailability']);
$remote=$closed;
$step($queue(true),'failed');
assertAmazonSale(!$writes,'Kapanış doğrulanmadan tarih silinmemeli.');

$remote=$live;
$close=$queue(false);
$step($close,'sending');
$step($close,'sending');
$remote=$closed;
$step($close,'succeeded');
$open=$queue(true);
$step($open,'sending');
$remote=$live;
$step($open,'succeeded');
$remote=$closed;
$step($queue(true),'failed');
assertAmazonSale($writes===[$closed['attributes']['purchasable_offer'][0]['end_at'],null],
    'Sonlandırılmış bir kapanış ikinci kez kullanılmamalı.');

foreach(['price','quantity','end','missing','connection','changed_before_open','open_unverified'] as $case){
    $remote=$live;
    $count=count($writes);
    $close=$queue(false);
    $step($close,'sending');
    $remote=$closed;
    if($case==='price')$remote['attributes']['purchasable_offer'][0]['our_price'][0]['schedule'][0]['value_with_tax']=95.25;
    if($case==='quantity')$remote['attributes']['fulfillment_availability'][0]['quantity']=4;
    if($case==='end')$remote['attributes']['purchasable_offer'][0]['end_at']['value']='2020-01-01';
    if($case==='missing')unset($remote['attributes']['fulfillment_availability']);
    if(in_array($case,['connection','changed_before_open','open_unverified'],true)){
        $step($close,'succeeded');
        if($case==='connection')AmazonSaleTestStore::$version++;
        if($case==='changed_before_open')$remote['attributes']['fulfillment_availability'][0]['quantity']=6;
        if($case==='open_unverified'){
            $open=$queue(true);
            $step($open,'sending');
            $remote=$live;
            unset($remote['offers']);
            $step($open,'uncertain');
            $count++;
        }else $step($queue(true),'failed');
    }else $step($close,'uncertain');
    assertAmazonSale(count($writes)===$count+1,'Fiyat veya miktar kendiliğinden düzeltilmemeli. '.$case);
}
echo "Amazon Türkiye satış kuyruğu, kapanış kanıtı ve fiyat/stok koruması doğrulandı. Canlı işlem yapılmadı.\n";

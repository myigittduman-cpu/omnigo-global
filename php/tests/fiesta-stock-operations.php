<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{DirectMarketplaceReadClient,ShopifyStockGateway,MediaMarktStockGateway};

function confirmFixture(bool $ok):void
{
    if(!$ok)throw new RuntimeException('Unexpected marketplace operation');
}
$now=time()+30;
$shop=['locationId'=>'7','clientId'=>'fixture','clientSecret'=>'fixture','shopDomain'=>'fixture.myshopify.com'];
$id='gid://shopify/ProductVariant/14';
$client=new DirectMarketplaceReadClient(static function($url,$headers,$deadline,$body)use($id){
    if(str_ends_with($url,'access_token'))return ['access_token'=>'fixture'];
    $payload=json_decode($body,true,flags:JSON_THROW_ON_ERROR);
    $vars=$payload['variables'];
    if(isset($vars['input'])){
        confirmFixture($vars['input']['quantities']===[['inventoryItemId'=>'gid://shopify/InventoryItem/8',
            'locationId'=>'gid://shopify/Location/7','changeFromQuantity'=>9,'quantity'=>8]]);
        return ['data'=>['inventorySetQuantities'=>['inventoryAdjustmentGroup'=>['createdAt'=>'now'],'userErrors'=>[]]]];
    }
    if(isset($vars['variants'])){
        confirmFixture($vars===['id'=>'gid://shopify/Product/9','variants'=>[['id'=>$id,'price'=>'11.05']]]);
        return ['data'=>['productVariantsBulkUpdate'=>['productVariants'=>[['id'=>$id]],'userErrors'=>[]]]];
    }
    confirmFixture($vars===['id'=>$id,'location'=>'gid://shopify/Location/7']);
    return ['data'=>['shop'=>['currencyCode'=>'TRY'],'currentAppInstallation'=>['accessScopes'=>[['handle'=>'write_inventory'],['handle'=>'write_products']]],
        'productVariant'=>['sku'=>'XYZ','price'=>'10.01','id'=>$id,'product'=>['status'=>'ACTIVE','id'=>'gid://shopify/Product/9','onlineStoreUrl'=>'fixture'],
        'inventoryItem'=>['tracked'=>true,'id'=>'gid://shopify/InventoryItem/8','inventoryLevel'=>['quantities'=>[['quantity'=>9]]]]]]];
});
$gateway=new ShopifyStockGateway($client);
$listing=$gateway->read($shop,'XYZ',$now,$id);
confirmFixture($listing['quantity']===9&&$listing['salePriceCents']===1001);
$gateway->submit($shop,$listing,8,$now);
$gateway->submitPrice($shop,$listing,1105,$now);
foreach([['location'=>'other'],['scopes'=>[]],['saleActive'=>false],['sellerId'=>'other']] as $bad){
    try{$gateway->submit($shop,$bad+$listing,8,$now);throw new RuntimeException('Scope violation');}catch(DomainException){}
}
$config=['shopId'=>'123','apiKey'=>'fixture'];
$mirakl=new MediaMarktStockGateway(static function($method,$url,$headers,$body){
    confirmFixture(str_starts_with($url,'https://teknosatr-prod.mirakl.net/api/offers/')&&str_ends_with($url,'?shop_id=123'));
    if($method==='GET')return ['status'=>200,'body'=>json_encode(['offer_id'=>42,'shop_id'=>123,'shop_sku'=>'XYZ','quantity'=>9,'active'=>true,
        'price'=>25,'currency_iso_code'=>'TRY','all_prices'=>[['unit_origin_price'=>25]]],JSON_THROW_ON_ERROR)];
    confirmFixture(str_contains($url,'stock/imports')?str_contains($body,'XYZ;8;;update'):str_contains($body,'XYZ;11.05;'));
    return ['status'=>200,'body'=>'{"import_id":77}'];
},provider:'teknosa');
$row=$mirakl->read($config,'XYZ',$now,'42');
$mirakl->submit($config,$row,8,$now);
$mirakl->submitPrice($config,$row,1105,$now);
echo "Shopify and Teknosa isolated operations OK\n";

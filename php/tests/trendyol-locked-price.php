<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{MarketplaceStockFailure,TrendyolStockGateway};

$checks=0;
function check(bool $ok,string $description):void
{
    global $checks;
    if(!$ok)throw new RuntimeException($description);
    $checks++;
}

$config=['enabled'=>true,'supplierId'=>'101','apiKey'=>'test-key','apiSecret'=>'test-secret'];
$sku='DEMO-101';
$gtin='4006381333931';
$variant=['stockCode'=>$sku,'supplierId'=>101,'barcode'=>$gtin,'onSale'=>false,'stock'=>['quantity'=>4],
    'price'=>['salePrice'=>0,'listPrice'=>160.95],'locked'=>true,'lockReason'=>'HIGH_SALE_PRICING',
    'archived'=>false,'hasViolation'=>false,'blacklisted'=>false];
$page=['page'=>0,'size'=>100,'totalPages'=>1,'totalElements'=>1,
    'content'=>[['title'=>'Test item','variants'=>[$variant]]]];
$batch=['batchRequestId'=>'batch-abc123'];
$requests=[];
$gateway=new TrendyolStockGateway(static function(string $method,string $url,array $headers,?string $json)use(&$page,&$requests,&$batch):array{
    $requests[]=[$method,$url,$json===null?null:json_decode($json,true,64,JSON_THROW_ON_ERROR)];
    return ['status'=>200,'body'=>json_encode($method==='GET'?$page:$batch,JSON_THROW_ON_ERROR)];
});
$deadline=time()+90;
$listing=$gateway->read($config,$sku,$deadline);
$source=['merchantSku'=>$sku,'barcode'=>$gtin,'hepsiburadaSku'=>'HB-DEMO','listingId'=>'listing-demo',
    'remoteIds'=>['HB-DEMO','listing-demo'],'saleActive'=>true,'quantity'=>4,'salePriceCents'=>14899,'checkedAt'=>time()];
check($listing===['merchantSku'=>$sku,'barcode'=>$gtin,'quantity'=>4,'remoteIds'=>[$gtin],'saleActive'=>false,
    'sellerId'=>'101','listPriceCents'=>16095,'salePriceCents'=>0],'The normal read contract changed.');
$requests=[];
$receipt=$gateway->submitLockedSalePrice($config,$listing,$source,14899,$deadline);
check($receipt==='batch-abc123'&&count($requests)===2,'A fresh read and a single write are required.');
check($requests[0]===['GET','https://apigw.trendyol.com/integration/product/sellers/101/products/approved?supplierId=101&stockCode=DEMO-101&size=100&page=0',null],
    'The live check must query the same seller and SKU.');
check($requests[1]===['POST','https://apigw.trendyol.com/integration/inventory/sellers/101/products/price-and-inventory',
    ['items'=>[['barcode'=>$gtin,'salePrice'=>148.99,'listPrice'=>160.95]]]],
    'The sale price is the only changed value. No stock, unlock, archive, or list-price change is permitted.');
$requests=[];
$gateway->submitLockedSalePrice($config,$listing,array_replace($source,['salePriceCents'=>16095]),16095,$deadline);
check(count($requests)===2&&$requests[1][2]['items'][0]['salePrice']===160.95,'A verified price may equal the list price.');

$deny=static function(callable $attempt,string $description)use(&$requests):void{
    $requests=[];
    try{$attempt();}
    catch(DomainException|MarketplaceStockFailure){
        check(!array_diff(array_column($requests,0),['GET']),'Unexpected mutation: '.$description);
        return;
    }
    throw new RuntimeException('Unexpected acceptance: '.$description);
};
$deny(fn()=>$gateway->submitPrice($config,$listing,14899,$deadline),'normal price flow remains closed');
$deny(fn()=>$gateway->submit($config,$listing,4,$deadline),'normal stock flow remains closed');
foreach([['sellerId'=>'102'],['remoteIds'=>['other']],['merchantSku'=>'other'],['saleActive'=>true],['quantity'=>0],
    ['salePriceCents'=>null],['salePriceCents'=>1],['listPriceCents'=>null],['listPriceCents'=>14000]] as $change){
    $deny(fn()=>$gateway->submitLockedSalePrice($config,array_replace($listing,$change),$source,14899,$deadline),
        'target '.array_key_first($change));
}
foreach([['merchantSku'=>'other'],['barcode'=>'5901234123457'],['listingId'=>'another-listing'],['hepsiburadaSku'=>'another-HB'],
    ['remoteIds'=>[]],['saleActive'=>false],['quantity'=>3],['salePriceCents'=>14898],['checkedAt'=>null],
    ['checkedAt'=>time()-61],['checkedAt'=>time()+120]] as $change){
    $deny(fn()=>$gateway->submitLockedSalePrice($config,$listing,array_replace($source,$change),14899,$deadline),
        'reference '.array_key_first($change));
}
foreach([0,-1,16096] as $amount){
    $deny(fn()=>$gateway->submitLockedSalePrice($config,$listing,array_replace($source,['salePriceCents'=>$amount]),$amount,$deadline),
        'invalid amount');
}
foreach(['TYB-ALIAS','488795868','4006381333932','0000000000000'] as $alias){
    $page['content'][0]['variants'][0]['barcode']=$alias;
    $deny(fn()=>$gateway->submitLockedSalePrice($config,array_replace($listing,['barcode'=>$alias,'remoteIds'=>[$alias]]),
        array_replace($source,['barcode'=>$alias]),14899,$deadline),'a seller code or invalid GTIN');
}
$attempt=fn()=>$gateway->submitLockedSalePrice($config,$listing,$source,14899,$deadline);
foreach([['supplierId'=>102],['stockCode'=>'other'],['barcode'=>'5901234123457'],['stock'=>['quantity'=>3]],
    ['price'=>['listPrice'=>170,'salePrice'=>0]],['price'=>['listPrice'=>160.95,'salePrice'=>12]],
    ['price'=>['listPrice'=>160.95]],['locked'=>false],['lockReason'=>'OTHER'],['onSale'=>true],
    ['archived'=>true],['blacklisted'=>true],['hasViolation'=>true],['approved'=>false],['rejected'=>true],
    ['rejectionReasons'=>['Other restriction']]] as $change){
    $page['content'][0]['variants']=[array_replace($variant,$change)];
    $deny($attempt,'fresh read '.array_key_first($change));
}
foreach(['locked','lockReason','archived','onSale','blacklisted','hasViolation'] as $flag){
    $page['content'][0]['variants']=[array_diff_key($variant,[$flag=>true])];
    $deny($attempt,'missing '.$flag);
}
$page['content'][0]['variants']=[$variant,array_replace($variant,['barcode'=>'5901234123457'])];
$deny($attempt,'two variants for an identical SKU');
$page['content'][0]['variants']=[$variant,array_replace($variant,['stockCode'=>'other'])];
$deny($attempt,'two variants for an identical barcode');
$page['content'][0]['variants']=[$variant];
$page['totalPages']=2;
$deny($attempt,'incomplete lookup');
$page['totalPages']=1;
$batch=[];$requests=[];
try{$attempt();throw new RuntimeException('A missing receipt cannot confirm submission.');}
catch(MarketplaceStockFailure $failure){
    check($failure->uncertain&&array_column($requests,0)===['GET','POST'],'A missing receipt is uncertain and must not trigger another write.');
}
echo "Trendyol locked price: $checks checks passed.\n";

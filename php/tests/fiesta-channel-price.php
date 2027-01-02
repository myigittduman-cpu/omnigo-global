<?php
declare(strict_types=1);

use Omnigo\{FiestaChannelPrice,MarketplaceAsyncPriceGateway,MarketplaceStockGateway,N11StockGateway,TrendyolStockGateway};

if(PHP_SAPI!=='cli')exit(1);
require __DIR__.'/../bootstrap.php';


function checkPrice(bool $passed,string $scenario):void
{
    if(!$passed)throw new RuntimeException($scenario);
}

final class PriceFixture implements MarketplaceStockGateway,MarketplaceAsyncPriceGateway
{
    public int $reads=0;
    public int $writes=0;
    public int $checks=0;
    public bool $lose=false;
    public string $status='pending';
    public array $offer=['merchantSku'=>'TEST-SKU','remoteIds'=>['33'],'salePriceCents'=>2500,
        'quantity'=>3,'saleActive'=>true,'barcode'=>'0099'];
    public function read(array $configuration,string $sku,int $deadline):array
    {
        ++$this->reads;
        return $this->offer;
    }
    public function submit(array $configuration,array $listing,int $quantity,int $deadline):string
    {
        throw new LogicException('No stock requests');
    }
    public function status(array $configuration,string $receipt,int $deadline):string
    {
        throw new LogicException('No stock receipts');
    }
    public function submitPrice(array $configuration,array $listing,int $price,int $deadline):string
    {
        ++$this->writes;
        if($this->lose)throw new RuntimeException('Lost response');
        return 'test-receipt';
    }
    public function priceStatus(array $configuration,string $receipt,int $price,int $deadline):string
    {
        ++$this->checks;
        checkPrice($receipt==='test-receipt'&&$price===2750,'receipt identity');
        return $this->status;
    }
}

$base=['provider'=>'ciceksepeti','sku'=>'TEST-SKU','remote'=>'33','listing'=>hash('sha256','33'),
    'price'=>2750,'from'=>2500,'state'=>'ready','barcode'=>'0099'];
$config=['enabled'=>true];
$mock=new PriceFixture();
$saved=[];
$save=static function(array $job)use(&$saved,$mock):void{
    checkPrice($job['state']==='sending'&&$job['quantityBefore']===3&&$mock->writes===count($saved),'claim before write');
    $saved[]=$job;
};
$step=static fn(array $target)=>FiestaChannelPrice::advance($mock,$config,$target,$save,time()+20);
checkPrice(FiestaChannelPrice::advance($mock,$config,$base,$save,time())===$base&&$mock->reads===0,'deadline');
foreach([['from'=>null],['from'=>2550],['price'=>0],['price'=>'2750'],['remote'=>'wrong'],['sku'=>'wrong'],
    ['barcode'=>'99'],['provider'=>'shopify'],['provider'=>'amazontr'],['provider'=>'teknosa'],
    ['provider'=>'mediamarkt'],['provider'=>'n11'],['provider'=>'idefix','remote'=>'0099'],
    ['provider'=>'hepsiburada'],['receipt'=>'old']] as $invalid){
    checkPrice($step(array_replace($base,$invalid))['state']==='blocked','invalid input '.json_encode($invalid,JSON_THROW_ON_ERROR));
}
$mock->offer['saleActive']=false;
checkPrice($step($base)['state']==='blocked','closed');
$mock->offer['saleActive']=true;
$mock->offer['salePriceCents']=2750;
checkPrice($step(array_replace($base,['from'=>null]))['state']==='verified','already equal');
$mock->offer['salePriceCents']=2500;
$mock->offer['quantity']=null;
checkPrice($step($base)['state']==='blocked','unknown stock');
$mock->offer['quantity']=3;
checkPrice(FiestaChannelPrice::advance($mock,$config,$base,static fn()=>false,time()+20)['state']==='blocked','failed claim');
checkPrice($mock->writes===0&&$saved===[],'no unsafe writes');
$accepted=$step($base);
checkPrice($accepted['state']==='accepted'&&$accepted['receipt']==='test-receipt'&&count($saved)===1,'accepted');
$reads=$mock->reads;
checkPrice($step($accepted)===$accepted&&$mock->checks===1&&$mock->reads===$reads,'pending is read-only');
$mock->status='done';
checkPrice($step($accepted)['state']==='accepted','delayed publication');
$mock->offer['salePriceCents']=2800;
checkPrice($step($accepted)['state']==='uncertain','third price');
$mock->offer['salePriceCents']=2750;
$mock->offer['quantity']=2;
$verified=$step($accepted);
checkPrice($verified['state']==='verified'&&$verified['quantityChanged']&&$verified['quantityAfter']===2,'concurrent sale');
checkPrice($step($saved[0])['state']==='verified'&&$step($verified)===$verified&&$mock->writes===1,'no replay');
$mock->status='failed';
checkPrice($step($accepted)['state']==='blocked','rejection');
$mock->offer['salePriceCents']=2500;
$mock->offer['quantity']=3;
$mock->lose=true;
$lost=$step($base);
checkPrice($lost['state']==='uncertain'&&$step($lost)===$lost&&$step($saved[1])['state']==='uncertain'&&$mock->writes===2,'lost response');
$mock->offer+=['listingId'=>'abc','hepsiburadaSku'=>'HB123'];
$mock->offer['salePriceCents']=2750;
$hb=array_replace($base,['provider'=>'hepsiburada','remote'=>'HB123','listing'=>hash('sha256','abc')]);
checkPrice($step($hb)['state']==='verified'&&$step(array_replace($hb,['listing'=>'wrong']))['state']==='blocked','HB dual identity');

// Real adapters with injected transports. No network calls or persisted credentials.
$reply=static fn(array $body)=>['status'=>200,'body'=>json_encode($body,JSON_THROW_ON_ERROR)];
$requests=[];$updated=false;
$n11=new N11StockGateway(static function(string $method,string $url,array $headers,?string $body)use(&$requests,&$updated,$reply):array{
    if($method==='GET')return $reply(['totalElements'=>1,'totalPages'=>1,'content'=>[[
        'stockCode'=>'TEST-SKU','sender'=>'SELLER','sellerId'=>8,'n11ProductId'=>33,'quantity'=>3,
        'status'=>'active','saleStatus'=>'on_sale','salePrice'=>$updated?27.5:25,'listPrice'=>30,
    ]]]);
    if(str_ends_with($url,'price-stock-update')){
        $requests[]=json_decode($body,true,32,JSON_THROW_ON_ERROR)['payload']['skus'];
        return $reply(['id'=>123,'status'=>'IN_QUEUE','type'=>'SKU_UPDATE']);
    }
    $updated=true;
    return $reply(['taskId'=>123,'status'=>'PROCESSED','skus'=>['totalElements'=>1,'content'=>[[
        'itemCode'=>'TEST-SKU','status'=>'SUCCESS','taskId'=>123,'ownerId'=>8,'sku'=>['salePrice'=>27.5],
    ]]]]);
});
$local=$config+['apiKey'=>bin2hex(random_bytes(12)),'apiSecret'=>bin2hex(random_bytes(12)),'sellerId'=>8,'supplierId'=>8];
$target=array_replace($base,['provider'=>'n11']);
$claim=static fn(array $row):bool=>$row['state']==='sending';
checkPrice(FiestaChannelPrice::advance($n11,$local,array_replace($target,['price'=>3200]),$claim,time()+20)['state']==='blocked','preserve list price');
$result=FiestaChannelPrice::advance($n11,$local,$target,$claim,time()+20);
checkPrice($result['state']==='accepted'&&$result['receipt']==='123','n11 submit');
checkPrice(FiestaChannelPrice::advance($n11,$local,$result,$claim,time()+20)['state']==='verified'&&$updated,'n11 receipt and readback');
checkPrice($requests===[[['stockCode'=>'TEST-SKU','salePrice'=>27.5,'listPrice'=>30]]],'n11 price-only payload');
$trendyol=new TrendyolStockGateway(static fn()=>$reply(['batchRequestId'=>'accepted','status'=>'PENDING']));
$pending=array_replace($base,['provider'=>'trendyol','state'=>'accepted','remote'=>'0099','receipt'=>'accepted']);
checkPrice(FiestaChannelPrice::advance($trendyol,$local,$pending,$claim,time()+20)===$pending,'Trendyol pending');
echo "PASS Fiesta price identity, plans, guarded sends, receipts, readback, stock changes and no replay\n";

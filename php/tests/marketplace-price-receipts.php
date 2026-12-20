<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/support/MarketplaceStockPilotFixture.php';

use Omnigo\{MarketplacePriceQueue,MarketplacePriceWorker,MarketplaceStockPilot,MarketplaceStockSchema,N11StockGateway,TrendyolStockGateway};

function verifyPrice(bool $condition,string $context):void
{
    if(!$condition)throw new RuntimeException($context);
}

foreach(['n11','trendyol'] as $provider){
    $fixture=new MarketplaceStockPilotFixture();
    $db=$fixture->db;
    MarketplaceStockSchema::installAccess($db);
    $db->run('INSERT INTO marketplace_model_access VALUES(2,1)');
    $n11=$provider==='n11';
    $sku='MERCHANT-SKU';
    $remote=$n11?'772':'4006381333931';
    $card=$fixture->addListing($provider,$remote,$sku);
    $config=['enabled'=>true,'sellerId'=>'101','supplierId'=>'101','apiKey'=>'test-key','apiSecret'=>'test-secret'];
    $amount=100;
    $list=120;
    $receipt=$n11?'361':'batch-abc123';
    $accepted=$n11?['id'=>361,'type'=>'SKU_UPDATE','status'=>'IN_QUEUE']:['batchRequestId'=>$receipt];
    $success=$n11?['taskId'=>361,'status'=>'PROCESSED','skus'=>['totalElements'=>1,'content'=>[
        ['taskId'=>361,'ownerId'=>101,'itemCode'=>$sku,'status'=>'SUCCESS','sku'=>['salePrice'=>109.95]],
    ]]]:['batchRequestId'=>$receipt,'batchRequestType'=>'ProductInventoryUpdate','items'=>[
        ['requestItem'=>['barcode'=>$remote,'salePrice'=>109.95],'status'=>'SUCCESS','failureReasons'=>[]],
    ]];
    $result=$n11?['taskId'=>361,'status'=>'IN_QUEUE']:['batchRequestId'=>$receipt,'status'=>'IN_PROGRESS'];
    $writes=[];
    $queries=0;
    $httpCode=200;
    $transport=static function(string $method,string $url,array $headers,?string $body)use(
        $n11,$sku,$remote,&$amount,&$list,&$accepted,&$result,&$writes,&$queries,&$httpCode
    ):array{
        $path=parse_url($url,PHP_URL_PATH);
        $data=$body===null?null:json_decode($body,true,64,JSON_THROW_ON_ERROR);
        $code=200;
        if(($n11&&$path==='/ms/product/task-details/page-query')||(!$n11&&str_ends_with($path,'/101/products/batch-requests/batch-abc123'))){
            $queries++;
            verifyPrice($n11?($method==='POST'&&$data['taskId']===361):$method==='GET','Invalid receipt lookup');
            $response=$result;
        }elseif($method==='GET'){
            $row=['stockCode'=>$sku,'supplierId'=>101,'sellerId'=>101,'n11ProductId'=>772,'sender'=>'SELLER',
                'quantity'=>5,'listPrice'=>$list,'salePrice'=>$amount,'status'=>'Active','saleStatus'=>'On_Sale'];
            $variant=['stockCode'=>$sku,'supplierId'=>101,'barcode'=>$remote,'stock'=>['quantity'=>5],
                'price'=>['salePrice'=>$amount,'listPrice'=>$list],'onSale'=>true];
            $response=['page'=>0,'totalPages'=>1,'totalElements'=>1,'size'=>100,
                'content'=>[$n11?$row:['title'=>'Product','variants'=>[$variant]]]];
        }else{
            $writes[]=$n11?$data['payload']['skus'][0]:$data['items'][0];
            $response=$accepted;
            $code=$httpCode;
        }
        return ['status'=>$code,'body'=>json_encode($response,JSON_THROW_ON_ERROR)];
    };
    $gateway=$n11?new N11StockGateway($transport):new TrendyolStockGateway($transport);
    $queue=new MarketplacePriceQueue($db);
    $worker=new MarketplacePriceWorker($db,MarketplaceStockPilot::load(),static fn()=>$config,static fn()=>$gateway);
    $enqueue=static function(string $id,int $price)use($queue,$fixture,$card):void{
        $queue->add(2,['requestId'=>$id,'productKey'=>$card['productKey'],'priceCents'=>$price,'confirmed'=>true],$fixture->actor);
    };
    $tick=static function(string $expected)use($worker,$db,$provider):array{
        $db->run('UPDATE marketplace_price_jobs SET due=0');
        verifyPrice($worker->tick(time()+30),'No pending job');
        $job=$db->one('SELECT state,receipt,message FROM marketplace_price_jobs ORDER BY rowid DESC LIMIT 1');
        verifyPrice($job['state']===$expected,$provider.' expected '.$expected.', got '.json_encode($job));
        return $job;
    };

    $enqueue('unchanged-price-01',10000);
    verifyPrice($tick('succeeded')['receipt']===null&&!$writes,'No-op submitted a price');
    $list=null;
    $enqueue('missing-list-price-01',10995);
    $tick('failed');
    verifyPrice(!$writes,'Invalid price sent');
    $list=120;
    $enqueue('real-price-update-01',10995);
    verifyPrice($tick('checking')['receipt']===$receipt,'Raw marketplace receipt must stay readable');
    verifyPrice($writes===[[$n11?'stockCode':'barcode'=>$n11?$sku:$remote,'salePrice'=>109.95,'listPrice'=>120]],'Price write changed stock or list price');
    $amount=109.95;
    $tick('checking');
    foreach(['id','seller','product','price'] as $mismatch){
        $result=$success;
        if($n11){
            $field=['id'=>'taskId','seller'=>'ownerId','product'=>'itemCode','price'=>'sku'][$mismatch];
            $result['skus']['content'][0][$field]=$field==='sku'?['salePrice'=>99]:'999';
        }elseif($mismatch==='id')$result['batchRequestId']='other-batch';
        else $result['items'][0]['requestItem'][['seller'=>'supplierId','product'=>'barcode','price'=>'salePrice'][$mismatch]]='999';
        $tick('checking');
    }
    $amount=100;
    $result=$success;
    $tick('checking');
    $amount=109.95;
    $tick('succeeded');
    verifyPrice(count($writes)===1&&$queries===7,'Receipt and catalogue must agree without a second write');

    $amount=100;
    $enqueue('rejected-price-update-01',10995);
    $tick('checking');
    if($n11)$result['skus']['content'][0]['status']='FAIL';
    else $result['items'][0]['status']='FAILED';
    $amount=109.95;
    $tick('failed');
    $amount=100;
    $httpCode=422;
    $enqueue('price-http-rejection-01',10995);
    $tick('failed');
    $httpCode=503;
    $enqueue('price-response-lost-01',10995);
    $tick('checking');
    $tick('checking');
    $amount=109.95;
    $tick('succeeded');
    verifyPrice(count($writes)===4,'Ambiguous write was replayed');
    if(!$n11){
        $amount=100;
        $httpCode=200;
        $db->run('UPDATE marketplace_price_jobs SET created=?',[time()-18000]);
        $enqueue('expired-batch-query-01',10995);
        $tick('checking');
        $db->run("UPDATE marketplace_price_jobs SET created=?,state='uncertain' WHERE request_id='expired-batch-query-01'",[time()-15000]);
        $amount=109.95;
        $tick('succeeded');
        verifyPrice($queries===8&&count($writes)===5,'Expired batch must only use catalogue verification');
    }
}
echo "n11 ve Trendyol fiyat işlemleri, makbuzlar, kesin retler ve tekrar koruması doğrulandı.\n";

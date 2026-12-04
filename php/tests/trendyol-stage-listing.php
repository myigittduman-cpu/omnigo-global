<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{StockGatewayHttp,TrendyolStageListing};

function verify(bool $condition,string $message):void
{
    if(!$condition)throw new RuntimeException($message);
}

$posts=[];
$phase='create';
$barcodes=['omnigo-test-acik','omnigo-test-koyu'];
$transport=function(string $method,string $url,array $headers,?string $body)use(&$posts,&$phase,$barcodes):array{
    verify(parse_url($url,PHP_URL_HOST)==='stageapigw.trendyol.com','Stage dışı adres kullanılmamalı.');
    verify(in_array('User-Agent: 42 - OmnigoGlobal',$headers,true),'Stage mağaza kimliği başlıkta olmalı.');
    if($method==='POST'){
        $posts[]=['path'=>parse_url($url,PHP_URL_PATH),'items'=>json_decode($body,true,32,JSON_THROW_ON_ERROR)['items']];
        $data=['batchRequestId'=>$phase==='create'?'create-1':'update-1'];
    }else{
        $create=str_ends_with($url,'/create-1');
        $items=array_map(static fn($barcode)=>['requestItem'=>['barcode'=>$barcode,...($create?[]:['quantity'=>8,'listPrice'=>124.50,'salePrice'=>114.50])],
            'status'=>'SUCCESS','failureReasons'=>[]],$barcodes);
        $data=['batchRequestId'=>$create?'create-1':'update-1','batchRequestType'=>$create?'ProductV2OnBoarding':'ProductInventoryUpdate','items'=>$items];
    }
    return ['status'=>200,'body'=>json_encode($data,JSON_THROW_ON_ERROR)];
};
$stage=new TrendyolStageListing(['seller'=>'42','key'=>'fixture','secret'=>'fixture'],$transport);
$deadline=time()+30;
$rows=[];
foreach($barcodes as $index=>$barcode)$rows[]=['barcode'=>$barcode,'stockCode'=>'TEST-'.$index,'productMainId'=>'omnigo-test-model',
    'title'=>'Omnigo deneme ürünü','description'=>'Test ürünü','brandId'=>1,'categoryId'=>2,'quantity'=>3,'listPrice'=>124.50,'salePrice'=>124.50,
    'images'=>[['url'=>'https://example.test/test.jpg']],'attributes'=>[['attributeId'=>1,'attributeValueIds'=>[$index+1]]]];
verify($stage->create($rows,$deadline)==='create-1','İki varyant için oluşturma numarası kaydedilir.');
verify($posts[0]['path']==='/integration/product/sellers/42/v2/products'&&$posts[0]['items']===$rows,'Ürün oluşturma V2 adresi ve varyant yükü doğrulanır.');
verify(array_column($stage->batch('create-1','create',$deadline)['items'],'barcode')===$barcodes,'Oluşturma sonucu iki barkodu doğrular.');
$phase='update';
$changes=[['barcode'=>$barcodes[0],'quantity'=>8,'listPrice'=>124.50,'salePrice'=>114.50]];
verify($stage->update($changes,'create-1',$deadline)==='update-1','Stok ve fiyat gönderimi ayrı parti numarası verir.');
verify($posts[1]['path']==='/integration/inventory/sellers/42/products/price-and-inventory'&&$posts[1]['items']===$changes,'Yalnız seçilen varyantın stok ve fiyatı gönderilir.');
verify($stage->batch('update-1','update',$deadline)['items'][0]['salePrice']===114.50,'Stok ve fiyat sonucu okunabilir.');
try{
    $stage->update([['barcode'=>'omnigo-test-baska','quantity'=>8,'listPrice'=>124.50,'salePrice'=>114.50]],'create-1',$deadline);
    throw new RuntimeException('Oluşturma kaydında olmayan varyant yazılamaz.');
}catch(DomainException){verify(count($posts)===2,'Reddedilen varyant için yazma yapılmamalı.');}
try{
    (new StockGatewayHttp($transport,trendyolStage:true))->request('POST','https://apigw.trendyol.com/integration/fixture',[],[],$deadline,true);
    throw new RuntimeException('Stage istemcisi canlıya bağlanmamalı.');
}catch(InvalidArgumentException){verify(count($posts)===2,'Canlı adres ağ isteğinden önce engellenmeli.');}
echo "Trendyol Stage oluşturma, varyant stok/fiyat, sonuç doğrulama ve ortam ayrımı testleri geçti.\n";

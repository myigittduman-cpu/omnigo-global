<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{AmazonReturnReport,DirectMarketplaceReadClient,SyncFailure};

function requireValue(bool $condition,string $message):void
{
    if(!$condition)throw new RuntimeException($message);
}

$template="order-id\treturn-request-date\treturn-request-status\tamazon-rma-id\torder-item-id\tmerchant-sku\treturn-quantity\tbuyer-name\n";
$config=['clientId'=>'test-id','clientSecret'=>'test-secret','refreshToken'=>'test-refresh'];
$reportId='report-01';
$documentId='amzn1.spdoc.1.4.test';
$requested=false;
$calls=0;
$transport=function(string $url,array $headers,int $deadline,?string $body)use(&$calls,&$requested,$reportId,$documentId):array{
    if(str_contains($url,'api.amazon.com/auth/'))return ['access_token'=>'test-access'];
    $calls++;
    if($body!==null){
        $request=json_decode($body,true,32,JSON_THROW_ON_ERROR);
        requireValue(!$requested&&$request['reportType']===AmazonReturnReport::TYPE
            &&$request['marketplaceIds']===[DirectMarketplaceReadClient::AMAZON_TURKEY],'Yalnız Türkiye iade raporu bir kez istenmeli.');
        $requested=true;
        return ['reportId'=>$reportId];
    }
    if(str_ends_with($url,'/reports/'.$reportId)){
        return ['reportType'=>AmazonReturnReport::TYPE,'marketplaceIds'=>[DirectMarketplaceReadClient::AMAZON_TURKEY],
            'processingStatus'=>$calls===2?'IN_PROGRESS':'DONE','reportDocumentId'=>$documentId];
    }
    requireValue(str_ends_with($url,'/documents/'.$documentId),'Yalnız belirtilen rapor belgesi okunmalı.');
    return ['url'=>'https://s3.amazonaws.com/example'];
};
$job=new AmazonReturnReport(new DirectMarketplaceReadClient($transport),fn()=> $template
    ."100-1234567-1234567\t2026-12-05T12:34:56Z\tAuthorized\tRMA-1\t123\tSKU-1\t2\tÖzel Veri\n");
$state=[];
for($step=0;$step<3;$step++){
    $state=$job->step($config,$state,time()+15);
    requireValue(isset($state['returnScan'])&&!isset($state['lastCompletedAt']),'Rapor indirilmeden tamamlandı gösterilmemeli.');
}
$ready=$job->step($config,$state,time()+15);
$item=$ready['requests']['items'][0];
requireValue($item['kind']==='return'&&$item['quantity']===2&&$item['skus']===['SKU-1'],'İade satırı doğru işlenmeli.');
requireValue(isset($ready['lastCompletedAt'])&&!isset($ready['returnScan'])&&!str_contains(json_encode($ready,JSON_UNESCAPED_UNICODE),'Özel Veri'),'Özel sütun kaydedilmemeli.');
requireValue(AmazonReturnReport::parse($template)===[],'Başlıklı boş rapor sıfır kayıt olarak doğrulanmalı.');
$legacy=$template."100-1234567-1234567\t05-Dec-2026\tAuthorized\tRMA-1\t123\tÜRÜN-ŞĞİ\t2\tÖzel Veri\n";
$encoded=mb_convert_encoding($legacy,'Windows-1254','UTF-8');
$recovered=(new AmazonReturnReport(new DirectMarketplaceReadClient($transport),fn()=>$encoded))->step($config,$state,time()+15);
$result=$recovered['requests']['items'][0];
requireValue($result['createdAt']==='2026-12-05T00:00:00+03:00'&&$result['skus']===['ÜRÜN-ŞĞİ']
    &&$result['id']===$item['id']&&!isset($recovered['returnScan'])&&isset($recovered['lastCompletedAt']),
    'Bekleyen belge yeni rapor alınmadan doğru tarih ve Türkçe karakterlerle tamamlanmalı.');
requireValue(AmazonReturnReport::parse($legacy)===[$result],'Aynı kayıt iki kodlamada da eşit olmalı.');
foreach([str_replace('05-Dec','31-Feb',$legacy),"\xef\xbb\xbf".$encoded,$legacy."\0"] as $invalid){
    try{
        AmazonReturnReport::parse($invalid);
        throw new RuntimeException('Bozuk rapor kabul edildi.');
    }catch(SyncFailure $failure){requireValue($failure->httpStatus===502,'Bozuk rapor yeniden denenmeli.');}
}
try{
    AmazonReturnReport::parse("bilinmeyen\tbelge\n");
    throw new RuntimeException('Geçersiz rapor doğrulanmış sayıldı.');
}catch(SyncFailure $error){requireValue($error->httpStatus===502,'Geçersiz rapor yeniden denenmeli.');}
$fba=AmazonReturnReport::parse("order-id\treturn-date\tsku\tquantity\tproduct-name\tlicense-plate-number\tcustomer-comments\n"
    ."100-1234567-1234567\t2026-12-05T12:34:56Z\tSKU-1\t1\tÜrün\tLABEL-123\tÖzel yorum\n",true);
requireValue(count($fba)===1&&$fba[0]['status']==='fba:received'&&$fba[0]['quantity']===1,'FBA satırı ayrı kaynak olmalı.');
requireValue(!str_contains(json_encode($fba,JSON_UNESCAPED_UNICODE),'LABEL-123')&&!str_contains(json_encode($fba,JSON_UNESCAPED_UNICODE),'Özel yorum'),'Depo raporu özel alanları saklamamalı.');
foreach([false,true] as $warehouse){
    foreach(['CANCELLED','FATAL'] as $terminal){
        $reader=new DirectMarketplaceReadClient(static function(string $url,array $headers,int $deadline,?string $body)use($warehouse,$terminal):array{
            if(str_contains($url,'api.amazon.com/auth/'))return ['access_token'=>'test-access'];
            if($body!==null)return ['reportId'=>'report-02'];
            return ['reportType'=>$warehouse?AmazonReturnReport::FBA_TYPE:AmazonReturnReport::TYPE,'processingStatus'=>$terminal];
        });
        $retry=new AmazonReturnReport($reader);
        $old=$ready+['returnScan'=>['id'=>$reportId,'through'=>time()-180,'from'=>time()-86400],'page'=>1];
        $stopped=$retry->step($config,$old,time()+15,$warehouse);
        requireValue($stopped['requests']===$ready['requests']&&$stopped['lastCompletedAt']===$ready['lastCompletedAt']
            &&!isset($stopped['returnScan'])&&$stopped['returnReportStatus']===strtolower($terminal),'Preserve previous snapshot');
        $next=$retry->step($config,$stopped,time()+15,$warehouse);
        requireValue($next['returnScan']['id']==='report-02'&&!isset($next['returnReportStatus']),'Start a new report');
    }
}
echo "Amazon iade raporları, asenkron durum, boş sonuç ve kişisel veri kapsamı doğrulandı.\n";

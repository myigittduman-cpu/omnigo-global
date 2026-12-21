<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\HepsiburadaListingPublication as Listing;

function checkImport(bool $passed):void
{
    if(!$passed)throw new RuntimeException('Import assertion failed.');
}
function refuseImport(Closure $operation):void
{
    try{$operation();}catch(DomainException|InvalidArgumentException){return;}
    throw new RuntimeException('Unexpected import accepted.');
}
$merchant='00000000-0000-4000-8000-000000000001';
$config=['environment'=>'sandbox','enabled'=>true,'merchantId'=>$merchant,'username'=>'demo',
    'serviceKey'=>'fixture','userAgent'=>'example_dev','_publicationApproved'=>true];
$source=['merchantSku'=>'SELLER-1','Barcode'=>'STORE-REF-12','UrunAdi'=>'Demo white set','stock'=>'3','price'=>'25,50'];
$previous=['attributes'=>$source,'fastListing'=>true,'catalogSku'=>'HBCV0000EXAMPLE','_hbIssue'=>'Missing'];
$card=['sku'=>'SELLER-1','barcode'=>''];
$draft=['title'=>'Demo white set','quantity'=>3,'priceCents'=>2550,'categoryId'=>'100','vatRate'=>20,
    'brandId'=>'Sample','description'=>'Sample white set','attributes'=>[['name'=>'Color','value'=>'White']]];
$fields=['images'=>['https://example.org/images/1.jpg']];
$prepare=static fn($job,$target,$offer)=>Listing::afterCatalogMiss($job,'OLD-1',$source['Barcode'],$target,$offer,$fields);
$item=$prepare($previous,$card,$draft);
checkImport($item['attributes']['Barcode']===$source['Barcode']&&!isset($item['attributes']['kg'])&&!isset($item['attributes']['GarantiSuresi']));
refuseImport(fn()=>$prepare($previous,['barcode'=>'OTHER']+$card,$draft));
refuseImport(fn()=>$prepare($previous,$card,['priceCents'=>100]+$draft));
refuseImport(fn()=>$prepare($previous,$card,['quantity'=>1]+$draft));
refuseImport(fn()=>$prepare(['_hbDenied'=>403]+$previous,$card,$draft));
refuseImport(fn()=>$prepare(['fastListing'=>false]+$previous,$card,$draft));
refuseImport(fn()=>Listing::payload(['barcode'=>$source['Barcode']]+$card,$draft,24,4,$fields['images']));
$stock=[];$catalog=[];$oldRejected=false;$desiRequired=false;$sent=0;
$gateway=new Listing(static function($method,$url,$headers,$body)use($merchant,&$stock,&$catalog,&$oldRejected,&$desiRequired,&$sent){
    $response=static fn(array $data)=>['status'=>200,'body'=>json_encode($data+['success'=>true,'code'=>0],JSON_THROW_ON_ERROR)];
    if($method==='GET'&&str_contains($url,'/listings/merchantid/'))return $response(['listings'=>$stock,'totalCount'=>count($stock)]);
    if($method==='GET'&&str_contains($url,'/all-products-of-merchant/'))return $response(['data'=>$catalog,'last'=>true]);
    if($method==='GET'&&str_contains($url,'/status/OLD-1?'))return $response(['data'=>[['merchant'=>$merchant,'merchantSku'=>'SELLER-1',
        'importStatus'=>$oldRejected?'FAILED':'PROCESSING','importMessages'=>[['severity'=>'ERROR','message'=>'HB product not found by hbSku: HBCV0000EXAMPLE']]]]]);
    if($method==='GET'&&str_contains($url,'/categories/100/attributes'))return $response(['data'=>[
        'baseAttributes'=>[['id'=>'kg','mandatory'=>$desiRequired],['id'=>'Barcode','mandatory'=>true]],
        'attributes'=>[['id'=>'Color','mandatory'=>true]],'variantAttributes'=>[]]]);
    if($method==='POST'&&str_contains($url,'/products/import?')){
        ++$sent;
        checkImport(str_contains($body,'"Barcode":"STORE-REF-12"')&&!str_contains($body,'HBCV0000EXAMPLE')&&!str_contains($body,'_hb'));
        return $response(['data'=>['trackingId'=>'NEW-1']]);
    }
    throw new LogicException('Unexpected API call.');
});
$send=fn()=>$gateway->submit($config,$item,time()+15);
refuseImport($send);
$oldRejected=true;$desiRequired=true;
refuseImport($send);
$desiRequired=false;$catalog=[['merchantSku'=>'ANOTHER','barcode'=>$source['Barcode']]];
refuseImport($send);
$catalog=[];$stock=[['merchantSku'=>'ANOTHER','hepsiburadaSku'=>'HBCV0000EXAMPLE']];
refuseImport($send);
$stock=[];
checkImport($sent===0&&$send()==='NEW-1'&&$sent===1);
$receiptRow=['merchant'=>$merchant,'merchantSku'=>'SELLER-1','barcode'=>$source['Barcode'],'importStatus'=>'SUCCESS',
    'productStatus'=>'Incelenecek','importMessages'=>[]];
$review=static function(array $row)use($config,$item,$source):array{
    $gateway=new Listing(static fn()=>['status'=>200,'body'=>json_encode(['success'=>true,'code'=>0,'data'=>[$row]],JSON_THROW_ON_ERROR)]);
    return $gateway->reviewCatalog($config,'NEW-1',$source['Barcode'],time()+10,$item);
};
checkImport($review($receiptRow)===['state'=>'waiting','acceptedReceipt'=>'NEW-1']);
foreach([['barcode'=>'OTHER'],['importStatus'=>'PROCESSING'],['productStatus'=>'OTHER'],['importMessages'=>[['severity'=>'ERROR']]]] as $change)
    checkImport($review($change+$receiptRow)===['state'=>'waiting']);
$receiptRow['hbSku']='HBCV0000OTHER';
$waiting=['state'=>'waiting','acceptedReceipt'=>'NEW-1'];
$candidate=['barcode'=>$source['Barcode'],'merchantSku'=>'SELLER-1'];
$checks=['validationResults'=>array_map(static fn($name)=>['attributeName'=>$name,'message'=>'Fixture'],
    ['Image5','Image3','Image5','Image0','Image9','Other','Image11'])]+$candidate;
$status='İncelenecek';$rows=[];$readCount=0;
$offer=['merchantSku'=>'SELLER-1','hepsiburadaSku'=>$receiptRow['hbSku'],'isSalable'=>true,'availableStock'=>3,'price'=>25.50];
$listings=[$offer];$offerStatus=200;$offerReads=0;
$lookup=new Listing(static function($method,$url)use($merchant,$receiptRow,&$rows,&$status,&$readCount,&$listings,&$offerStatus,&$offerReads){
    $ok=static fn($result)=>['status'=>200,'body'=>json_encode($result+['success'=>true,'code'=>0],JSON_THROW_ON_ERROR)];
    checkImport($method==='GET');
    if(str_contains($url,'/products/status/NEW-1?'))return $ok(['data'=>[['productStatus'=>$status]+$receiptRow]]);
    if(str_ends_with($url,"/products/products-by-merchant-and-status?merchantId=$merchant&productStatus=WAITING&version=1&page=0&size=100")){
        ++$readCount;
        return $rows===null?['status'=>503]:$ok(['data'=>$rows]);
    }
    if(str_contains($url,'productStatus=MATCHED_WITH_STAGED'))return $ok(['data'=>$rows]);
    if(str_contains($url,'productStatus=PRE_MATCHED'))return $ok(['data'=>[$receiptRow+['brand'=>'Demo','productName'=>'Set']]]);
    if(str_contains($url,'/listings/merchantid/')){
        ++$offerReads;
        return $offerStatus===200?$ok(['listings'=>$listings,'totalCount'=>count($listings)]):['status'=>$offerStatus,'body'=>'{}'];
    }
    throw new LogicException('Unexpected lookup.');
});
$poll=fn()=>$lookup->reviewCatalog($config,'NEW-1',$source['Barcode'],time()+10,$item);
$excluded=[['merchantSku'=>'OTHER']+$checks,['barcode'=>'OTHER']+$checks,['merchant'=>'OTHER']+$checks,['trackingId'=>'OLD-1']+$checks];
$rows=[...$excluded,$checks];
foreach(['İncelenecek','INCELENECEK','incelenecek','WAITING'] as $status)
    checkImport($poll()===$waiting+['validationImages'=>[3,5]]);
foreach(['Ön Katalog Eşleşen','ON KATALOG ESLESEN','MATCHED_WITH_STAGED'] as $status)
    checkImport($poll()===$waiting+['staged'=>true,'validationImages'=>[3,5]]);
$clear=$candidate+['merchant'=>$merchant,'trackingId'=>'NEW-1','hbSku'=>$receiptRow['hbSku'],'validationResults'=>[]];
$staged=$waiting+['staged'=>true,'validationImages'=>[]];
$rows=[['hbSku'=>'OTHER']+$clear];
checkImport($poll()===$staged&&$offerReads===0);
$rows=[['validationResults'=>[['attributeName'=>'Brand']]]+$clear];
checkImport($poll()===$staged&&$offerReads===0);
$rows=[$clear];
foreach([404,503] as $offerStatus)checkImport($poll()===$staged);
checkImport($offerReads===2);
$offerStatus=200;
foreach([[],[$offer,$offer],[['merchantSku'=>'OTHER']+$offer],[['hepsiburadaSku'=>'OTHER']+$offer],
         [['availableStock'=>1]+$offer],[['price'=>25.51]+$offer],[['isSalable'=>false]+$offer],
         [['isLocked'=>true]+$offer],[['barcode'=>'OTHER']+$offer]] as $listings)
    checkImport($poll()===$staged);
$listings=[$offer];
checkImport($lookup->reviewCatalog($config,'NEW-1',$source['Barcode'],time()+10,$item+['shipping'=>['dispatchTime'=>3]])===$staged);
checkImport($poll()===['state'=>'approved','catalogSku'=>$receiptRow['hbSku']]);
$status='WAITING';
$rows=[['validationResults'=>[]]+$candidate];
checkImport($poll()===$waiting+['validationImages'=>[]]);
foreach([null,[],$excluded,[$candidate],[$checks,$checks],[['validationResults'=>'invalid']+$candidate]] as $rows)
    checkImport($poll()===$waiting);
checkImport($readCount===11);
foreach(['Eslesen','Eşleşen','EŞLEŞEN','PRE_MATCHED'] as $status){
    checkImport($poll()===['state'=>'action_required']);
    checkImport($lookup->matchDetails($config,'NEW-1',$item,time()+10)['catalogCode']===$receiptRow['hbSku']);
}
foreach(['Satisa Hazir','Satışa Hazır','SATIŞA HAZIR','MATCHED'] as $status)
    checkImport($poll()===['state'=>'approved','catalogSku'=>$receiptRow['hbSku']]);
foreach(['Urun Bilgileri Eksik','ÜRÜN BİLGİLERİ EKSİK','ürün bilgileri eksik','MISSING_INFO'] as $status)
    checkImport($poll()===['state'=>'rejected']);
checkImport($readCount===11);
$pages=[];$nextPage=1;$firstNumber=0;
$batch=new Listing(static function($method,$url,$headers,$body,$deadline)use($receiptRow,$checks,&$pages,&$nextPage,&$firstNumber){
    checkImport($method==='GET');
    $data=['data'=>[$receiptRow],'success'=>true,'code'=>0];
    if(str_contains($url,'/products/products-by-merchant-and-status?')){
        parse_str(parse_url($url,PHP_URL_QUERY),$query);
        $page=(int)$query['page'];
        $pages[$page]=$deadline;
        $data['number']=$page===0?$firstNumber:$page;
        $data['last']=$page===$nextPage;
        $data['data']=$data['last']?[$checks]:[['merchantSku'=>'OTHER']+$checks];
    }
    return ['status'=>200,'body'=>json_encode($data,JSON_THROW_ON_ERROR)];
});
$batchPoll=fn()=>$batch->reviewCatalog($config,'NEW-1',$source['Barcode'],time()+15,$item);
checkImport($batchPoll()===$waiting+['validationImages'=>[3,5]]&&array_keys($pages)===[0,1]&&$pages[0]===$pages[1]&&$pages[0]<=time()+5);
$pages=[];$firstNumber=9;
checkImport($batchPoll()===$waiting&&array_keys($pages)===[0]);
$pages=[];$firstNumber=0;$nextPage=14;
checkImport($batchPoll()===$waiting&&array_keys($pages)===range(0,9)&&count(array_unique($pages))===1);
echo "Rejected catalog fallback checks passed.\n";

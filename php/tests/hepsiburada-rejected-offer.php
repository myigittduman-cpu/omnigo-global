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
echo "Rejected catalog fallback checks passed.\n";

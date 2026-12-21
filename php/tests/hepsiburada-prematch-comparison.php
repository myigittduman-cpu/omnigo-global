<?php
declare(strict_types=1);

require dirname(__DIR__).'/bootstrap.php';

use Omnigo\HepsiburadaListingPublication;

function verifyComparison(bool $condition,string $error):void
{
    if(!$condition)throw new RuntimeException($error);
}

$merchant='6fc6d90d-ee1d-4372-b3a6-264b1275e9ff';
$config=['enabled'=>true,'environment'=>'sandbox','merchantId'=>$merchant,'username'=>'fake',
    'serviceKey'=>'fake','userAgent'=>'test','_publicationApproved'=>true];
$item=['attributes'=>['merchantSku'=>'SAMPLE','Barcode'=>'8421152151167','Marka'=>'Example',
    'UrunAdi'=>'Sample 60 cm','Image1'=>'https://example.test/seller.jpg']];
$row=['merchant'=>$merchant,'merchantSku'=>'SAMPLE','hbSku'=>'HBTEST000101','productStatus'=>'PRE_MATCHED',
    'importStatus'=>'SUCCESS','barcode'=>'8421152151167','productName'=>'Sample','brand'=>'Example'];
$catalog=['productName'=>'Sample 60','brand'=>'Example brand','hbSku'=>'HBTEST000101','barcode'=>'8421152151167',
    'images'=>[['url'=>'https://example.test/catalog.jpg']]];
$candidate=$row+['matchedHbProductInfo'=>$catalog];
$gateway=new HepsiburadaListingPublication(static function(string $method,string $url)use(&$row,&$candidate):array{
    verifyComparison($method==='GET'&&parse_url($url,PHP_URL_HOST)==='mpop-sit.hepsiburada.com',
        'Only simulated catalog reads are allowed.');
    $result=match(parse_url($url,PHP_URL_PATH)){
        '/product/api/products/status/HB-TEST-1'=>$row,
        '/product/api/products/products-by-merchant-and-status'=>$candidate,
        default=>throw new RuntimeException('Unexpected fixture request.'),
    };
    return ['status'=>200,'body'=>json_encode(['success'=>true,'code'=>0,'data'=>[$result],'last'=>true],JSON_THROW_ON_ERROR)];
});
$read=static fn(array $payload):array=>$gateway->matchDetails($config,'HB-TEST-1',$payload,time()+15);
$match=$read($item);
verifyComparison($match['merchantProduct']===['sku'=>'SAMPLE','barcode'=>'8421152151167','name'=>'Sample 60 cm',
    'brand'=>'Example','image'=>'https://example.test/seller.jpg'],'The submitted SKU and image must stay together.');
verifyComparison($match['catalogProduct']===['sku'=>'HBTEST000101','barcode'=>'8421152151167','name'=>'Sample 60',
    'brand'=>'Example brand','image'=>'https://example.test/catalog.jpg'],'The catalog SKU and image must stay together.');
$candidate['matchedHbProductInfo']['images']=['https://example.test/changed.jpg'];
try{
    $gateway->approveMatch($config,'HB-TEST-1',$item,$match['fingerprint'],time()+15);
    throw new RuntimeException('A new catalog image requires a fresh review.');
}catch(DomainException $error){
    verifyComparison(str_contains($error->getMessage(),'tekrar inceleyin'),'The original comparison must be invalidated.');
}
foreach([['barcode'=>'8421152151168'],['hbSku'=>'HBDIFFERENT']] as $change){
    $candidate['matchedHbProductInfo']=array_replace($catalog,$change);
    try{$read($item);throw new RuntimeException('Conflicting catalog identifiers were accepted.');}
    catch(DomainException){}
}
$candidate=$row+['imageUrl'=>'javascript:alert(1)'];
$plain=$read($item);
verifyComparison($plain['catalogProduct']['image']===null&&$plain['name']==='Sample'&&$plain['catalogCode']==='HBTEST000101',
    'Flat responses must retain the decision fields without unsafe images.');
echo "Hepsiburada pre-match comparison OK\n";

<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{DirectMarketplaceReadClient,AmazonShippingReport,SyncFailure};

function check(bool $ok):void{if(!$ok)throw new RuntimeException('Shipping report check failed');}
$ref='403-1111111-2222222';
$fixture=[$ref=>['retryId'=>7,'orderNumber'=>$ref,'orderedAt'=>gmdate('c',time()-3600),'state'=>'pending',
    'address'=>'','recipientName'=>'','city'=>'Sivas','postalCode'=>'58000','reportLines'=>[['line1','sku',1]]]];
$deny=false;
$client=new DirectMarketplaceReadClient(static function($url,$headers,$deadline,$payload)use(&$deny){
    if(str_contains($url,'auth/o2/token'))return ['access_token'=>'fixture'];
    if($deny)throw new SyncFailure(403);
    if(str_ends_with($url,'/reports')){
        check(json_decode($payload,true)['reportType']===AmazonShippingReport::TYPE);
        return ['reportId'=>'234'];
    }
    if(str_ends_with($url,'/reports/234'))return ['reportType'=>AmazonShippingReport::TYPE,'reportId'=>'234',
        'marketplaceIds'=>[DirectMarketplaceReadClient::AMAZON_TURKEY],'processingStatus'=>'DONE','reportDocumentId'=>'doc'];
    if(str_ends_with($url,'/restrictedDataToken')){
        check(json_decode($payload,true)['restrictedResources']===[['method'=>'GET','path'=>'/reports/2021-06-30/documents/doc']]);
        return ['restrictedDataToken'=>'fixture-document'];
    }
    check(str_ends_with($url,'/documents/doc')&&in_array('x-amz-access-token: fixture-document',$headers,true));
    return ['url'=>'fixture'];
});
$config=['clientId'=>'fixture','clientSecret'=>'fixture','refreshToken'=>'fixture'];
$header="order-id\torder-item-id\tsku\tquantity-purchased\tship-country\tship-postal-code\tship-address-1\trecipient-name\tship-city\n";
$row="$ref\tline1\tsku\t1\tTR\t58000\tTest Street\tExample Recipient\tSivas\n";
$run=static function(string $body)use($config,$client,$fixture,$ref):array{
    $contacts=$fixture;$state=[];
    $reader=new AmazonShippingReport($client,fn()=>$body);
    $reader->fill($contacts,$config,$state,time()+30);
    if(isset($state['shippingReport']['id'])){
        check($state['shippingReport']['cursor']===6);
        $state['shippingReport']['next']=0;
        $reader->fill($contacts,$config,$state,time()+30);
    }
    foreach([$ref,'Example Recipient','Test Street','fixture-document'] as $pii)check(!str_contains(json_encode($state),$pii));
    return [$contacts[$ref],$state['shippingReport']['status']];
};
[$filled,$status]=$run($header.$row);
check($status==='matched'&&$filled['recipientName']==='Example Recipient'&&$filled['address']==='Test Street');
foreach([$row.$row,str_replace('58000','58001',$row),str_replace('sku','x',$row),str_replace('line1','other',$row),
    str_replace('Test Street','****',$row),str_replace('Example Recipient','',$row),str_replace('Sivas','Ankara',$row)] as $bad){
    check($run($header.$bad)[0]===$fixture[$ref]);
}
$deny=true;
check($run($header.$row)===[$fixture[$ref],'permission_required']);
echo "Seller shipping report matching, redaction, scope and permission handling passed.\n";

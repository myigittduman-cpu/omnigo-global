<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{HepsiburadaStockGateway,HepsiburadaStockIdentity,MarketplaceStockJob};

$config=['enabled'=>true,'merchantId'=>'11111111-1111-1111-1111-111111111111',
    'username'=>'fixture','serviceKey'=>'fixture','userAgent'=>'fixture_dev'];
$first=['merchantSku'=>'SHARED','hepsiburadaSku'=>'HB-A','listingId'=>'offer-A','availableStock'=>0,'price'=>50,'isSalable'=>false];
$second=['merchantSku'=>'SHARED','hepsiburadaSku'=>'HB-B','listingId'=>'offer-B','availableStock'=>7,'price'=>100,'isSalable'=>true];
$response=['listings'=>[$first,$second],'totalCount'=>2];
$gateway=new HepsiburadaStockGateway(static function(string $method,string $url,mixed $body)use(&$response):array{
    if($method!=='GET'||$body!==null||!str_contains($url,'merchantSkuList=SHARED'))throw new RuntimeException('Unexpected request');
    return $response;
});
$read=static fn(string $id):array=>MarketplaceStockJob::read($gateway,$config,'SHARED',$id,time()+10);
$reject=static function(Closure $action):void{
    try{$action();}catch(DomainException){return;}
    throw new RuntimeException('Ambiguous or missing identity accepted');
};
foreach([$first,$second] as $expected){
    $job=['listing_key'=>hash('sha256',$expected['listingId']),'remote_id'=>$expected['hepsiburadaSku']];
    foreach([$expected['hepsiburadaSku'],$expected['listingId']] as $id){
        $row=$read($id);
        if(!HepsiburadaStockIdentity::matchesRead($job,$row)||$row['quantity']!==$expected['availableStock']
            ||$row['salePriceCents']!==$expected['price']*100||$row['saleActive']!==$expected['isSalable'])
            throw new RuntimeException('Sibling offer data returned');
    }
}
$reject(fn()=>$gateway->read($config,'SHARED',time()+10));
foreach(['HB-C','hb-a','HB-A ',''] as $id)$reject(fn()=>$read($id));
$response['totalCount']=3;
$reject(fn()=>$read('HB-B'));
$response['totalCount']=2;
foreach([['merchantSku'=>'OTHER'],['merchantSku'=>'SHARED '],['listingId'=>'offer-A'],['hepsiburadaSku'=>'HB-A']] as $change){
    $response['listings']=[$first,array_replace($second,$change)];
    $reject(fn()=>$read($change['listingId']??$change['hepsiburadaSku']??'HB-B'));
}
echo "Hepsiburada variant identity checks passed.\n";

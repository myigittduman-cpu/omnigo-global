<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{DirectMarketplaceReadClient,DirectMarketplaceServicePage,DirectMarketplaceFinance,SyncFailure};

function verifyRead(bool $condition):void
{
    if(!$condition)throw new RuntimeException('Unexpected service result');
}

$config=['shopId'=>'1234','apiKey'=>'fixture'];
$client=new DirectMarketplaceReadClient(static function(string $url):array{
    verifyRead(parse_url($url,PHP_URL_HOST)==='teknosatr-prod.mirakl.net');
    parse_str(parse_url($url,PHP_URL_QUERY),$query);
    verifyRead($query['shop_id']==='1234');
    return ['data'=>[]];
});
foreach(['orderQuestions','requests','finance'] as $kind){
    $data=$client->service('teknosa',$kind,$config,time()-3600,time(),0,null,time()+10);
    $batch=$kind==='finance'?DirectMarketplaceFinance::page('teknosa',$data,$config)
        :DirectMarketplaceServicePage::parse('teknosa',$kind,$data,0);
    verifyRead($batch['items']===[]&&$batch['next']===null);
}
try{
    DirectMarketplaceFinance::page('teknosa',['data'=>[['shop_id'=>9999]]],$config);
    throw new RuntimeException('Cross-store billing cycle accepted');
}catch(SyncFailure $failure){verifyRead($failure->httpStatus===403);}

$base=['id'=>'gid://shopify/Order/1','name'=>'#1','test'=>false,'cancelledAt'=>null,'returnStatus'=>'NO_RETURN'];
$cancelled=[...$base,'cancelledAt'=>'2026-12-10T10:00:00Z'];
$rows=[$cancelled,[...$cancelled,'id'=>'test','test'=>true],[...$base,'id'=>'second','name'=>'#2','returnStatus'=>'RETURN_REQUESTED']];
$page=DirectMarketplaceServicePage::parse('shopify','requests',[
    'nodes'=>$rows,'pageInfo'=>['hasNextPage'=>true,'endCursor'=>'next'],
],0);
verifyRead($page['next']==='next'&&array_column($page['items'],'kind')===['cancellation','return']);
verifyRead(array_column($page['items'],'orderNumber')===['#1','#2']);
echo "Fiesta service reads OK\n";


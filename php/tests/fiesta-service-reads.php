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
$end=['hasNextPage'=>false];
$more=['hasNextPage'=>true,'endCursor'=>'next'];
$line=['id'=>'a','quantity'=>2,'returnReason'=>'OTHER','returnReasonNote'=>'Size',
    'fulfillmentLineItem'=>['lineItem'=>['sku'=>'SKU1','title'=>'Item']]];
$return=['id'=>'r1','status'=>'OPEN','createdAt'=>'2026-12-10T10:00:00Z','returnLineItems'=>['nodes'=>[$line],'pageInfo'=>$more]];
foreach([false,true] as $allowed){
    $reader=new \Omnigo\ShopifyRead('1',static function(string $query,array $vars)use($allowed,$end,$more,$rows,$line,$return):array{
        if(str_contains($query,'currentAppInstallation'))return ['currentAppInstallation'=>['accessScopes'=>[['handle'=>$allowed?'read_returns':'read_orders']]]];
        if(str_contains($query,'orders(')){
            verifyRead(str_contains($query,'returns(')===$allowed);
            $rows[0]['returns']=['nodes'=>[],'pageInfo'=>$end];
            $rows[2]['returns']=['nodes'=>[$return],'pageInfo'=>$more];
            return ['orders'=>['nodes'=>$rows,'pageInfo'=>$end]];
        }
        verifyRead($vars['after']==='next');
        if($vars['id']==='second')return ['order'=>['id'=>'second','returns'=>['nodes'=>[
            ['id'=>'r2','status'=>'DECLINED','returnLineItems'=>['nodes'=>[],'pageInfo'=>$end]]],'pageInfo'=>$end]]];
        verifyRead($vars['id']==='r1');
        return ['return'=>['id'=>'r1','returnLineItems'=>['nodes'=>[['id'=>'b','quantity'=>1]],'pageInfo'=>$end]]];
    });
    $raw=$reader->requests(null,'2026-12-01','2026-12-11');
    $items=DirectMarketplaceServicePage::parse('shopify','requests',$raw,0)['items'];
    verifyRead($raw['returnDetails']===$allowed&&count($items)===($allowed?4:2));
    if($allowed){
        verifyRead(array_column($items,'id')===[$base['id'].':cancel','r1:a','r1:b','r2']);
        verifyRead($items[1]['quantity']===2&&$items[1]['skus']===['SKU1']&&$items[1]['reason']==='OTHER · Size');
        verifyRead($items[2]['skus']===[]&&$items[3]['status']==='DECLINED');
    }
}
$payment=['id'=>'p','kind'=>'SALE','status'=>'SUCCESS','test'=>false,'processedAt'=>'2026-12-10T22:00:00Z',
    'amountSet'=>['shopMoney'=>['amount'=>'185.25','currencyCode'=>'TRY']]];
$finance=DirectMarketplaceFinance::page('shopify',['pageInfo'=>$end,'nodes'=>[
    ['id'=>'one','test'=>false,'transactions'=>[$payment,['id'=>'r','kind'=>'REFUND']+$payment,
        ['test'=>true]+$payment,['kind'=>'AUTHORIZATION']+$payment,['status'=>'FAILURE']+$payment]],
    ['id'=>'two','test'=>true,'transactions'=>[$payment]],
]],[]);
verifyRead(array_column($finance['items'],'netCents')===[18525,-18525]&&$finance['items'][0]['transactionDate']==='2026-12-11');
echo "Fiesta service reads OK\n";


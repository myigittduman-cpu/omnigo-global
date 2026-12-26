<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{Database,DirectMarketplacePages,DirectMarketplaceReadClient,DirectOrderReconciliation,DirectOrderSales};

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->run('CREATE TABLE recent_orders(company_id INTEGER,provider TEXT,payload TEXT)');
foreach([
    ['amazontr','CANCELED',0,null,true],
    ['amazontr','CANCELED',0,1000,true],
    ['amazontr','CANCELED',null,null,false],
    ['amazontr','CANCELED','0',null,false],
    ['amazontr','SHIPPED',0,2000,false],
    ['mediamarkt','CANCELED',0,null,false],
] as $index=>[$provider,$state,$remaining,$gross,$verified]){
    $company=$index+1;
    $order=['externalId'=>'A','createdAt'=>'2026-12-24T13:00:00Z','state'=>$state];
    if($remaining!==null)$order['amazonRemainingCents']=$remaining;
    if($gross!==null)$order['grossCents']=$gross;
    $db->run('INSERT INTO recent_orders VALUES(?,?,?)',[$company,$provider,json_encode($order,JSON_THROW_ON_ERROR)]);
    $rows=iterator_to_array(DirectOrderSales::rows($db,$company,$provider,'2026-12-24','2026-12-24'));
    $sale=json_decode($rows[0]['payload'],true,64,JSON_THROW_ON_ERROR);
    if(($sale['amazonRemainingCents']??null)!==($verified?0:null)||$sale['grossCents']!==$gross
        ||$sale['cancelCents']!==($state==='CANCELED'?$gross:0)||$sale['returnCents']!==null){
        throw new RuntimeException("Invalid projection for case $index");
    }
}
echo "Verified Amazon remaining sales projection passed.\n";
$window=static fn(int $from,int $end)=>['from'=>gmdate('c',$from),'through'=>gmdate('c',$end),'total'=>0,'state'=>'empty'];
$first=$window(100,200);
$next=$window(150,250);
if(DirectOrderSales::continuousStart($first,$next)!==100
    ||DirectOrderSales::continuousStart(['verifiedSince'=>80]+$first,$next)!==80
    ||DirectOrderSales::continuousStart($first,$window(201,300))!==201
    ||DirectOrderSales::continuousStart(['total'=>1]+$first,$next)!==150
    ||DirectOrderSales::continuousStart($first,['state'=>'issue']+$next)!==null)throw new RuntimeException('Invalid reconciliation coverage');

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->run('CREATE TABLE recent_orders(company_id INTEGER,provider TEXT,external_id TEXT,payload TEXT)');
$clock=time()-3600;
$raw=['orderId'=>'TEST','createdTime'=>gmdate('c',$clock),
    'salesChannel'=>['marketplaceId'=>DirectMarketplaceReadClient::AMAZON_TURKEY],
    'fulfillment'=>['fulfillmentStatus'=>'CANCELLED'],
    'orderItems'=>[['orderItemId'=>'L1','product'=>['sellerSku'=>'SKU','title'=>'Test',
        'price'=>['unitPrice'=>['currencyCode'=>'TRY','amount'=>'100.00']]],
        'quantityOrdered'=>0,'fulfillment'=>['quantityFulfilled'=>0,'quantityUnfulfilled'=>0]]]];
$cancelled=DirectMarketplacePages::orders('amazontr',['orders'=>[$raw]],0)['items'][0];
$expected=[];
DirectOrderReconciliation::append($expected,[$cancelled]);
$db->run("INSERT INTO recent_orders VALUES(1,'amazontr','TEST','{}')");
foreach([[0,1,0],[null,0,0],['0',0,0],[100,1,1]] as [$remaining,$checked,$errors]){
    $local=$cancelled;
    $local['grossCents']=10000;
    $local['amazonRemainingCents']=$remaining;
    $db->run('UPDATE recent_orders SET payload=?',[json_encode($local,JSON_THROW_ON_ERROR)]);
    $comparison=DirectOrderReconciliation::compare($db,1,'amazontr',$expected,$clock-1,$clock+1);
    if($comparison['amountChecked']!==0||$comparison['remainingChecked']!==$checked
        ||$comparison['total']!==$errors||$comparison['counts']['amount']!==$errors){
        throw new RuntimeException('Cancellation balance was confused with the original order total.');
    }
}
echo "Amazon cancellation reconciliation passed.\n";

<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{DirectMarketplacePages,DirectOrderSales};

function projection(array $line,string $state,int $total):array
{
    $order=['order_id'=>'A','currency_iso_code'=>'TRY','order_state'=>$state,'created_date'=>'2026-05-01T12:00:00Z',
        'total_price'=>$total,'order_lines'=>[$line+['order_line_id'=>'X','order_line_state'=>$state]]];
    return DirectMarketplacePages::orders('teknosa',['orders'=>[$order],'total_count'=>1],0)['items'][0];
}
$cancel=projection(['quantity'=>0,'price'=>0,'refunds'=>[],'cancelations'=>[['quantity'=>2,'amount'=>'55.12']]],'CANCELED',0);
if($cancel['products'][0]['quantity']!==0||$cancel['miraklSale']['grossCents']!==5512||$cancel['miraklSale']['cancelCents']!==5512)throw new Exception('Cancellation');
$line=['quantity'=>2,'price'=>100,'cancelations'=>[]];
foreach(['REFUNDED'=>5000,'WAITING_REFUND'=>0] as $state=>$expected){
    $order=projection($line+['refunds'=>[['quantity'=>1,'refund_state'=>$state,'amount'=>50]]],'RECEIVED',100);
    if(($order['miraklSale']['returnCents']??null)!==$expected)throw new Exception('Refund');
}
if(isset(projection($line,'RECEIVED',100)['miraklSale']))throw new Exception('Missing lines');
$period=['from'=>'2026-01-01','to'=>'2026-01-02','orders'=>0,'returnCents'=>0,'returnedOrders'=>0];
$state=['lineRefunds'=>false,'verifiedFrom'=>1,'verifiedThrough'=>time()];
if(DirectOrderSales::period($period,$state)['returnCents']!==0||DirectOrderSales::period($period)['returnCents']!==null)throw new Exception('Empty coverage');
$base=['externalId'=>'A','createdAt'=>'2026-12-01','grossCents'=>900,'cancelCents'=>0,'returnCents'=>0,
    'products'=>[['lineId'=>'X','quantity'=>1,'grossCents'=>900,'cancelledQuantity'=>0]]];
$prior=$base;
$prior['returnCents']=900;
$prior['trendyolSettlementRefund']=['version'=>1,'lineId'=>'X','amountCents'=>900,'originalCents'=>1000,'couponCancelCents'=>100];
$fixed=Omnigo\TrendyolOrderStore::retainSettlement($base,$prior);
if($fixed['returnCents']!==900||$fixed['products'][0]['netQuantity']!==0||Omnigo\TrendyolOrderStore::retainSettlement($base,$fixed)!==$fixed)throw new Exception('Settlement replay');
$base['cancelCents']=900;
if(Omnigo\TrendyolOrderStore::retainSettlement($base,$prior)!==$base)throw new Exception('Conflicting cancellation');

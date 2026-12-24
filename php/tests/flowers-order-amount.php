<?php
declare(strict_types=1);

use Omnigo\DirectMarketplacePages;

require dirname(__DIR__).'/bootstrap.php';

function checkFlowers(bool $ok,string $message):void
{
    if(!$ok)throw new RuntimeException($message);
}

$base=['orderId'=>800,'orderCreateDate'=>'30/11/2026','orderCreateTime'=>'15:07',
    'orderItemStatusId'=>7,'stockCode'=>'CS-1','name'=>'Example','quantity'=>3];
$raw=[
    ['orderItemId'=>10,'totalPrice'=>'155.94'],
    ['orderItemId'=>11,'totalPrice'=>20.05],
    ['orderItemId'=>10,'totalPrice'=>'155.94'],
    ['orderItemId'=>12,'totalPrice'=>0],
    ['orderItemId'=>13,'unitPrice'=>40],
    ['orderItemId'=>14,'totalPrice'=>null],
];
$result=DirectMarketplacePages::orders('ciceksepeti',[
    'supplierOrderListWithBranch'=>array_map(static fn($row)=>$row+$base,$raw),
],0);
$lines=[];
foreach($result['items'] as $order){
    checkFlowers($order['externalId']==='800'&&!isset($order['grossCents']),'Order total must wait for the merge');
    $lines[]=$order['products'][0];
}
checkFlowers(count($lines)===6,'GetOrders lines');
checkFlowers($lines[0]['flowerTotalCents']===15594&&$lines[0]['quantity']===3,'Quantity must not multiply a line total');
checkFlowers($lines[1]['flowerTotalCents']===2005,'Decimal conversion');
checkFlowers(DirectMarketplacePages::flowerTotal(array_slice($lines,0,4))===17599,'Repeated line counted once');
checkFlowers(DirectMarketplacePages::flowerTotal([$lines[3]])===0,'Free item');
checkFlowers(!isset($lines[4]['flowerTotalCents'])&&!isset($lines[5]['flowerTotalCents']),'No unit price fallback');
checkFlowers(DirectMarketplacePages::flowerTotal($lines)===null,'Missing amount invalidates order total');
checkFlowers(DirectMarketplacePages::flowerTotal([])===null,'Empty order');
checkFlowers(DirectMarketplacePages::flowerTotal([$lines[0],['lineId'=>'10','flowerTotalCents'=>200]])===200,'Updated line');
checkFlowers(DirectMarketplacePages::flowerTotal([$lines[0],['lineId'=>'10']])===null,'Missing amount after update');
echo "Flower order amounts OK\n";

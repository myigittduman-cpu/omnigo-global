<?php
declare(strict_types=1);

require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/support/MarketplaceStockPilotFixture.php';

use Omnigo\{DirectMarketplaceOrderStock,InventoryCommonStock,InventoryProjection,MarketplaceListingTransfers,MarketplaceStockSchema,RecentOrderSchema};

function verify(bool $ok,string $message):void
{
    if(!$ok)throw new RuntimeException($message);
}

$fixture=new MarketplaceStockPilotFixture();
$db=$fixture->db;
$db->run("UPDATE companies SET name='FIESTA ANKASTRE' WHERE id=2");
MarketplaceStockSchema::installAccess($db);
$db->run('INSERT INTO marketplace_model_access VALUES(2,1)');
MarketplaceListingTransfers::install($db);
RecentOrderSchema::install($db);
$pool=new InventoryCommonStock($db);
$projection=new InventoryProjection($db);
$card=$fixture->inputs['n11']['productKey'];
$line=['provider'=>'n11','lineKey'=>hash('sha256','item'),'productKey'=>$card,'orderNumber'=>'N11',
    'placedAt'=>gmdate('c',time()-300),'ordered'=>2,'cancelled'=>0,'returned'=>0];
$projection->apply(2,$line,1);
// Start a fresh revision after the original sale has been reconciled.
$db->run('UPDATE '.InventoryCommonStock::TABLE.' SET next_run=? WHERE company_id=2',[PHP_INT_MAX]);
$refund=[...$line,'returned'=>1];
$projection->apply(2,$refund,2);
$pending=$pool->pending(2,$card);
verify($pending['movements']['n11']['restockRequired']===1,'Refund must require a verified restock.');
$projection->apply(2,$refund,3);
verify($pool->pending(2,$card)===$pending,'Replaying a refund must not add units.');
$now=gmdate('c',time()-1);
$db->run('UPDATE '.InventoryCommonStock::TABLE.' SET observed_after=? WHERE company_id=2',[time()-2]);
$db->run("UPDATE inventory_listings SET source_quantity=6,observed_at=?,evidence=? WHERE provider='n11'",[$now,'{"saleActive":0}']);
$pending=$pool->pending(2,$card);
verify($pool->sourceQuantity(2,$pending)===null,'A refund alone must not release stock.');
$evidence=['listing'=>'source-n11','changes'=>['quantity'=>['before'=>5,'after'=>6]]];
$db->run('INSERT INTO audit(company_id,action,after_value,created) VALUES(?,?,?,?)',
    [2,'catalog_observed:n11',json_encode($evidence,JSON_THROW_ON_ERROR),$now]);
verify($pool->sourceQuantity(2,$pending)===null,'A closed offer is not saleable.');
$db->run("UPDATE inventory_listings SET evidence=? WHERE provider='n11'",['{"saleActive":1}']);
verify($pool->sourceQuantity(2,$pending)===6,'An active restocked offer confirms the return.');

$direct=new DirectMarketplaceOrderStock($db);
$amazonCard=$fixture->addListing('amazontr','amz-test','SKU-AMZ')['productKey'];
$order=['externalId'=>'test-amazon','createdAt'=>gmdate('c',time()-300),'state'=>'SHIPPING','stockFulfillment'=>'MERCHANT',
    'products'=>[['lineId'=>'amz-line','sku'=>'SKU-AMZ','quantity'=>2]]];
$sale=$db->transaction(fn()=>$direct->apply(2,'amazontr',$order,[]));
$before=$pool->pending(2,$amazonCard);
$returned=$db->transaction(fn()=>$direct->apply(2,'amazontr',[...$order,'state'=>'RETURNED'],$sale));
verify($returned['stockReservations']===$sale['stockReservations']&&$before===$pool->pending(2,$amazonCard),
    'Order-level return cannot cancel the reservation.');
$db->run('INSERT INTO recent_orders(company_id,provider,external_id,payload,updated) VALUES(?,?,?,?,?)',
    [2,'amazontr',$order['externalId'],json_encode($returned,JSON_THROW_ON_ERROR),$now]);
$claim=['kind'=>'return','status'=>'return:received','quantity'=>1,'createdAt'=>$now,'lineId'=>'amz-line',
    'id'=>'claim-1','orderNumber'=>$order['externalId']];
$db->transaction(fn()=>$direct->received(2,'amazontr',[$claim]));
$pending=$pool->pending(2,$amazonCard);
verify($pending['movements']['Amazon Türkiye']['restockRequired']===1,'Receipt must still require saleable stock.');
$db->transaction(fn()=>$direct->received(2,'amazontr',[$claim]));
verify($pending===$pool->pending(2,$amazonCard),'A repeated received claim must not restock twice.');
$db->transaction(fn()=>$direct->received(2,'amazontr',[[...$claim,'quantity'=>3]]));
verify($pending===$pool->pending(2,$amazonCard),'A receipt cannot exceed the remaining reservation.');
$full=[...$claim,'quantity'=>2];
$db->transaction(fn()=>$direct->received(2,'amazontr',[$full,$claim,$full]));
$complete=$pool->pending(2,$amazonCard);
verify($complete['movements']['Amazon Türkiye']['restockRequired']===2,'Only the additional unit should be restored.');
$stored=json_decode($db->one('SELECT payload FROM recent_orders WHERE company_id=2 AND provider=? AND external_id=?',
    ['amazontr',$order['externalId']])['payload'],true,64,JSON_THROW_ON_ERROR);
verify($stored['stockReservations']['amz-line']['quantity']===0&&$stored['stockReturns'][hash('sha256',$claim['id'])]['quantity']===2,
    'An older receipt must not undo the cumulative quantity.');
$db->transaction(fn()=>$direct->apply(2,'amazontr',[...$order,'state'=>'CANCELLED'],$stored));
verify($complete===$pool->pending(2,$amazonCard),'A cancellation after a complete receipt cannot release additional stock.');
echo "Resalable return checks passed.\n";

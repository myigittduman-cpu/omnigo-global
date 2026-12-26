<?php
declare(strict_types=1);

require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/support/MarketplaceStockPilotFixture.php';

use Omnigo\{InventoryCommonStock,InventoryProjection,MarketplaceListingTransfers,MarketplaceStockSchema};

function requireLedger(bool $condition,string $message):void
{
    if(!$condition)throw new RuntimeException($message);
}

$fixture=new MarketplaceStockPilotFixture();
$db=$fixture->db;
$card=$fixture->inputs['hepsiburada']['productKey'];
$db->run("UPDATE companies SET name='FIESTA ANKASTRE' WHERE id=2");
MarketplaceStockSchema::installAccess($db);
$db->run('INSERT INTO marketplace_model_access VALUES(2,1)');
MarketplaceListingTransfers::install($db);
$db->run("UPDATE inventory_listings SET product_key=?, evidence=? WHERE company_id=2",[$card,'{"saleActive":1}']);
$common=new InventoryCommonStock($db);
$projection=new InventoryProjection($db);
$initial=$common->revision(null);
$pending=static fn():?array=>$common->pending(2,$card);
$observe=static function(string $provider,int $amount)use($db,$card):void{
    $db->run('UPDATE inventory_listings SET source_quantity=?,observed_at=? WHERE company_id=2 AND product_key=? AND provider=?',
        [$amount,gmdate('c'),$card,$provider]);
};
$read=static function()use($db,$card,$pending,$common):?int{
    // Place the projection before the fresh catalogue observation without sleeping.
    $db->run('UPDATE '.InventoryCommonStock::TABLE.' SET observed_after=? WHERE company_id=2 AND product_key=?',[time()-2,$card]);
    return $common->sourceQuantity(2,$pending());
};

$observe('n11',4);
requireLedger(!$common->confirmReference(2,$card,5,$initial)&&$pending()===null,
    'An unmatched channel must block a new common reference.');
$observe('n11',5);
requireLedger(!$common->confirmReference(1,$card,5,$initial),'An unrelated company cannot confirm the same card.');
$db->run("UPDATE inventory_catalog_jobs SET last_success=? WHERE company_id=2 AND provider='n11'",[gmdate('c',time()-3600)]);
requireLedger(!$common->confirmReference(2,$card,5,$initial)&&$pending()===null,
    'Equal quantities cannot establish a reference from stale evidence.');
$db->run("UPDATE inventory_catalog_jobs SET last_success=? WHERE company_id=2 AND provider='n11'",[gmdate('c')]);
requireLedger($common->confirmReference(2,$card,5,$initial),'The equal, verified quantities must establish a reference.');
$base=$pending();
requireLedger($base['verified_base']===5&&(int)$base['movement']===0&&(int)$base['next_run']===PHP_INT_MAX,
    'The reference itself cannot generate another transfer.');

$sale=['provider'=>'n11','lineKey'=>str_repeat('a',64),'productKey'=>$card,'orderNumber'=>'SAMPLE-A',
    'placedAt'=>gmdate('c'),'ordered'=>2,'cancelled'=>0,'returned'=>0];
$other=[...$sale,'provider'=>'Trendyol','lineKey'=>str_repeat('b',64),'orderNumber'=>'SAMPLE-B','ordered'=>1];
$historical=[...$sale,'lineKey'=>str_repeat('d',64),'orderNumber'=>'SAMPLE-D','placedAt'=>gmdate('c',time()-120)];
$projection->apply(2,$historical,1);
requireLedger($pending()===$base,'First sighting of an order included in the count cannot deduct it again.');
$projection->apply(2,$sale,1);
$first=$pending();
requireLedger($first['verified_base']===5&&(int)$first['movement']===-2,'Deduct the ordered quantity exactly once.');
requireLedger(!$common->confirmReference(2,$card,5,$base['revision'])&&$pending()===$first,
    'A delayed acknowledgement cannot overwrite a newer sale.');
$projection->apply(2,$sale,2);
requireLedger($pending()===$first,'A repeated order scan must preserve the revision.');
$projection->apply(2,$other,3);
$observe('n11',3);
$observe('Trendyol',4);
requireLedger($read()===2,'Two channels selling independently must share the same base.');
$db->run("UPDATE inventory_catalog_jobs SET last_success=? WHERE company_id=2 AND provider='trendyol'",[gmdate('c',time()-3600)]);
requireLedger($read()===null,'A stale selling channel cannot authorize a transfer.');
$db->run("UPDATE inventory_catalog_jobs SET last_success=? WHERE company_id=2 AND provider='trendyol'",[gmdate('c')]);
$cancel=[...$sale,'cancelled'=>1];
$projection->apply(2,$cancel,4);
$afterCancel=$pending();
requireLedger((int)$afterCancel['movement']===-2&&$afterCancel['verified_base']===5,
    'A partial cancellation restores exactly one unit.');
$projection->apply(2,$cancel,5);
$projection->apply(2,$sale,2);
$notices=$db->all("SELECT actor_id,payload FROM inventory_change_events WHERE company_id=2 AND state='awaiting_stock'");
$changes=[];
foreach($notices as $notice){
    $info=json_decode($notice['payload'],true,32,JSON_THROW_ON_ERROR);
    if(!isset($info['stockOrderNumber']))continue;
    requireLedger((int)$notice['actor_id']===0,'Order movement cannot impersonate a user');
    $changes[]=[$info['stockOrderNumber'],$info['stockProvider'],$info['movementKind'],$info['delta']];
}
sort($changes);
requireLedger($changes===[['SAMPLE-A','n11','online_cancel',1]],'Exact order movements without duplicate or historical alerts');
requireLedger($pending()===$afterCancel,'Repeated cancellations and older snapshots must not change the balance.');
requireLedger($read()===null,'A channel still showing the original debit requires an audit trace.');
$proof=['listing'=>'source-n11','changes'=>['quantity'=>['before'=>5,'after'=>3]]];
$db->run("INSERT INTO audit(company_id,action,after_value,created) VALUES(2,'catalog_observed:n11',?,?)",
    [json_encode($proof,JSON_THROW_ON_ERROR),gmdate('c')]);
requireLedger($read()===3,'A verified debit followed by cancellation restores one even before the channel catches up.');
$observe('n11',4);
requireLedger($read()===3,'The confirmed balance must include the partial cancellation.');
$observe('Trendyol',8);
requireLedger($read()===null,'A conflicting channel cannot silently replace the reference.');
$observe('Trendyol',4);
$projection->apply(2,[...$sale,'lineKey'=>str_repeat('c',64),'orderNumber'=>'SAMPLE-C','ordered'=>4],6);
$observe('n11',0);
requireLedger((int)$pending()['movement']===-6&&$read()===null,
    'An aggregate deficit must not publish zero or a negative quantity.');
requireLedger(!$db->one('SELECT 1 FROM marketplace_stock_requests')&&!$db->one('SELECT 1 FROM marketplace_listing_transfers'),
    'Reading or validating the reference must not submit a transfer.');

echo "Common stock reference, cancellation, replay, conflict and deficit checks passed.\n";

requireLedger(Omnigo\NotificationCategory::forEvent('operation',['events'=>['inventory_review']])==='stocks',
    'The review must appear under stock notifications.');
requireLedger(str_contains(Omnigo\ActivityNotification::message(['events'=>['inventory_review'],'negative'=>true]),'eksiye'),
    'The alert must explain why stock was held.');
$noticeKey=tempnam(sys_get_temp_dir(),'review-key');
try{
    file_put_contents($noticeKey,random_bytes(32));
    $dispatch=new Omnigo\InventoryCommonStockDispatch($db,new Omnigo\IntegrationVault($db,$noticeKey));
    $review=new ReflectionMethod($dispatch,'review');
    foreach([1,2] as $run)$review->invoke($dispatch,2,$pending());
    requireLedger(count($db->all("SELECT * FROM inventory_change_events WHERE company_id=2 AND payload LIKE '%inventory_review%'"))===1,
        'A negative revision must create exactly one stock review.');
}finally{unlink($noticeKey);}

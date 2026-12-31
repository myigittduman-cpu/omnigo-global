<?php
declare(strict_types=1);

use Omnigo\{ConnectionHealth,CustomerInitialPolicy,CustomerNotificationPolicy,Database,DeliveryCipher,DeliverySchema,InventoryAlerts,
    InventoryChangeEvents,InventoryListingOpening,InventorySchema,MarketplaceCatalogChanges,MarketplaceChangeNotice,
    MarketplaceListingTransfers,MarketplaceStockSchema,NotificationFeed,
    NotificationSchema,PushSchema,ShipmentSchema,SupportSchema};

require dirname(__DIR__).'/bootstrap.php';

function verifyStockNotice(bool $ok,string $reason):void
{
    if(!$ok)throw new RuntimeException($reason);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
MarketplaceStockSchema::install($db);
DeliverySchema::install($db);
ShipmentSchema::install($db);
NotificationSchema::migrate($db);
SupportSchema::migrate($db);
PushSchema::install($db);
$db->run("INSERT INTO companies VALUES(4,'FIESTA ANKASTRE'),(8,'Other')");
$db->run("INSERT INTO users VALUES(1,'admin@example.test','Admin','x','admin',NULL),(2,'client@example.test','Client','x','client',4)");
$profile=CustomerInitialPolicy::template($db);
$profile['notificationClientOptIn']=true;
$profile['notificationAudiences']['client']=['stock'=>true,'stockDepleted'=>true,'stockAdjusted'=>true];
foreach([4,8] as $company)$db->run('INSERT INTO company_profiles(company_id,payload) VALUES(?,?)',
    [$company,json_encode(['workspacePolicy'=>$profile],JSON_THROW_ON_ERROR)]);
$admin=['id'=>1,'role'=>'admin'];
$client=['id'=>2,'role'=>'client','company_id'=>4];
$cutoff=time()-4000;
$before=gmdate('c',$cutoff-1);
$after=gmdate('c',$cutoff);
$old=str_repeat('a',64);
$live=str_repeat('b',64);
$insert=static function(int $company,string $token,string $at,array $body,string $type='operation')use($db):array{
    $db->run("INSERT INTO order_notifications(company_id,provider,order_key,event_type,payload,created) VALUES(?,'n11',?,?,?,?)",
        [$company,$token,$type,json_encode($body,JSON_THROW_ON_ERROR),$at]);
    return $db->one('SELECT * FROM order_notifications WHERE id=?',[$db->insertId()]);
};
$movement=['events'=>['inventory_low'],'section'=>'inventory','audience'=>'admin'];
$legacy=$insert(4,'legacy',$before,$movement);
$peer=$insert(8,'legacy',$before,$movement+['productKey'=>$old]);
verifyStockNotice((new CustomerNotificationPolicy($db,$admin,4))->permits($legacy),'Unmigrated Fiesta must retain its history.');
$db->run('INSERT INTO application_preferences VALUES(?,?,1,?)',[hash('sha256','fiesta-parasut-archive:v1'),'fixture',$cutoff]);
$db->run('INSERT INTO inventory_removed_products VALUES(4,?,?,0)',[$old,$after]);
$direct=$insert(4,'late',$after,$movement+['productKey'=>$old]);
$market=$insert(4,'market',$after,['events'=>[MarketplaceChangeNotice::EVENT],'audience'=>'admin',
    'marketplaceChange'=>['companyId'=>4,'productKey'=>$old]]);
$current=$insert(4,'current',$after,$movement+['productKey'=>$live]);
$order=$insert(4,'order',$before,['productKey'=>$old],'order');
$preserved=[];
foreach(['cancelled','return_updated','document_uploaded','delivery_added'] as $event){
    $preserved[]=$insert(4,$event,$before,['events'=>[$event],'section'=>'orders','productKey'=>$old]);
}
$policy=new CustomerNotificationPolicy($db,$admin,4);
$visible=$db->all('SELECT o.* FROM order_notifications o WHERE o.company_id=4 AND '.$policy->predicate('o.event_type','o.payload','o.id'));
$ids=array_column($visible,'id');
foreach([$legacy,$direct,$market] as $row){
    verifyStockNotice(!in_array($row['id'],$ids,true)&&!$policy->permits($row)&&!CustomerNotificationPolicy::recipient($db,$admin,$row),
        'An archived stock notice was visible or deliverable.');
}
foreach([$current,$order,...$preserved] as $row){
    verifyStockNotice(in_array($row['id'],$ids,true)&&$policy->permits($row),'A current or operational event was hidden: '.$row['order_key']);
}
verifyStockNotice((new CustomerNotificationPolicy($db,$admin,8))->permits($peer),'Tenant isolation failed.');
$feed=(new NotificationFeed($db))->listing(1,4,0,'all','stocks',false);
verifyStockNotice($feed['counts']['all']===1&&$feed['counts']['unread']===1&&array_column($feed['items'],'id')===[$current['id']],
    'Badge totals, paging and rows must use the same scope.');
$clientPolicy=new CustomerNotificationPolicy($db,$client,4);
verifyStockNotice(!$clientPolicy->permits($legacy)&&!$clientPolicy->permits($direct),'Customer could access archived stock.');
verifyStockNotice($clientPolicy->permits($current),'Current customer notification was lost.');
$db->run("INSERT INTO inventory_alerts VALUES(4,'old-alert',?,0,'pending',?)",[$live,$before]);
for($i=0;$i<31;$i++)$db->run("INSERT INTO inventory_change_events VALUES(4,?,?,0,?,'pending',?)",
    ['stale-'.$i,$live,json_encode($movement,JSON_THROW_ON_ERROR),$before]);
$db->run("INSERT INTO inventory_change_events VALUES(4,'stale-restock',?,0,?,'restock_due',?)",
    [$old,json_encode(['events'=>['inventory_adjusted'],'stockProvider'=>'n11','delta'=>1],JSON_THROW_ON_ERROR),$after]);
$db->run("INSERT INTO inventory_change_events VALUES(4,'current-stock',?,0,?,'pending',?)",
    [$live,json_encode(['events'=>['inventory_adjusted'],'delta'=>1],JSON_THROW_ON_ERROR),$after]);
$events=new InventoryChangeEvents($db);
$db->transaction(fn()=>$events->confirmRestock(['companyId'=>4,'productKey'=>$old,'provider'=>'n11','afterQuantity'=>1,'beforeQuantity'=>0],
    'online_cancel_return',$cutoff-50));
$cipher=DeliveryCipher::withKey(random_bytes(32));
verifyStockNotice($events->publish(4,$cipher)===1,'Older events blocked the active queue.');
(new InventoryAlerts($db,$cipher))->publish(4);
verifyStockNotice($db->one("SELECT state FROM inventory_alerts WHERE event_key='old-alert'")['state']==='pending','Old threshold alert was consumed.');
verifyStockNotice($db->one("SELECT state FROM inventory_change_events WHERE event_key='stale-restock'")['state']==='restock_due','Old restock was revived.');
verifyStockNotice($db->one("SELECT state FROM inventory_change_events WHERE event_key='current-stock'")['state']==='sent','Active movement was suppressed.');
verifyStockNotice((int)$db->one("SELECT COUNT(*) AS n FROM inventory_change_events WHERE state='pending'")['n']===31,'Pending history was altered.');
verifyStockNotice($db->one('SELECT payload FROM order_notifications WHERE id=?',[$legacy['id']])['payload']===$legacy['payload'],'Source notification was changed.');
$catalog=new MarketplaceCatalogChanges($db);
foreach([[4,'before',$live,$before],[4,'removed',$old,$after],[4,'after',$live,$after],[8,'peer',$old,$before]] as [$company,$name,$product,$stamp]){
    $payload=json_encode(['provider'=>'n11','listing'=>$name],JSON_THROW_ON_ERROR);
    $db->run("INSERT INTO inventory_change_events VALUES(?,?,?,0,?,'catalog_review',?)",[$company,$name,$product,$payload,$stamp]);
    if($name!=='removed')$db->run("INSERT INTO audit(company_id,action,after_value,created) VALUES(?,'catalog_observed:n11',?,?)",[$company,$payload,$stamp]);
}
foreach(['open','recent'] as $section){
    verifyStockNotice(array_column($catalog->feed(4,'n11')[$section],'listing')===['after'],'Archived catalogue entries escaped: '.$section);
    verifyStockNotice(array_column($catalog->feed(8,'n11')[$section],'listing')===['peer'],'Another catalogue was filtered: '.$section);
}
$opening=new InventoryListingOpening($db);
$key=hash('sha256',"opening\0n11\0listing");
$db->run("INSERT INTO inventory_change_events VALUES(4,?,?,0,'{}','listing_stock',?)",[$key,$old,$before]);
$db->transaction(function()use($opening,$live){
    $opening->cancel(4,'n11','listing');
    $opening->record(4,$live,'n11','listing','NEW',5);
});
verifyStockNotice(!$opening->dispatch(new MarketplaceListingTransfers($db),static fn()=>throw new RuntimeException('Unexpected actor lookup.')),'Legacy opening ran.');
verifyStockNotice($db->one("SELECT created FROM inventory_change_events WHERE event_key=?",[$key])['created']===$before,'Legacy opening was claimed or deleted.');
$health=new ConnectionHealth($db);
$last=new ReflectionMethod(ConnectionHealth::class,'latestUpdates');
$addRequest=static function(int $company,string $stamp,string $id)use($db,$live):void{
    $db->run("INSERT INTO marketplace_stock_requests(company_id,request_id,product_key,listing_key,sku,remote_id,
        quantity,source_quantity,connection_version,request_hash,state,actor_id,created,updated)
        VALUES(?,?,?,'test','ABC','1',1,0,1,'test','failed',1,?,?)",[$company,'pilot:n11:'.$id,$live,$stamp,$stamp]);
};
$addRequest(4,$before,'legacy');
$addRequest(8,$before,'peer');
verifyStockNotice(!isset($last->invoke($health,4)['n11'])&&$last->invoke($health,8)['n11']==='error','Stock health leaked between periods or companies.');
$addRequest(4,$after,'current');
verifyStockNotice($last->invoke($health,4)['n11']==='error','A real new stock transfer failure was hidden.');
verifyStockNotice($health->report($admin+['websiteOnly'=>true],0,4)['company']['pendingListings']===null,'Retired listing count was visible.');
echo "Fiesta Paraşüt stock notification isolation passed\n";

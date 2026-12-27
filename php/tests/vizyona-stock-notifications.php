<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{CustomerNotificationPolicy,Database,DeliveryCipher,InventoryAlerts,InventoryCatalog,InventoryChangeEvents,
    InventoryProgress,InventorySchema,NotificationAudience,NotificationSchema,OperationalNotifications,PushSchema,StockNotificationScope};

function verify(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
NotificationSchema::migrate($db);
PushSchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'VİZYONA'),(2,'TERZİOĞLU SHOP'),(4,'FIESTA ANKASTRE'),(5,'Other')");
$db->run("INSERT INTO application_preferences VALUES('stock_owner:entegra:5','1',1,0)");
$db->run("INSERT INTO users VALUES(1,'admin@test.invalid','Admin','x','admin',NULL),(2,'client@test.invalid','Client','x','client',1)");
verify(StockNotificationScope::muted($db,1),'Vizyona scope');
foreach([2,4,5] as $id)verify(!StockNotificationScope::muted($db,$id),'Other tenants must remain unaffected');
$catalog=new InventoryCatalog($db);
$alerts=new InventoryAlerts($db,DeliveryCipher::withKey(random_bytes(32)));
$progress=new InventoryProgress($db);
$count=fn():int=>(int)$db->one("SELECT COUNT(*) AS n FROM order_notifications WHERE company_id=1")['n'];
$listing=['id'=>'id-1','sku'=>'ABC1','title'=>'Fixture','saleActive'=>true,'quantity'=>3,'offerPriceCents'=>39900];
$key=$catalog->ingest(1,'n11',$listing);
$progress->ensure(1,'n11');
$db->run("UPDATE inventory_catalog_jobs SET last_success=? WHERE company_id=1 AND provider='n11'",[gmdate('c')]);
$alerts->publish(1);
$old=json_encode(['audience'=>'admin','section'=>'inventory','events'=>['inventory_low']],JSON_THROW_ON_ERROR);
$db->run("INSERT INTO order_notifications(company_id,provider,order_key,event_type,payload,created) VALUES(1,'portal','legacy','operation',?,?)",[$old,gmdate('c')]);
$event=$db->one("SELECT * FROM order_notifications WHERE order_key='legacy'");
foreach($db->all("SELECT * FROM users") as $user){
    verify(!NotificationAudience::deliverable($db,$user,$event),'Queued pushes must not reach admins or customers');
    verify(!CustomerNotificationPolicy::recipient($db,$user,$event),'Queued desktop or mail alerts must stop');
}
$movements=new InventoryChangeEvents($db);
$db->transaction(fn()=>$movements->record(1,'movement',$key,0,['events'=>['inventory_adjusted'],'delta'=>-1]));
foreach([0,6] as $quantity){
    $catalog->ingest(1,'n11',[...$listing,'quantity'=>$quantity]);
    verify($alerts->publish(1)===0,'No depletion or restock notice');
    verify((int)$db->one("SELECT quantity FROM inventory_total_state WHERE company_id=1 AND product_key=?",[$key])['quantity']===$quantity,'Readback continues');
}
verify($count()===1&&$db->one("SELECT payload FROM order_notifications WHERE order_key='legacy'")['payload']===$old,'Keep existing history without sending new stock alerts');
$db->transaction(fn()=>$movements->record(1,'late',$key,0,['events'=>['inventory_adjusted'],'movementKind'=>'online_return',
    'restockExpected'=>true,'stockProvider'=>'n11','delta'=>1]));
$db->run("UPDATE inventory_change_events SET created=? WHERE event_key='late'",[gmdate('c',time()-2000)]);
$state=fn()=>$db->one("SELECT state FROM inventory_change_events WHERE company_id=1 AND event_key='late'")['state'];
$audits=fn()=>(int)$db->one("SELECT COUNT(*) AS n FROM audit WHERE company_id=1 AND action='inventory.alert'")['n'];
$before=$audits();
verify($before>=3,'Threshold and movement audits remain available');
$alerts->publish(1);
$alerts->publish(1);
verify($state()==='awaiting_stock'&&$audits()===$before+1,'A muted warning is audited once and does not loop');
$db->transaction(fn()=>$movements->confirmRestock(['companyId'=>1,'productKey'=>$key,'beforeQuantity'=>6,'afterQuantity'=>7,'provider'=>'n11'],'online_return',time()-3000));
verify($state()==='stock_confirmed','Late confirmation still works');
$alerts->publish(1);
verify($state()==='cancelled'&&$count()===1&&$audits()===$before+2,'Cancel only the notice after auditing the confirmation');
$catalog->observe(1,'Hepsiburada',$listing);
$catalog->observe(1,'Hepsiburada',[...$listing,'quantity'=>0,'saleActive'=>false]);
verify($count()===1,'A stock-driven closure must be quiet');
$catalog->observe(1,'Hepsiburada',[...$listing,'quantity'=>5,'offerPriceCents'=>41500]);
verify($count()===2,'A simultaneous price change must remain visible');
$row=$db->one("SELECT id FROM order_notifications ORDER BY id DESC LIMIT 1");
$detail=(new OperationalNotifications($db))->detail(1,(int)$row['id']);
verify($detail['marketplaceChange']['fields']===['Satış fiyatı']&&!isset($detail['marketplaceChange']['afterQuantity']),'Mixed notifications retain only independent changes');
verify(!StockNotificationScope::skipDelivery($db,['company_id'=>1,'event_type'=>'order']),'Real orders still arrive');
echo "Vizyona stock notifications passed\n";

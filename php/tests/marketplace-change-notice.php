<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{ActivityNotification,CustomerNotificationPolicy,Database,HttpError,InventoryCatalog,InventoryProgress,
    InventorySchema,MarketplaceCatalogChanges,MarketplaceChangeNotice,NotificationCategory,OperationalNotifications,OrderNotificationSchema};

function check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
OrderNotificationSchema::install($db);
$db->run("INSERT INTO companies VALUES(2,'Fixture'),(3,'Other')");
$db->run("INSERT INTO users VALUES(1,'admin@example.test','Admin','x','admin',NULL),(2,'client@example.test','Client','x','client',2)");
$now=time();
foreach(['hepsiburada'=>'Hepsiburada','n11'=>'n11','pazarama'=>'Pazarama'] as $code=>$label){
    $db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(2,'channels',?,?),(2,?,'{}',?)",
        [json_encode(['name'=>$label,'selected'=>true]),gmdate('c',$now-400),'integration_'.$code,gmdate('c',$now-400)]);
}
$db->run("INSERT INTO company_profiles(company_id,payload,version) VALUES(2,?,1)",
    [json_encode(['workspacePolicy'=>['pages'=>['inventory'=>'shown']]])]);
$catalog=new InventoryCatalog($db);
$changes=new MarketplaceCatalogChanges($db);
$notifications=new OperationalNotifications($db);
$item=['id'=>'id-1','sku'=>'ST-1','title'=>'Beyaz evye','quantity'=>3,'saleActive'=>true,'offerPriceCents'=>39900,
    'sourceContent'=>['category'=>'Evye','description'=>'old description']];
$count=fn():int=>(int)$db->one('SELECT COUNT(*) n FROM order_notifications')['n'];
$latest=fn():array=>$db->one('SELECT * FROM order_notifications ORDER BY id DESC LIMIT 1');
$offer=fn():array=>$db->one("SELECT * FROM inventory_listings WHERE company_id=2 AND provider='Hepsiburada' AND remote_id='id-1'");
$catalog->observe(2,'Hepsiburada',$item);
$catalog->observe(2,'Hepsiburada',$item);
$catalog->observe(3,'Hepsiburada',$item);
$catalog->observe(2,'Pazarama',$item);
check($count()===0,'Bootstrap must not generate notices');
InventoryProgress::recordVerifiedPass($db,2,'hepsiburada',$now-120,$now-60);
InventoryProgress::recordVerifiedPass($db,2,'pazarama',$now-120,$now-60);
check($count()===0,'No backfill of old audit history');
$changed=[...$item,'quantity'=>1,'offerPriceCents'=>45099];
$catalog->observe(2,'Hepsiburada',$changed);
$catalog->observe(2,'Hepsiburada',$changed);
check($count()===1,'One real change and one replay');
$event=$latest();
$detail=$notifications->detail(2,(int)$event['id']);
$change=$detail['marketplaceChange'];
check($detail['events']===[MarketplaceChangeNotice::EVENT]&&$detail['audience']==='admin'&&$detail['view']==='inventory','Admin-only operation envelope');
check($event['provider']==='hepsiburada'&&$change['provider']==='Hepsiburada'&&$change['companyId']===2&&$change['sku']==='ST-1'
    &&$change['productKey']===$offer()['product_key'],'Exact listing, stock card and tenant');
check($change['fields']===['Stok adedi','Satış fiyatı']&&str_contains($detail['message'],'Stok adedi')
    &&str_contains($detail['message'],'ST-1')&&!str_contains($event['payload'],'45099')&&!str_contains($event['payload'],'description'),'Readable fields, no raw values');
$audit=$db->one('SELECT * FROM audit WHERE id=? AND company_id=2',[$change['auditId']]);
check($detail['auditId']===$change['auditId']&&$audit['action']==='catalog_observed:Hepsiburada'&&$event['order_key']===hash('sha256','operation:'.$audit['id']),'Unique operation references exact audit');
(new MarketplaceChangeNotice($db))->publish(2,$change['auditId'],json_decode($audit['after_value'],true));
check($count()===1,'Retry of an existing audit cannot duplicate a notification');
check(ActivityNotification::key($detail)==='stock'&&NotificationCategory::forEvent('operation',$detail)==='stocks','Stock category');
check((new CustomerNotificationPolicy($db,['id'=>1,'role'=>'admin'],2))->permits($event),'Admin access');
check(!(new CustomerNotificationPolicy($db,['id'=>2,'role'=>'client','company_id'=>2],2))->permits($event),'Client must not see this event');
try{$notifications->detail(3,(int)$event['id']);throw new RuntimeException('Wrong tenant read');}
catch(HttpError $error){check($error->getCode()===404,'No cross-store detail');}
$catalog->observe(2,'Pazarama',[...$item,'saleActive'=>null]);
$catalog->observe(2,'Pazarama',$item);
$catalog->observe(2,'Hepsiburada',[...$changed,'imageCandidates'=>['https://example.test/image.png?token=temporary']]);
check($count()===1,'No approval or initial metadata noise');
$catalog->observe(2,'Hepsiburada',[...$item,'id'=>'id-2','sku'=>'ST-2']);
check($count()===2&&$notifications->detail(2,(int)$latest()['id'])['marketplaceChange']['status']==='added','New offer after initial pass');
$row=$offer();
$proof=json_decode($row['evidence'],true);
$changes->metadata(2,$row,$proof,[...$proof,'metadataContent'=>['description'=>'new description']]);
check($count()===3&&$notifications->detail(2,(int)$latest()['id'])['marketplaceChange']['fields']===['Açıklama'],'Readback describes a genuine metadata update');
$changes->sale(2,$row,$proof,false);
$changes->sale(2,$row,$proof,true);
$detail=$notifications->detail(2,(int)$latest()['id']);
check($count()===4&&$detail['marketplaceChange']['fields']===['Satış durumu']
    &&$db->one('SELECT action FROM audit WHERE id=?',[$detail['auditId']])['action']==='catalog_readback:Hepsiburada','Only verified transitions notify, including autocommit readback');
$db->pdo->beginTransaction();
$catalog->observe(2,'Hepsiburada',[...$changed,'quantity'=>8]);
check($count()===5,'Change is inside the catalogue transaction');
$db->pdo->rollBack();
check($count()===4&&(int)$offer()['source_quantity']===1,'Rollback includes the notification and its audit');
$db->run("UPDATE inventory_listings SET observed_at=? WHERE company_id=2 AND provider='Hepsiburada' AND remote_id='id-1'",[gmdate('c',$now-80)]);
InventoryProgress::recordVerifiedPass($db,2,'hepsiburada',$now-20,$now);
check($count()===5&&$notifications->detail(2,(int)$latest()['id'])['marketplaceChange']['status']==='removed','Verified disappearance is linked to the former offer');
$db->run('INSERT INTO inventory_removed_products VALUES(2,?,?,1)',[$offer()['product_key'],gmdate('c')]);
$catalog->observe(2,'Hepsiburada',[...$changed,'quantity'=>6]);
check($count()===5,'No notice links to a hidden card');
check(!$db->one('SELECT 1 FROM push_deliveries'),'No external push');
echo "Marketplace product change notices passed\n";

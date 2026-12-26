<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{ActivityNotification,CustomerNotificationPolicy,Database,HttpError,InventoryCatalog,InventoryCatalogPage,InventoryProgress,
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
check(str_contains($detail['message'],'3 → 1 adet')&&!isset($detail['saleStock']),'Price changes remain independent');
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
$db->pdo->beginTransaction();
$catalog->observe(2,'Hepsiburada',[...$changed,'saleActive'=>false,'saleRestriction'=>'locked']);
check(str_contains($notifications->detail(2,(int)$latest()['id'])['message'],'ilan kilitlendi'),'Observed restriction reaches the notification');
$db->pdo->rollBack();
$row=$offer();
$proof=json_decode($row['evidence'],true);
$changes->metadata(2,$row,$proof,[...$proof,'metadataContent'=>['description'=>'new description']]);
check($count()===3&&$notifications->detail(2,(int)$latest()['id'])['marketplaceChange']['fields']===['Açıklama'],'Readback describes a genuine metadata update');
$changes->sale(2,$row,$proof,false,true,'Deniz  Kaya');
$changes->sale(2,$row,$proof,true);
$detail=$notifications->detail(2,(int)$latest()['id']);
check(str_contains($detail['message'],'Ürün satışa kapandı')&&!str_contains($detail['message'],'Satış durumu'),'Explicit readback label');
check(str_contains($detail['message'],'İşlemi yapan: Deniz Kaya'),'Admin sees the operator of a verified manual close');
$clientNotice=\Omnigo\ClientNotice::summary('operation',$detail,2);
check(!str_contains(json_encode($clientNotice,JSON_THROW_ON_ERROR),'Deniz')&&str_contains($clientNotice['message'],'elle değiştirildi'),'Customer sees only the reason');
$db->pdo->beginTransaction();
$changes->sale(2,$row,[...$proof,'saleActive'=>false],true,true,'Ada Test');
$opened=$notifications->detail(2,(int)$latest()['id']);
check(str_contains($opened['message'],'Ürün satışa açıldı')&&str_contains($opened['message'],'İşlemi yapan: Ada Test'),'Manual reopen identifies its own operator');
$changes->sale(2,$row,$proof,false,false,'Unused Name');
$observed=$notifications->detail(2,(int)$latest()['id']);
check(!isset($observed['actorName'])&&!str_contains($observed['message'],'İşlemi yapan'),'Pre-existing remote state has no operator');
$db->pdo->rollBack();
$legacy=$detail;
check(str_contains($detail['message'],'elle değiştirildi'),'Verified manual submission');
unset($legacy['marketplaceChange']['saleTransition'],$legacy['marketplaceChange']['saleReason']);
$notices=new MarketplaceChangeNotice($db);
check($notices->restoreTransition(2,$legacy)['marketplaceChange']['saleTransition']===false,'Historical transition from audit');
check($notices->restoreTransition(3,$legacy)===$legacy,'Historical transition never crosses stores');
foreach([2,3,999] as $company)foreach(InventoryCatalogPage::LABELS as $provider){
    foreach([['Kapalı','Açık','Ürün satışa açıldı'],['Açık','Kapalı','Ürün satışa kapandı'],['—','Kapalı',null],['Açık','Açık',null]] as [$from,$to,$expected]){
        $base=['status'=>'changed','sku'=>'TEST-SKU','provider'=>$provider];
        $change=MarketplaceChangeNotice::withTransition([...$base,'companyId'=>$company,'fields'=>['Satış durumu','Stok adedi','Satış fiyatı'],
            'beforeQuantity'=>2,'afterQuantity'=>1],[...$base,'changes'=>[['field'=>'Satış durumu','before'=>$from,'after'=>$to]]]);
        $data=['events'=>[MarketplaceChangeNotice::EVENT],'marketplaceChange'=>$change];
        $admin=ActivityNotification::message($data);
        $client=\Omnigo\ClientNotice::summary('operation',$data,$company)['message'];
        check(MarketplaceChangeNotice::saleLabel($change)===$expected&&!str_contains($client,'TEST-SKU'),'Safe transition');
        check(str_contains($admin,'Satış fiyatı')&&str_contains($admin,'2 → 1 adet'),'Other changes preserved');
        if($expected)check(substr_count($admin,$expected)===1&&substr_count($client,$expected)===1,'Both audiences see one label');
    }
}
foreach([
    [false,['saleRestriction'=>'rejected'],'Pazaryeri ilanı reddetti'],
    [false,['saleRestriction'=>'locked'],'ilan kilitlendi'],
    [false,['changes'=>['saleState'=>['after'=>'depleted']]],'Stok tükendi'],
    [true,['changes'=>['saleState'=>['before'=>'depleted']]],'yeniden açıldı'],
    [true,['operatorSent'=>true],'elle değiştirildi'],
    [false,['changes'=>['quantity'=>['before'=>2,'after'=>0]]],'kapanma nedeni doğrulanamadı'],
    [true,['changes'=>['quantity'=>['before'=>0,'after'=>2]]],'açılma nedeni doğrulanamadı'],
    [false,[],'Değişiklik nedeni doğrulanamadı'],
] as [$active,$entry,$reason]){
    $change=MarketplaceChangeNotice::withTransition([...$base,'fields'=>['Satış durumu']],
        [...$base,'changes'=>[['field'=>'Satış durumu','before'=>$active?'Kapalı':'Açık','after'=>$active?'Açık':'Kapalı']]],$entry);
    $data=['events'=>[MarketplaceChangeNotice::EVENT],'marketplaceChange'=>$change];
    check(str_contains(ActivityNotification::message($data),$reason)&&str_contains(\Omnigo\ClientNotice::summary('operation',$data,2)['message'],$reason),'Sale reason '.$reason);
}
check($count()===4&&$detail['marketplaceChange']['fields']===['Satış durumu']
    &&$db->one('SELECT action FROM audit WHERE id=?',[$detail['auditId']])['action']==='catalog_readback:Hepsiburada','Only verified transitions notify, including autocommit readback');
$db->pdo->beginTransaction();
$catalog->observe(2,'Hepsiburada',[...$changed,'quantity'=>8]);
check($count()===5,'Change is inside the catalogue transaction');
$db->pdo->rollBack();
check($count()===4&&(int)$offer()['source_quantity']===1,'Rollback includes the notification and its audit');
// A single order reflected on two channels is one notice. Preserve independent changes.
$db->pdo->beginTransaction();
$db->run("UPDATE companies SET name='VİZYONA' WHERE id=2");
$catalog->observe(2,'Pazarama',$changed);
$db->run("UPDATE inventory_listings SET observed_at=? WHERE company_id=2 AND remote_id='id-1'",[gmdate('c',$now-120)]);
$card=$offer()['product_key'];
$line=str_repeat('a',64);
$db->run("INSERT INTO inventory_balances(company_id,provider,line_key,product_key,order_number,sequence_no,source_hash,ordered,cancelled,returned,consumed,placed_at,updated)
    VALUES(2,'Hepsiburada',?,?,'private',1,'x',1,0,0,1,?,?)",[$line,$card,gmdate('c',$now-45),gmdate('c',$now-20)]);
$before=$count();
$zero=[...$changed,'quantity'=>0,'saleActive'=>false];
$catalog->observe(2,'Hepsiburada',$zero);
$first=$latest();
$notice=$notifications->detail(2,(int)$first['id']);
check(($notice['saleStock']['orderNumber']??null)==='private','Only admin detail resolves the exact order');
check(($notice['saleStock']['lineKey']??null)===$line&&$notice['saleStock']['count']===1&&$notice['saleStock']['target']===0
    &&$notice['saleStock']['status']==='pending'&&$notice['saleStock']['channels']===[]
    &&str_contains($notice['message'],'1 → 0 adet')&&str_contains($notice['message'],'Ürün satışa kapandı')
    &&!str_contains($first['payload'],'private'),'Sale proof, quantity and no order number');
$catalog->observe(2,'Pazarama',$zero);
check($count()===$before+1&&$notifications->detail(2,(int)$first['id'])['saleStock']['providers']===['Hepsiburada','Pazarama'],'One sale, two observed channels');
$catalog->observe(2,'Pazarama',$changed);
check($count()===$before+2&&!isset($notifications->detail(2,(int)$latest()['id'])['saleStock']),'Restock is independent');
$db->pdo->rollBack();

$db->pdo->beginTransaction();
$db->run("UPDATE companies SET name='FIESTA ANKASTRE' WHERE id=2");
$catalog->observe(2,'Pazarama',$changed);
$db->run("UPDATE inventory_listings SET observed_at=? WHERE company_id=2 AND remote_id='id-1'",[gmdate('c',$now-120)]);
$db->run("INSERT INTO inventory_balances(company_id,provider,line_key,product_key,order_number,sequence_no,source_hash,ordered,cancelled,returned,consumed,placed_at,updated)
    VALUES(2,'Hepsiburada',?,?,'private',1,'x',1,0,0,1,?,?)",[$line,$card,gmdate('c',$now-45),gmdate('c',$now-20)]);
$revision=str_repeat('d',24);
Omnigo\MarketplaceStockSchema::install($db);
$db->run("INSERT INTO inventory_marketplace_stock_sync(company_id,product_key,revision,provider,movement,event_from,observed_after,next_run)
    VALUES(2,?,?,'Hepsiburada',-1,?,?,0)",[$card,$revision,$now-45,$now-20]);
$before=$count();
$catalog->observe(2,'Hepsiburada',$zero);
$first=$latest();
check($notifications->detail(2,(int)$first['id'])['saleStock']['revision']===$revision,'Sale linked to its own stock revision');
$db->run("INSERT INTO marketplace_stock_requests(company_id,request_id,product_key,listing_key,sku,remote_id,quantity,source_quantity,connection_version,request_hash,state,submitted_at,actor_id,created,updated)
    VALUES(2,?,?,?,'ST-1','id-1',0,1,1,'x','succeeded',?,1,?,?)",
    ['pilot:pazarama:sync-'.$revision.'-'.str_repeat('f',16),$card,hash('sha256','id-1'),$now-10,gmdate('c',$now-10),gmdate('c')]);
$db->run('SAVEPOINT check_failure');
$db->run('CREATE TABLE IF NOT EXISTS inventory_catalog_jobs(company_id INTEGER,provider TEXT,last_success TEXT,error TEXT)');
$db->run("INSERT INTO inventory_catalog_jobs(company_id,provider,last_success) VALUES(2,'pazarama',?)",[gmdate('c')]);
$watch=new Omnigo\SaleStockFailure($db);
$current=(new Omnigo\InventoryCommonStock($db))->pending(2,$card);
$db->run("UPDATE marketplace_stock_requests SET state='uncertain',updated=? WHERE company_id=2",[gmdate('c',$now-60)]);
$watch->inspect(2,$current,0);
check($count()===$before+1,'Uncertain is not failed');
$db->run("UPDATE marketplace_stock_requests SET state='failed' WHERE company_id=2");
$watch->inspect(2,$current,0);
check($count()===$before+1,'Old reading cannot prove failure');
$db->run("UPDATE inventory_listings SET observed_at=? WHERE company_id=2 AND provider='Pazarama'",[gmdate('c')]);
$watch->inspect(2,$current,0);
$watch->inspect(2,$current,0);
$failure=$notifications->detail(2,(int)$latest()['id']);
check($count()===$before+2&&$failure['saleStock']['status']==='failed'&&$failure['saleStock']['channels'][0]['provider']==='Pazarama','One verified failure follow-up');
check(NotificationCategory::forEvent('operation',$failure)==='marketplaces','Sale warning belongs in marketplace notices');
$db->run('ROLLBACK TO check_failure');
$catalog->observe(2,'Pazarama',$zero);
check($count()===$before+1&&$notifications->detail(2,(int)$first['id'])['saleStock']['providers']===['Hepsiburada','Pazarama'],'Confirmed sync must not generate another sale');
$db->pdo->rollBack();
// Only exact, active catalogue increases release order-level stock notifications.
foreach(['online_cancel','online_return','online_cancel_return'] as $kind){
    $db->pdo->beginTransaction();
    $db->run("UPDATE companies SET name='FIESTA ANKASTRE' WHERE id=2");
    Omnigo\MarketplaceStockSchema::install($db);
    $db->run("UPDATE inventory_listings SET observed_at=? WHERE company_id=2 AND remote_id='id-1'",[gmdate('c',$now-120)]);
    $pool=new Omnigo\InventoryCommonStock($db);
    $pool->order(2,['productKey'=>$card,'provider'=>'Hepsiburada','orderNumber'=>'HB-123','placedAt'=>gmdate('c',$now-180),
        'cancelledDelta'=>$kind==='online_return'?0:($kind==='online_cancel'?2:1),
        'restockRequired'=>$kind==='online_cancel'?0:($kind==='online_return'?2:1)],['consumed'=>2],0);
    $state=fn()=>$db->one("SELECT state FROM inventory_change_events WHERE company_id=2 AND product_key=? AND state IN ('awaiting_stock','restock_due','stock_confirmed')",[$card])['state']??null;
    $waiting=$kind==='online_cancel'?'restock_due':'awaiting_stock';
    check($state()===$waiting,'Order alone must not notify: '.$kind);
    foreach([[1,true],[2,true],[3,false],[3,true]] as [$quantity,$active]){
        $db->run('SAVEPOINT compare_stock');
        $catalog->observe(2,'Hepsiburada',[...$changed,'quantity'=>$quantity,'saleActive'=>$active]);
        check($state()===($quantity===3&&$active?'stock_confirmed':$waiting),"Proof for $kind quantity $quantity active ".(int)$active);
        $db->run('ROLLBACK TO compare_stock');
    }
    $catalog->observe(2,'Hepsiburada',$changed);
    $catalog->observe(2,'Hepsiburada',[...$changed,'quantity'=>3]);
    check($state()==='stock_confirmed','Unchanged scan before exact increase: '.$kind);
    $db->pdo->rollBack();
}
$db->run("UPDATE inventory_listings SET observed_at=? WHERE company_id=2 AND provider='Hepsiburada' AND remote_id='id-1'",[gmdate('c',$now-80)]);
InventoryProgress::recordVerifiedPass($db,2,'hepsiburada',$now-20,$now);
check($count()===5&&$notifications->detail(2,(int)$latest()['id'])['marketplaceChange']['status']==='removed','Verified disappearance is linked to the former offer');
$db->run('INSERT INTO inventory_removed_products VALUES(2,?,?,1)',[$offer()['product_key'],gmdate('c')]);
$catalog->observe(2,'Hepsiburada',[...$changed,'quantity'=>6]);
check($count()===5,'No notice links to a hidden card');
check(!$db->one('SELECT 1 FROM push_deliveries'),'No external push');

// The two catalogue routes share a listing, but can publish different category descriptions.
$raw=['code'=>'4006381333931','stockCode'=>'PZ-1','displayName'=>'Fixture sink','stockCount'=>4,'salePrice'=>300];
$a=['categoryName'=>'Kitchen','categoryId'=>'a'];
$b=['category'=>['name'=>'Sinks','id'=>'b']];
$page=static fn(array $row,bool $approved=false):array=>InventoryCatalogPage::normalize('pazarama',
    ['success'=>true,'data'=>[$row]],0,$approved?1:0,$approved)['items'][0];
$observe=static fn(array $fields,bool $approved=false)=>$catalog->observe(2,'Pazarama',$page($fields+$raw,$approved));
$readEvidence=static fn():array=>json_decode($db->one(
    "SELECT evidence FROM inventory_listings WHERE company_id=2 AND provider='Pazarama' AND remote_id=?",
    [$raw['code']])['evidence'],true,64,JSON_THROW_ON_ERROR);
$notice=static fn():array=>$notifications->detail(2,(int)$latest()['id'])['marketplaceChange'];
$auditChanges=static fn():array=>json_decode($db->one('SELECT after_value FROM audit WHERE id=?',[$notice()['auditId']])['after_value'],
    true,64,JSON_THROW_ON_ERROR)['changes'];
$digest=static fn(string $value):string=>hash('sha256',json_encode($value,JSON_THROW_ON_ERROR));
$catalog->ingest(2,'Pazarama',$page($a+$raw,true));
check(!isset($readEvidence()['pazaramaCategoryNotice']),'Legacy listing without notice history');
$initialCount=$count();
for($i=0;$i<4;$i++){
    $observe($b,true);
    $observed=$readEvidence()['sourceContent'];
    check($observed['category']==='Sinks'&&$observed['categoryId']==='b','The current seller facts update on the first read');
    $observe($a);
}
check($count()===$initialCount,'Alternating category and category ID must not generate alerts');
$observe($b);
$observe([],true);
$observe(['categoryName'=>' ','categoryId'=>'']);
$observe(['categoryName'=>'&nbsp;','categoryId'=>null],true);
check($count()===$initialCount,'A partial scan or empty category cannot confirm a change');
$observe($a);
$observe($b);
check($count()===$initialCount,'Returning to the old category cancels the candidate');
$db->pdo->beginTransaction();
$observe($b,true);
check($count()===$initialCount+1,'Second matching observation confirms the two fields');
$db->pdo->rollBack();
check($count()===$initialCount,'Rollback keeps the unconfirmed candidate and discards the notification');
$observe($b,true);
$observe($b);
check($count()===$initialCount+1&&$notice()['fields']===['Kategori','Kategori kodu'],'One confirmation per actual transition');
$auditFields=$auditChanges();
check($auditFields['content.category']===['before'=>$digest('Kitchen'),'after'=>$digest('Sinks')]
    &&$auditFields['content.categoryId']===['before'=>$digest('a'),'after'=>$digest('b')],'Audit compares confirmed values, not the last sample');
$commercial=['displayName'=>'Updated sink','stockCount'=>1,'salePrice'=>329];
$observe($commercial+['categoryName'=>'Bath','categoryId'=>'c'],true);
check($count()===$initialCount+2&&$notice()['fields']===['Stok adedi','Satış fiyatı','Ürün adı'],
    'Stock, price and title must be notified immediately without a tentative category');
$observe($commercial+['categoryName'=>'Bath','categoryId'=>'d']);
check($count()===$initialCount+3&&$notice()['fields']===['Kategori'],'A name can be confirmed while the category ID is unsettled');
$observe($commercial+['categoryId'=>'d']);
check($count()===$initialCount+4&&$notice()['fields']===['Kategori kodu']
    &&$auditChanges()['content.categoryId']===['before'=>$digest('b'),'after'=>$digest('d')],'Replaced candidate and general-only confirmation');
$observe($commercial+['categoryId'=>'','categoryName'=>'']);
$observe($commercial+['categoryId'=>'d','categoryName'=>'Bath'],true);
check($count()===$initialCount+4,'Blank source values must not produce a false removal and restoration');
$catalog->observe(2,'n11',[...$item,'id'=>'other','sku'=>'OTHER']);
$catalog->observe(2,'n11',[...$item,'id'=>'other','sku'=>'OTHER','sourceContent'=>['category'=>'Cookers']]);
check($count()===$initialCount+5&&$notice()['provider']==='n11'&&$notice()['fields']===['Kategori'],
    'Other marketplaces still notify on the first observation');
$newRow=['code'=>'4006381333948','stockCode'=>'PZ-2']+$raw;
$catalog->ingest(2,'Pazarama',$page(['categoryName'=>'','categoryId'=>'']+$newRow,true));
$catalog->observe(2,'Pazarama',$page($a+$newRow,true));
$catalog->observe(2,'Pazarama',$page($b+$newRow,true));
check($count()===$initialCount+5,'An unknown initial category and a first candidate are silent on a separate listing');
$catalog->observe(2,'Pazarama',$page($b+$newRow,true));
check($count()===$initialCount+6&&$notice()['sku']==='PZ-2'&&$notice()['fields']===['Kategori','Kategori kodu'],
    'Approved-only changes are confirmed independently per listing');
// Compare the gallery, not the provider's display order or a rotating signature.
$urls=array_map(static fn(int $n):string=>"https://images.example.test/$n.jpg",range(1,12));
$gallery=static function(array $images,int $quantity=4)use($catalog):void{
    $row=['n11ProductId'=>891,'stockCode'=>'IMG-N11','title'=>'Fixture','quantity'=>$quantity,'imageUrls'=>$images];
    $catalog->observe(2,'n11',InventoryCatalogPage::normalize('n11',['totalPages'=>1,'content'=>[$row]],0)['items'][0]);
};
$five=array_slice($urls,0,5);
$gallery($five);
$base=$count();
$reordered=[$urls[0],$urls[1],$urls[3],$urls[2],$urls[4].'?signature=temporary'];
$gallery($reordered);
$photoRow=static fn():array=>$db->one("SELECT evidence FROM inventory_listings WHERE company_id=2 AND provider='n11' AND remote_id='891'");
check($count()===$base&&json_decode($photoRow()['evidence'],true)['imageCandidates']===$reordered,
    'Order changes preserve the seller gallery without a notification');
$gallery($five,2);
check($count()===++$base&&$notice()['fields']===['Stok adedi'],'A genuine stock change survives a reorder');
$gallery([...$five,$urls[5]],2);
check($count()===++$base&&$notice()['fields']===['Görseller'],'A sixth image is an addition');
$gallery($urls,2);
check($count()===++$base&&count($auditChanges()['imageCandidates']['after'])===12,'Gallery includes images after the fifth and tenth');
$gallery(array_reverse($urls),2);
check($count()===$base&&json_decode($photoRow()['evidence'],true)['sourceContent']['images']===array_slice(array_reverse($urls),0,5),
    'A reorder across the display limit stays silent and preserves the first five');
$replacement=$urls;
$replacement[0]='https://images.example.test/new.jpg?signature=hidden';
$gallery(array_reverse($replacement),2);
check($count()===++$base&&$notice()['fields']===['Görseller']&&!str_contains(json_encode($auditChanges()),'signature'),
    'Replacing an image outside the first five is visible, without credentials');
$gallery($five,2);
check($count()===++$base&&$notice()['fields']===['Görseller'],'Removing images is visible');
$gallery([],2);
check($count()===++$base&&$auditChanges()['imageCandidates']['after']===[],'Removing every image is visible');
$gallery([$urls[0]],2);
check($count()===++$base&&$auditChanges()['imageCandidates']['before']===[],'An explicitly empty gallery can gain a first image');
$gallery([$urls[0].'?first',$urls[0].'?second'],2);
check($count()===$base,'Multiple signed references to the same image do not imply an addition');
$gallery($five,2);
$oldEvidence=json_decode($photoRow()['evidence'],true,64,JSON_THROW_ON_ERROR);
unset($oldEvidence['imageTail']);
$db->run("UPDATE inventory_listings SET evidence=? WHERE company_id=2 AND provider='n11' AND remote_id='891'",
    [json_encode($oldEvidence,JSON_THROW_ON_ERROR)]);
$base=$count();
$gallery(array_reverse($urls),2);
check($count()===$base,'A legacy five-image preview can be enriched without a spurious notification');
$gallery(array_slice($urls,0,11),2);
check($count()===$base+1&&$notice()['fields']===['Görseller'],'The next change uses the full baseline');

// Supplementary reads must obey the same rules as the main catalogue.
$hbItem=['id'=>'hb-gallery','sku'=>'IMG-HB','title'=>'Fixture HB','quantity'=>1,'sourceCatalogId'=>'HB-GALLERY'];
$catalog->observe(2,'Hepsiburada',$hbItem);
$metadata=new Omnigo\InventoryMetadataWriter($db);
$refresh=static function(array $images)use($hbItem,$metadata):void{
    $row=['productName'=>$hbItem['title'],'merchantSku'=>$hbItem['sku'],'hbSku'=>$hbItem['sourceCatalogId'],
        'baseAttributes'=>array_map(static fn(int $index,string $url):array=>['name'=>'Image'.($index+1),'value'=>$url],array_keys($images),$images)];
    $page=Omnigo\HepsiburadaProductMetadataPage::normalize(['success'=>true,'last'=>true,'data'=>[$row]],0);
    check($metadata->apply(2,$page['items'][0]),'Metadata fixture must match');
};
$refresh($urls);
$base=$count();
$refresh(array_reverse($urls));
check($count()===$base,'Readback reorder stays silent');
$refresh(array_reverse($replacement));
check($count()===$base+1&&$notice()['fields']===['Görseller'],'Readback replacement notifies');

// Every catalogue provider uses the same comparison regardless of store or notification visibility.
foreach(InventoryCatalogPage::LABELS as $code=>$label){
    if(!Omnigo\DirectMarketplaceTransfers::readsCatalog($code))continue;
    $listing=['id'=>'gallery-'.$code,'sku'=>'TEST-'.$code,'title'=>'Gallery','quantity'=>3,'offerPriceCents'=>15000];
    $observeGallery=static fn(array $photos,int $price=15000)=>$catalog->observe(3,$label,
        [...$listing,'sourceContent'=>['images'=>$photos],'offerPriceCents'=>$price]);
    $observeGallery($five);
    $auditCount=static fn():int=>(int)$db->one('SELECT COUNT(*) n FROM audit WHERE company_id=3 AND action=?',['catalog_observed:'.$label])['n'];
    $initial=$auditCount();
    $observeGallery(array_reverse($five));
    check($auditCount()===$initial,"Order ignored for $code");
    $observeGallery($five,16000);
    $latestFields=static function()use($db,$label):array{
        $audit=$db->one('SELECT after_value FROM audit WHERE company_id=3 AND action=? ORDER BY id DESC LIMIT 1',['catalog_observed:'.$label]);
        return array_keys(json_decode($audit['after_value'],true,64,JSON_THROW_ON_ERROR)['changes']);
    };
    check($auditCount()===$initial+1&&$latestFields()===['offerPriceCents'],"Price retained for $code");
    $observeGallery([$urls[5],...array_slice($five,1)],16000);
    check($auditCount()===$initial+2&&$latestFields()===['imageCandidates'],"Replacement retained for $code");
}
echo "Marketplace product change notices passed\n";

<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{CustomerAccountRoles,Database,DeliveryCipher,DeliverySchema,HttpError,ManagementSchema,OrderDetails,OrderList,RecentOrderSchema,ShipmentSchema,VizyonaWebStore,VizyonaWebSync};

function expectWebOrder(bool $valid,string $message):void
{
    if(!$valid)throw new RuntimeException($message);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
DeliverySchema::install($db);
ShipmentSchema::install($db);
ManagementSchema::install($db);
RecentOrderSchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'VİZYONA'),(2,'Other')");
$grants=['orders'=>['view'=>true]];
$profile=['workspacePolicy'=>['pages'=>['orders'=>'shown'],'users'=>[11=>$grants,12=>$grants],'roles'=>[11=>CustomerAccountRoles::MANAGER,12=>CustomerAccountRoles::LOGISTICS]]];
$db->run('INSERT INTO company_profiles(company_id,payload,version) VALUES(1,?,1)',[json_encode($profile,JSON_THROW_ON_ERROR)]);
$admin=['id'=>1,'role'=>'admin'];
$customer=['id'=>11,'role'=>'client','company_id'=>1];
$storage=sys_get_temp_dir().'/vizyona-list-'.bin2hex(random_bytes(10));
try{
    if(!mkdir($storage.'/vizyona-web',0700,true))throw new RuntimeException('Temporary directory');
    $cipher=new DeliveryCipher($storage.'/backup.key');
    if(file_put_contents($storage.'/backup.key',random_bytes(32))!==32)throw new RuntimeException('Temporary key');
    $source=$cipher->seal(1,'vizyona-web',['excluded'=>['exclude']]);
    if(!file_put_contents($storage.'/vizyona-web/source',$source))throw new RuntimeException('Temporary source');
    $orders=new OrderList($db,new OrderDetails($db,$cipher),new VizyonaWebSync($db,$storage));
    $scope=['from'=>'2026-01-01','to'=>'2026-02-02'];
    $web=$scope+['provider'=>'vizyona-web'];
    $order=['externalId'=>'001','orderNo'=>'001','date'=>'2026-01-01T12:00:00+03:00','totalCents'=>14000,'status'=>'completed',
        'items'=>[['name'=>'Örnek ürün','sku'=>'SKU-web','quantity'=>1]]];
    $contact=['name'=>'Deneme Alıcı','email'=>'admin-only@example.invalid','city'=>'İstanbul','phone'=>'000000009','address'=>'Örnek Mahallesi','company'=>'FirmaTest','billingAddress'=>'FaturaTest'];
    $latest=[['contactCipher'=>$cipher->seal(1,'vizyona-web-contact',$contact),'externalId'=>'002','orderNo'=>'002','status'=>'pending','date'=>'2026-02-01T12:00:00+03:00']+$order,
        ['externalId'=>'003','orderNo'=>'003','status'=>'cancelled']+$order,
        ['externalId'=>'004','orderNo'=>'004','status'=>'returned']+$order,
        ['externalId'=>'exclude','orderNo'=>'Test']+$order];
    $store=new VizyonaWebStore($db,$cipher);
    $store->save(1,[$order],1);
    $store->save(1,$latest,2);
    $latest[0]['contactCipher']=$cipher->seal(1,'vizyona-web-contact',$contact);
    expectWebOrder($store->save(1,$latest,3)['unchanged']===4,'Fresh encryption is not a change');
    $summary=(new VizyonaWebSync($db,$storage))->history(1);
    expectWebOrder(!str_contains(json_encode([$store->list(1),$summary],JSON_THROW_ON_ERROR),'contact'),'No contact in reports');
    $snapshot=$db->all('SELECT * FROM application_preferences');
    expectWebOrder(!str_contains(json_encode($snapshot,JSON_THROW_ON_ERROR),'admin-only'),'No plaintext contact');
    $adminRows=$orders->listing($admin,1,$web+['province'=>'İstanbul','query'=>'FirmaTest FaturaTest'],true);
    expectWebOrder($adminRows['total']===1&&$adminRows['items'][0]['destinations'][0]['email']===$contact['email'],'Admin fields');
    $visible=$orders->listing($customer,1,$web+['query'=>'Deneme alici 000000009 Istanbul']);
    expectWebOrder($visible['total']===1&&!isset($visible['items'][0]['destinations']),'Customer fields');
    expectWebOrder($orders->listing($customer,1,$web+['query'=>'admin-only'])['total']===0,'Hidden contact not searchable');
    for($i=0;$i<100;$i++){
        $value=['externalId'=>'N-'.$i,'createdAt'=>'2026-01-10T12:00:00Z','state'=>'Created','orders'=>1,'grossCents'=>120,'products'=>[['title'=>'Örnek ürün','quantity'=>1]]];
        $db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(1,'order_n11',?,?)",[json_encode($value,JSON_THROW_ON_ERROR),gmdate('c')]);
    }
    foreach(['','Ornek urun'] as $query){
        $ids=[];
        for($page=0;$page<6;$page++){
            $result=$orders->listing($admin,1,$scope+compact('page','query')+['pageSize'=>20]);
            expectWebOrder($result['total']===104&&$result['hasMore']===($page<5),'Full count');
            $ids=[...$ids,...array_column($result['items'],'id')];
        }
        expectWebOrder(count(array_unique($ids))===104&&$ids[0]==='vizyona-web-002'&&end($ids)==='vizyona-web-001','Merge across batch boundaries');
    }
    $result=$orders->listing($admin,1,['provider'=>'vizyona-web'],true);
    expectWebOrder($result['total']===4&&$result['directProviders']->{'vizyona-web'}==='Vizyona Web','Admin archive');
    expectWebOrder($result['items'][3]['readOnly']&&$result['items'][3]['archived']&&$result['items'][3]['grossCents']===14000,'Archived amount');
    foreach(['delivered','pending','returned','cancelled'] as $status)expectWebOrder($orders->listing($admin,1,$web+compact('status'))['total']===1,$status);
    expectWebOrder($orders->listing($admin,1,$web+['province'=>'Ankara'],true)['total']===0,'No address invented');
    expectWebOrder($orders->listing($admin,1,$scope+['provider'=>'n11'])['total']===100,'Marketplace only');
    expectWebOrder($orders->listing($admin,1,$web+['query'=>'sku-web'])['total']===4,'SKU');
    expectWebOrder($orders->listing($admin,1,['from'=>'2026-02-01']+$web)['total']===1,'Date');
    expectWebOrder($orders->listing($admin,1,['from'=>'2026-02-01','history'=>'1']+$web)['historyStart']==='2026-01-01','History');
    expectWebOrder($orders->dailyMarketplaceOrders($admin,1,'2026-01-01')['channels']===[],'No duplicate daily revenue');
    expectWebOrder($orders->listing($customer,1,$web+['query'=>'001'])['total']===1,'Customer visibility');
    $limited=$orders->listing(['id'=>12]+$customer,1,$web);
    expectWebOrder(!isset($limited['items'][0]['grossCents']),'Hidden amounts');
    foreach([$customer,['id'=>12]+$customer] as $viewer){
        $webRows=$orders->listing($viewer,1,$web);
        $closed=array_column($webRows['items'],null,'externalId')['003'];
        expectWebOrder($webRows['total']===3&&$closed['cancellationStatusOnly']==='cancelled','Cancelled web order stays visible without exposing returns');
        expectWebOrder(!array_intersect(['cancelCents','returnCents','grossCents'],array_keys($closed))&&!isset($closed['products'][0]['quantity']),'No cancellation figures on web orders');
    }
    $day='2026-12-15';
    $range=['from'=>$day,'to'=>$day,'provider'=>'n11'];
    foreach(['normal'=>[],'closed'=>['state'=>'Cancelled'],'amount'=>['cancelCents'=>120],'refund'=>['state'=>'RETURNED'],'partial'=>['cancelCents'=>50]] as $key=>$fields){
        $payload=$fields+['externalId'=>'CASE-'.$key,'createdAt'=>$day.'T12:00:00Z','products'=>[
            ['title'=>'Test','quantity'=>1,'grossCents'=>70],['title'=>'Removed','quantity'=>1,'grossCents'=>50,'cancelCents'=>50],
        ]]+$value;
        $db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(1,'order_n11',?,?)",[json_encode($payload,JSON_THROW_ON_ERROR),gmdate('c')]);
    }
    $page=$orders->listing($customer,1,$range);
    $rows=array_column($page['items'],null,'externalId');
    expectWebOrder($page['total']===4&&!isset($rows['CASE-refund'])&&!isset($rows['CASE-normal']['cancellationStatusOnly']),'Only cancelled rows are restored');
    foreach(['closed','amount'] as $key){
        $cancel=$rows['CASE-'.$key];
        expectWebOrder($cancel['cancellationStatusOnly']==='cancelled'&&$cancel['products'][0]===['title'=>'Test'],'Cancelled product identity only');
        expectWebOrder(!array_intersect(['grossCents','cancelCents','returnCents','cancellation','operationalCancellation'],array_keys($cancel)),'No cancellation data');
    }
    expectWebOrder($rows['CASE-partial']['cancellationStatusOnly']==='partial'
        &&$rows['CASE-partial']['products']===[['title'=>'Test','quantity'=>1]],'Partial cancellation keeps remaining products');
    expectWebOrder($orders->listing($customer,1,$range+['query'=>'CASE-closed'])['items'][0]['cancellationStatusOnly']==='cancelled','Search retains the marker');
    expectWebOrder($orders->dailyMarketplaceOrders($customer,1,$day)['channels'][0]['orders']===2,'Cancelled rows do not inflate daily orders');
    expectWebOrder($orders->listing($admin,1,$range)['total']===5&&!in_array('cancelled',$page['orderStatuses'],true),'Admin view and client filters unchanged');
    expectWebOrder($orders->listing($admin,2,$scope)['total']===0,'Other store');
    try{$orders->listing($admin,2,$web);throw new RuntimeException('Unexpected access');}catch(HttpError $e){expectWebOrder($e->getCode()===400,'Company scope');}
    expectWebOrder($snapshot===$db->all('SELECT * FROM application_preferences')&&!$db->all('SELECT * FROM delivery_orders'),'No changes');
    echo "Vizyona Web combined orders OK\n";
}finally{
    foreach(['/vizyona-web/source','/backup.key'] as $file)if(is_file($storage.$file))unlink($storage.$file);
    if(is_dir($storage.'/vizyona-web'))rmdir($storage.'/vizyona-web');
    if(is_dir($storage))rmdir($storage);
}

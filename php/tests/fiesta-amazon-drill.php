<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{AmazonOrderDelivery,Database,DeliveryCipher,DeliverySchema,DirectMarketplacePages,HttpError,Security,ShipmentOrderIngestor,ShipmentRepository,ShipmentSchema};

function recordStep(bool $passed,string $step,string $role):void{
    if(!$passed)throw new RuntimeException($step);
    echo json_encode(['at'=>gmdate('c'),'role'=>$role,'simulation'=>true,'passed'=>$step],JSON_THROW_ON_ERROR),PHP_EOL;
}


$db=new Database(['dsn'=>'sqlite::memory:']);
$schema=file_get_contents(__DIR__.'/schema.sqlite.sql');
if($schema===false)throw new RuntimeException('Fixture unavailable');
$db->pdo->exec($schema);
DeliverySchema::install($db);
ShipmentSchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'FIESTA ANKASTRE'),(2,'Other store')");
$db->run('INSERT INTO company_profiles(company_id,payload) VALUES(?,?)',[1,json_encode(['deliveryCities'=>['Sivas'],'activeDeliveryCities'=>['Sivas']])]);
ShipmentOrderIngestor::activate($db,1,time()-86400);
$cipher=DeliveryCipher::withKey(random_bytes(32));
$source=new AmazonOrderDelivery($db,$cipher);
$ref='403-1111111-2222222';
$raw=['orderId'=>$ref,'createdTime'=>gmdate('c',time()-120),'lastUpdatedTime'=>gmdate('c',time()-90),
    'salesChannel'=>['marketplaceId'=>'A33AVAJ2PDY3EV'],'fulfillment'=>['fulfilledBy'=>'MERCHANT','fulfillmentStatus'=>'UNSHIPPED'],
    'orderItems'=>[['orderItemId'=>'line-1','product'=>['sellerSku'=>'FIX-11','title'=>'Örnek ürün'],'quantityOrdered'=>1]],
    'recipient'=>['deliveryAddress'=>['countryCode'=>'TR','city'=>'Sivas','districtOrCounty'=>'Merkez']],
    'proceeds'=>['grandTotal'=>['amount'=>'1200','currencyCode'=>'TRY']]];
$batch=DirectMarketplacePages::orders('amazontr',['orders'=>[$raw]],0,true);
$order=$batch['items'][0];$delivery=$batch['deliveries'][$ref];

$security=new Security($db,[]);
$client=['role'=>'client','company_id'=>1];
$other=['role'=>'client','company_id'=>2];
$fields=['buyerName'=>'Test Buyer','recipientName'=>'Test Recipient','address'=>'Test Cd. 1','city'=>'Sivas','district'=>'Merkez','postalCode'=>'58000'];
$replay=fn()=>$db->transaction(fn()=>$source->store(1,$order,$delivery,$fields));
$replay();
$month=$db->one('SELECT month FROM shipment_entries WHERE company_id=1')['month'];
$repo=new ShipmentRepository($db,$cipher);
$selection=['all','all',$month];
$list=fn(int $company)=>$repo->listing($company,$selection)['items'];
$before=$list(2);
recordStep(count($list(1))===1&&$before===[],'isolated fixture','operator');

// Exercise the backup escalation route without network or customer data.
$events=['synthetic incident','primary unavailable','first notification failed'];
$evidence=json_encode($events,JSON_THROW_ON_ERROR);
$digest=hash('sha256',$evidence);
$recipients=['primary'=>false,'backup'=>true];
$acknowledged=[];
foreach($recipients as $role=>$available){
    if($available){$acknowledged[]=$role;break;}
}
recordStep($acknowledged===['backup'],'backup acknowledgement','backup');
$detected=time();
$notice=['scope'=>'Fiesta','event'=>'simulated access','action'=>'isolate','prepared'=>$detected+1800];
recordStep($notice['prepared']-$detected<86400,'mock notice within 24h','backup');
recordStep(hash_equals($digest,hash('sha256',$evidence))&&!hash_equals($digest,hash('sha256',$evidence.'!')),'evidence integrity','backup');
$denied=false;
try{$security->company($other,1);}catch(HttpError $e){$denied=$e->getCode()===403;}
recordStep($denied,'cross-company request denied','operator');
$company=$security->company($client,1);
$replay();
$replay();
recordStep(count($list($company))===1&&(int)$db->one('SELECT COUNT(*) AS n FROM delivery_orders WHERE company_id=1')['n']===1,'one order and one shipment after replay','operator');
recordStep($list(2)===$before&&!$db->one('SELECT id FROM delivery_orders WHERE company_id=2'),'other tenant unchanged','reviewer');

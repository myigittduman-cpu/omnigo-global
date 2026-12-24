<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,DeliveryCipher,DeliverySchema,ShipmentSchema,IntegrationVault,TrendyolCargo,TrendyolCargoClient,HttpError,DeliveryFulfillment,AccountSettingsSchema};
function check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
function blocked(int $code,callable $fn):void{
    try{$fn();}catch(HttpError $error){check($error->getCode()===$code,$error->getMessage());return;}
    throw new RuntimeException('Expected refusal '.$code);
}
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
DeliverySchema::install($db);ShipmentSchema::install($db);AccountSettingsSchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'Fiesta'),(2,'Vizyona')");
$db->run("INSERT INTO users VALUES(1,'admin@example.invalid','Yönetici','x','admin',NULL)");
$admin=['id'=>1,'role'=>'admin'];
$key=tempnam(sys_get_temp_dir(),'ty-cargo');
if(!$key||file_put_contents($key,random_bytes(32))!==32)throw new RuntimeException('Test key unavailable');
try{
    $vault=new IntegrationVault($db,$key);
    $vault->save(1,['supplierId'=>'123','apiKey'=>'fake','apiSecret'=>'fake','enabled'=>true,'revision'=>'test'],'trendyol');
    $cipher=new DeliveryCipher($key);
    $payload=$cipher->seal(1,'order:Trendyol:1234',['orderNumber'=>'1234','trendyolSourceItems'=>['101'=>['package'=>'999','product'=>['shippingState'=>'pending']]]]);
    $db->run("INSERT INTO delivery_orders(company_id,provider,external_id,city,active,payload,source_hash,updated) VALUES(1,'Trendyol','1234','Ankara',1,?,'hash','t')",[$payload]);
    $source=DeliveryFulfillment::key(['provider'=>'Trendyol','orderNumber'=>'1234'],['lineId'=>'101']);
    $db->run("INSERT INTO shipment_entries(company_id,provider,city,month,payload,source_key,row_status,created,updated) VALUES(1,'Trendyol','Ankara','2026-12',?,?,'','t','t')",[$cipher->seal(1,'shipment:1',[]),$source]);
    $package=['supplierId'=>123,'orderNumber'=>'1234','shipmentPackageId'=>999,'shipmentPackageStatus'=>'Created',
        'lastModifiedDate'=>1700000000000,'cargoProviderName'=>'Aras Kargo','cargoTrackingNumber'=>'00123',
        'lines'=>[['sellerId'=>123,'orderLineItemStatusName'=>'Created','quantity'=>1,'discountDetails'=>[['lineItemId'=>'101']]]]];
    $calls=[];$mode='success';
    $client=new TrendyolCargoClient(function($method,$url,$body)use(&$package,&$calls,&$mode){
        $calls[]=$method;
        $base='https://apigw.trendyol.com/integration/order/sellers/123';
        if($method==='GET'){
            check($url===$base.'/v2/orders?orderNumber=1234&shipmentPackageIds=999&size=50'&&$body===null,'Unexpected GET');
            return ['status'=>200,'body'=>json_encode(['content'=>[$package]],JSON_THROW_ON_ERROR)];
        }
        check($method==='PUT'&&$url===$base.'/shipment-packages/999/cargo-providers'&&$body==='{"cargoProvider":"TEXMP"}','Unexpected mutation');
        if($mode==='success'){$package['cargoProviderName']='Trendyol Express';$package['cargoTrackingNumber']='900123';}
        return ['status'=>$mode==='reject'?400:204];
    });
    $service=new TrendyolCargo($db,$cipher,$vault,$client);
    $input=['orderNumber'=>'1234','packageId'=>'999'];
    $get=fn()=>$service->run($admin,1,$input);
    $post=fn(array $body)=>$service->run($admin,1,$body,true);
    $print=fn()=>$service->run($admin,1,$input+['shipmentId'=>'1'],false,true);
    blocked(403,fn()=>$service->run(['role'=>'client','company_id'=>1],1,$input,true));
    blocked(403,fn()=>$service->run($admin+['demo'=>true],1,$input));
    blocked(403,fn()=>$service->run($admin,2,$input+['confirm'=>true,'cargoProvider'=>'TEXMP','version'=>'x'],true));
    blocked(404,fn()=>$service->run($admin,1,['packageId'=>'888']+$input));
    blocked(404,fn()=>$service->run($admin,1,$input+['shipmentId'=>'2'],false,true));
    check(!$calls,'Invalid scope reached remote');
    $package['supplierId']=321;blocked(409,$get);
    $package['supplierId']=0;
    check($get()['barcode']==='00123','V2 zero header must require a valid seller on every line');
    unset($package['lines'][0]['sellerId']);blocked(409,$get);
    $package['lines'][0]['sellerId']=234;blocked(409,$get);$package['lines'][0]['sellerId']=123;
    $package['shipmentPackageStatus']='Shipped';check(!$get()['choices'],'Closed package offered');$package['shipmentPackageStatus']='Created';
    $preview=$get();
    check(count($preview['choices'])===8&&$print()['barcode']==='00123','Preview mismatch');
    $request=$input+['cargoProvider'=>'TEXMP','confirm'=>true,'version'=>$preview['version']];
    blocked(400,fn()=>$post(['confirm'=>false]+$request));
    blocked(409,fn()=>$post(['cargoProvider'=>'ARASMP']+$request));
    blocked(409,fn()=>$post(['cargoProvider'=>'UNKNOWN']+$request));
    $package['lastModifiedDate']++;blocked(409,fn()=>$post($request));$package['lastModifiedDate']--;
    check(!in_array('PUT',$calls,true),'Invalid write');
    foreach(['reject','pending','success'] as $scenario){
        $mode=$scenario;
        $db->run("UPDATE application_preferences SET updated=updated-301 WHERE preference_key LIKE 'tycargo:%'");
        $request['version']=$get()['version'];$calls=[];
        if($mode==='reject'){
            blocked(422,fn()=>$post($request));
            check(!$get()['pending'],'Rejection blocked label indefinitely');
            continue;
        }
        $result=$post($request);
        check($calls===['GET','PUT','GET'],'Missing package verification or duplicate write');
        check($result['confirmed']===($mode==='success'),'Missing confirmation');
        blocked(429,fn()=>$post($request));
        check($print()['barcode']===($mode==='pending'?null:'900123'),'Stale barcode leaked');
    }
    echo "Trendyol cargo ownership, scope, states, stale requests, throttle, labels and readback OK\n";
}finally{unlink($key);}

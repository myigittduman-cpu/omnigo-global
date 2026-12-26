<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,DeliveryCipher,DeliverySchema,AccountSettingsSchema,MarketplaceCases,ReturnRequestMapper,ReturnRequestSnapshot,HttpError};
function checkCase(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
function caseError(callable $action,int $code):void{
    try{$action();throw new RuntimeException('Expected denial');}catch(HttpError $e){checkCase($e->getCode()===$code,'Wrong case error '.$e->getCode());}
}
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
DeliverySchema::install($db);
AccountSettingsSchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'First'),(2,'Second')");
$cipher=DeliveryCipher::withKey(random_bytes(32));
$first=new MarketplaceCases($db,1,$cipher);
$second=new MarketplaceCases($db,2,$cipher);
$admin=['role'=>'admin','name'=>'Operator'];
$record=['kind'=>'support','provider'=>'n11','date'=>'2026-02-10','note'=>'Internal case','subject'=>'Shipment','ticket'=>'00123','status'=>'open','version'=>0];
$saved=$first->save($admin,$record,false);
caseError(fn()=>$first->save($admin,$record,false),409);
caseError(fn()=>$first->save($admin,[...$record,'ticket'=>'4','date'=>'2026-02-30'],false),400);
$reply=[...$saved,'status'=>'waiting','event'=>'response','note'=>'Reviewed'];
$updated=$first->save($admin,$reply,true);
checkCase(count($updated['history'])===2&&$updated['status']==='waiting','History');
caseError(fn()=>$first->save($admin,$reply,true),409);
caseError(fn()=>$second->save($admin,$reply,true),409);
checkCase($second->listing($admin)['items']===[],'Isolation');
$claim=ReturnRequestMapper::n11(['claimReturnId'=>'a','orderNumber'=>'0003','productId'=>'99','status'=>'REQUESTED','requestDate'=>'18/10/2026','quantity'=>1,'amountCents'=>1100]);
$state=[];
ReturnRequestSnapshot::publish($state,[$claim],gmdate('c',time()-86400),gmdate('c'));
$db->run('INSERT INTO records(company_id,kind,payload,updated) VALUES(?,?,?,?)',[1,'sync_n11',json_encode($state),gmdate('c')]);
$rows=$first->listing($admin)['items'];
checkCase(count($rows)===2,'Imported and tracked');
$item=array_values(array_filter($rows,fn($item)=>$item['kind']==='return'))[0];
$fields=[...$item,'damage'=>'Broken','report'=>'ABC','claim'=>'Case','outcome'=>'Waiting','note'=>'New'];
caseError(fn()=>$second->save($admin,$fields,false),404);
$first->save($admin,$fields,false);
$rows=$first->listing($admin)['items'];
checkCase(count($rows)===2&&in_array('Broken',array_column($rows,'damage'),true),'Imported case identity');
checkCase(!str_contains(json_encode($db->all('SELECT preference_value FROM application_preferences')),'Internal case'),'Encrypted');
caseError(fn()=>$first->listing(['role'=>'client','company_id'=>2]),403);
$client=['role'=>'client','company_id'=>1,'id'=>3];
$visible=$first->listing($client);
checkCase(count($visible['items'])===1&&$visible['items'][0]['kind']==='support','Restricted lifecycle');
caseError(fn()=>$first->save($client,$fields,false),400);
checkCase($visible['reply']&&$visible['status']&&!$visible['allowWaiting'],'Store editor');
$closed=$first->save($client,[...$updated,'status'=>'closed','note'=>'Closed'],true);
checkCase($closed['status']==='closed','Client closes tracking');
caseError(fn()=>$first->save($client,[...$closed,'status'=>'waiting','note'=>'Wait'],true),403);
caseError(fn()=>$second->save($client,[...$closed,'status'=>'open','note'=>'Foreign'],true),403);
$opened=$first->save($client,[...$closed,'status'=>'open','note'=>'Open'],true);
checkCase($opened['status']==='open'&&count($opened['history'])===4,'Reopen with history');
checkCase($first->listing($client)['items'][0]['status']==='open','Saved status');
$tracked=array_values(array_filter($rows,fn($row)=>$row['kind']==='return'))[0];
$first->save($admin,[...$tracked,'status'=>'closed','note'=>'Done'],true);
$after=array_values(array_filter($first->listing($admin)['items'],fn($row)=>$row['kind']==='return'))[0];
checkCase($after['status']==='closed'&&$after['damage']==='Broken'&&$after['sourceStatus']===$tracked['sourceStatus'],'Imported status and damage');
echo "Marketplace cases OK\n";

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
$image=imagecreatetruecolor(8,8);
$files=[];
foreach(['png','jpeg','webp'] as $format){
    $encode='image'.$format;
    if(!function_exists($encode))continue;
    ob_start();
    $encode($image);
    $files[]=['name'=>'Görsel.'.$format,'data'=>base64_encode(ob_get_clean())];
}
if(class_exists(finfo::class)){
    $pdf="%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n";
    $xref=strlen($pdf);
    $pdf.="xref\n0 2\n0000000000 65535 f \n0000000009 00000 n \ntrailer\n<< /Root 1 0 R /Size 2 >>\nstartxref\n$xref\n%%EOF\n";
    $files[]=['name'=>'Talep.pdf','data'=>base64_encode($pdf)];
    caseError(fn()=>$first->save($admin,[...$record,'attachments'=>[['name'=>'bad.pdf','data'=>base64_encode('%PDF-bad')]]],false),415);
}
$upload=[...$record,'ticket'=>'file-case','attachments'=>$files];
$withFiles=$first->save($admin,$upload,false);
checkCase(count($withFiles['attachments'])===count($files),'Attachment count');
foreach($withFiles['attachments'] as $i=>$meta){
    checkCase(array_keys($meta)===['id','name','type','size'],'Metadata only');
    $query=['kind'=>'support','ref'=>$withFiles['ref'],'id'=>$meta['id']];
    $file=$first->file($client,$query);
    checkCase(base64_encode($file['bytes'])===$files[$i]['data']&&strlen($file['bytes'])===$meta['size'],'File integrity');
    caseError(fn()=>$first->file($admin,[...$query,'ref'=>$saved['ref']]),404);
    caseError(fn()=>$second->file($admin,$query),404);
    caseError(fn()=>$second->file($client,$query),403);
    caseError(fn()=>$first->file($client,[...$query,'kind'=>'return']),400);
}
$append=[...$withFiles,'note'=>'File reply','attachments'=>[$files[0]]];
$more=$first->save($client,$append,true);
checkCase(count($more['attachments'])===count($files)+1&&count($more['history'][1]['attachmentIds'])===1,'Reply appends');
caseError(fn()=>$first->save($client,$append,true),409);
caseError(fn()=>$first->save($admin,[...$upload,'attachments'=>array_fill(0,6,$files[0])],false),413);
caseError(fn()=>$first->save($admin,[...$upload,'attachments'=>[['name'=>'a.png','data'=>base64_encode('not an image')]]],false),415);
caseError(fn()=>$first->save($admin,[...$upload,'attachments'=>[['name'=>'../X.png','data'=>$files[0]['data']]]],false),400);
checkCase(!str_contains(json_encode($first->listing($admin),JSON_UNESCAPED_SLASHES),$files[0]['data']),'No bytes listed');
$payloads=$db->all("SELECT preference_value FROM application_preferences WHERE preference_key LIKE 'mcf:%'");
checkCase(count($payloads)===count($files)+1&&!str_contains(json_encode($payloads,JSON_UNESCAPED_SLASHES),$files[0]['data']),'Encrypted, no orphans');
$target=$more['attachments'][0];
$remove=['kind'=>'support','ref'=>$more['ref'],'version'=>$more['version'],'deleteAttachment'=>$target['id']];
$get=['kind'=>'support','ref'=>$more['ref'],'id'=>$target['id']];
caseError(fn()=>$second->save($client,$remove,true),403);
caseError(fn()=>$first->save($client,[...$remove,'kind'=>'return'],true),400);
caseError(fn()=>$first->save($admin,[...$remove,'version'=>0],false),400);
caseError(fn()=>$first->save($client,[...$remove,'status'=>'closed'],true),400);
caseError(fn()=>$first->save($client,[...$remove,'ref'=>$opened['ref'],'version'=>$opened['version']],true),404);
caseError(fn()=>$first->save($client,[...$remove,'version'=>1],true),409);
$db->run("CREATE TRIGGER case_rollback BEFORE UPDATE ON application_preferences BEGIN SELECT RAISE(IGNORE); END");
caseError(fn()=>$first->save($client,$remove,true),409);
$db->run('DROP TRIGGER case_rollback');
checkCase($first->file($client,$get)['bytes']===base64_decode($files[0]['data']),'Rollback restored file');
$result=$first->save($client,$remove,true);
checkCase($result['attachments']===array_slice($more['attachments'],1)&&$result['version']===$more['version']+1,'Only selected file removed');
checkCase($result['status']===$more['status']&&$result['subject']===$more['subject']&&str_contains($result['history'][2]['note'],$target['name']),'Preserved case and audited removal');
checkCase(!$db->one('SELECT version FROM application_preferences WHERE preference_key=?',['mcf:1:'.$target['id']]),'File payload removed');
caseError(fn()=>$first->file($admin,$get),404);
caseError(fn()=>$first->save($client,$remove,true),409);
caseError(fn()=>$first->save($admin,[...$remove,'version'=>$result['version']],true),404);
echo "Marketplace cases OK\n";

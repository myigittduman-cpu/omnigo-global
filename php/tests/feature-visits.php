<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{AccountSettingsRoutes,AccountSettingsSchema,Database,FeatureVisits,HttpError,Security};

function verify(bool $ok,string $message):void
{
    if(!$ok)throw new RuntimeException($message);
}
function rejected(int $code,callable $operation):void
{
    try{$operation();}catch(HttpError $error){
        verify($error->getCode()===$code,'Unexpected error status');
        return;
    }
    throw new RuntimeException('Invalid visit accepted');
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
AccountSettingsSchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'First'),(2,'Second')");
$config=['origin'=>'http://localhost'];
$security=new Security($db,$config);
$store=new FeatureVisits($db,$security);
$client=['id'=>42,'role'=>'client','company_id'=>1];
$other=['id'=>43,'role'=>'client','company_id'=>1];
$admin=['id'=>7,'role'=>'admin'];
$read=static fn(array $user,int $company)=>$store->request($user,'GET',['company'=>(string)$company])['seen'];
$write=static fn(array $user,int $company,mixed $feature)=>$store->request($user,'POST',compact('company','feature'))['seen'];

verify($read($client,1)===[],'Initially unseen');
verify($write($client,1,'set-analysis')===['set-analysis'],'First visit');
verify($write($client,1,'set-analysis')===['set-analysis'],'Idempotent visit');
verify($write($client,1,'support-cases')===['set-analysis','support-cases'],'Append without loss');
verify($read($other,1)===[]&&$read($admin,1)===[],'Account separation');
verify($write($admin,2,'cargo-label')===['cargo-label']&&$read($admin,1)===[],'Admin store separation');
verify((new FeatureVisits($db,$security))->request($client,'GET',['company'=>'1'])['seen']===['set-analysis','support-cases'],'Persistent visits');
rejected(403,fn()=>$read($client,2));
rejected(403,fn()=>$write($client,2,'foreign'));
rejected(403,fn()=>$read([...$client,'websiteOnly'=>true],1));
rejected(404,fn()=>$write($admin,3,'absent'));
rejected(422,fn()=>$store->request($client,'POST',['company'=>1,'feature'=>'orders','userId'=>43]));
foreach([null,1,[],true,'','a--c','unsafe value',"x\n",str_repeat('a',49)] as $bad)rejected(422,fn()=>$write($client,1,$bad));
foreach([true,[],null,'0',1.2] as $bad)rejected(400,fn()=>$store->request($client,'GET',['company'=>$bad]));
$routes=new AccountSettingsRoutes($db,$config);
$_GET=['company'=>'2'];
rejected(403,fn()=>$routes->handle('/api/feature-visits','GET',$client));
rejected(405,fn()=>$routes->handle('/api/feature-visits','DELETE',$admin));
for($i=1;$i<=128;$i++)$write($other,1,'demo-'.$i);
rejected(409,fn()=>$write($other,1,'excess'));
verify(count($write($other,1,'demo-1'))===128&&$read($client,1)===['set-analysis','support-cases'],'Limit and isolation');
echo "Feature visits OK\n";

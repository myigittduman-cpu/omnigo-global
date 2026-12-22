<?php
declare(strict_types=1);

require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{AccountSettingsSchema,Database,DeliveryCipher,IntegrationVault,MarketplaceProviderWrites,StockGatewayReceipt};

function requireIdefixResult(bool $ok,string $message):void
{
    if(!$ok)throw new RuntimeException($message);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$schema=file_get_contents(__DIR__.'/schema.sqlite.sql');
if($schema===false)throw new RuntimeException('Fixture schema missing.');
$db->pdo->exec($schema);
AccountSettingsSchema::install($db);
$db->run("INSERT INTO companies VALUES(7,'FIESTA ANKASTRE'),(8,'OTHER')");
$db->run("INSERT INTO users VALUES(1,'owner@example.test','Owner','x','admin',NULL),
    (2,'customer@example.test','Customer','x','client',7)");
$path=tempnam(sys_get_temp_dir(),'idefix-test-');
if($path===false)throw new RuntimeException('Could not isolate fixture keys.');
try{
    if(file_put_contents($path,random_bytes(32))!==32)throw new RuntimeException('Could not initialize fixture keys.');
    $vault=new IntegrationVault($db,$path);
    $cipher=new DeliveryCipher($path);
    $config=['vendorId'=>'5678','apiKey'=>'fixture','apiSecret'=>'fixture','enabled'=>true,'environment'=>'prod'];
    $vault->save(7,$config,'idefix');
    $vault->save(8,$config,'idefix');
    $reader=new ReflectionMethod(MarketplaceProviderWrites::class,'readIdefixApproval');
    $check=static fn(int $company=7):bool=>$reader->invoke(null,$db,$company,$path);
    $approval=['companyId'=>7,'actorId'=>1,'connectionVersion'=>1,'approved'=>true,'stageVerified'=>true,
        'scope'=>'inventory-upload','integrator'=>'omnigo_dev','clientFingerprint'=>hash('sha256','fixture'),'verifiedAt'=>time(),
        'platform'=>['parallelApproved'=>true,'reference'=>'TEST-ONLY','vendorId'=>'5678'],
        'stage'=>['environment'=>'stage','vendorId'=>'1234','receipt'=>StockGatewayReceipt::make('test-1','1234','SKU1',3),
            'result'=>['batchRequestId'=>'test-1','status'=>'COMPLETED','items'=>[['barcode'=>'SKU1','status'=>'completed']]]]];
    $store=static function(array $data,int $company=7)use($db,$cipher):void{
        $key='idefix-write-access:'.$company;
        $db->run('INSERT OR REPLACE INTO application_preferences VALUES(?,?,1,?)',[$key,$cipher->seal($company,$key.':1',$data),time()]);
    };
    requireIdefixResult(!$check(),'An active connection is not an approval.');
    $db->run("INSERT INTO application_preferences VALUES('idefix-write-access:7',?,1,1)",[json_encode($approval,JSON_THROW_ON_ERROR)]);
    requireIdefixResult(!$check(),'Plain flags and plaintext evidence must not grant access.');
    $store($approval);
    $changes=$db->one('SELECT total_changes() AS n');
    requireIdefixResult($check()&&$db->one('SELECT total_changes() AS n')===$changes,'A valid decision is read without writing.');
    $store(array_replace($approval,['companyId'=>8]),8);
    requireIdefixResult(!$check(8),'Other tenants cannot use the fallback.');
    foreach([['approved'=>false],['revoked'=>true],['cancelledAt'=>time()],['stageVerified'=>false],['actorId'=>2],
        ['connectionVersion'=>2],['companyId'=>8],['scope'=>'listing'],['clientFingerprint'=>'wrong'],
        ['platform'=>['parallelApproved'=>false]],['platform'=>['vendorId'=>'9876']],['platform'=>['reference'=>'']],
        ['stage'=>['result'=>['items'=>[['barcode'=>'SKU2']]]]],['stage'=>['result'=>['batchRequestId'=>'other']]],
        ['stage'=>['result'=>['items'=>[['failureReasons'=>['rejected']]]]]],['stage'=>['environment'=>'prod']]] as $change){
        $store(array_replace_recursive($approval,$change));
        requireIdefixResult(!$check(),'Unverified, withdrawn or mismatched access must remain blocked.');
    }
    $store($approval);
    $legacy=['approved'=>true,'stageVerified'=>true,'connectionVersion'=>1];
    $db->run("INSERT INTO records(company_id,kind,payload,version,updated) VALUES(7,'idefix_write_access','{}',1,?)",[gmdate('c')]);
    foreach(['broken','{}',json_encode(['approved'=>false]+$legacy),json_encode(['status'=>'revoked']+$legacy),
        json_encode(['connectionVersion'=>2]+$legacy)] as $decision){
        $db->run("UPDATE records SET payload=? WHERE company_id=7 AND kind='idefix_write_access'",[$decision]);
        requireIdefixResult(!$check(),'A legacy record always takes precedence over a valid preference.');
    }
    $db->run("UPDATE records SET payload=? WHERE company_id=7 AND kind='idefix_write_access'",[json_encode($legacy)]);
    requireIdefixResult(MarketplaceProviderWrites::idefixApproved($db,7),'Existing approval remains valid.');
    $db->run("INSERT INTO records(company_id,kind,payload,version,updated) VALUES(7,'idefix_write_access','{}',1,?)",[gmdate('c')]);
    requireIdefixResult(!$check(),'Conflicting old decisions cannot be bypassed.');
    $db->run("DELETE FROM records WHERE company_id=7 AND kind='idefix_write_access'");
    $vault->save(7,$config,'idefix');
    requireIdefixResult(!$check(),'A new connection version must invalidate the preference.');
    $single=array_replace($approval,['platform'=>['vendorId'=>'3168','writer'=>'omnigo_only'],'connectionVersion'=>3]);
    $vault->save(7,['vendorId'=>'3168']+$config,'idefix');
    $store($single);
    requireIdefixResult($check(),'A verified sole writer needs no parallel integration approval.');
    foreach([['stageVerified'=>false],['stage'=>['result'=>['status'=>'FAILED']]],['platform'=>['writer'=>'unknown']],
        ['platform'=>['parallelApproved'=>true]],['platform'=>['revoked'=>true]],['actorId'=>2],['companyId'=>8],
        ['connectionVersion'=>2],['clientFingerprint'=>'wrong'],['approved'=>false]] as $change){
        $store(array_replace_recursive($single,$change));
        requireIdefixResult(!$check(),'Single writer access requires valid evidence and a matching account.');
    }
    $vault->save(7,$config,'idefix');
    $store(array_replace_recursive($single,['connectionVersion'=>4,'platform'=>['vendorId'=>'5678']]));
    requireIdefixResult(!$check(),'The sole writer decision is specific to Fiesta vendor 3168.');
    echo "Idefix write evidence OK\n";
}finally{
    if(is_file($path))unlink($path);
}

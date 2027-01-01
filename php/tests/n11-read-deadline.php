<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{Database,DeliveryCipher,DeliveryRepository,FinancialRefreshBatch,FrequentOrderAdapter,
    IntegrationVault,N11Credentials,N11HttpFailure,N11ProbeAdapter,N11ReadClient,N11ReturnClient,
    N11SyncAdapter,ProviderRequestDeferred,RecentOrderReader,SyncFailure,SyncQueue};

function verifyDeadline(bool $ok,string $message): void
{
    if(!$ok)throw new RuntimeException($message);
}

function expectDeferral(callable $read): void
{
    $now=time();
    try{$read();}
    catch(ProviderRequestDeferred $deferred){
        verifyDeadline($deferred->retryAt>$now,'The deferred read must be rescheduled.');
        return;
    }
    throw new RuntimeException('The expired read was reported as complete.');
}

$config=['enabled'=>true,'revision'=>'test','apiKey'=>bin2hex(random_bytes(8)),'apiSecret'=>bin2hex(random_bytes(8))];
$credentials=N11Credentials::fromArray($config);
$calls=0;
$transport=static function()use(&$calls):array{
    ++$calls;
    return ['status'=>429,'retryAfter'=>480];
};
$orders=new N11ReadClient($transport);
$claims=new N11ReturnClient($transport);
expectDeferral(fn()=>$orders->packages($credentials,1000,2000,0,time()));
expectDeferral(fn()=>$claims->claims($credentials,'2027-01-01','2027-01-02',0,time()-1));
foreach([
    fn()=>$orders->packages($credentials,1000,1000,0,time()),
    fn()=>$orders->packages($credentials,1000,2000,1001,time()),
    fn()=>$claims->claims($credentials,'2027-01-02','2027-01-01',0,time()),
] as $invalid){
    try{$invalid();throw new RuntimeException('Invalid input was accepted.');}
    catch(SyncFailure $e){verifyDeadline($e->httpStatus===422,'Validation must take precedence over expiry.');}
}
verifyDeadline($calls===0,'A locally deferred read must not contact the provider.');
foreach([
    fn()=>$orders->packages($credentials,1000,2000,0,time()+20),
    fn()=>$claims->claims($credentials,'2027-01-01','2027-01-02',0,time()+20),
] as $limited){
    try{$limited();throw new RuntimeException('Rate limit was ignored.');}
    catch(N11HttpFailure $e){verifyDeadline($e->httpStatus===429&&$e->retryAfter===480,'Preserve HTTP Retry-After.');}
}

$path=tempnam(sys_get_temp_dir(),'n11-deadline-');
if($path===false)throw new RuntimeException('Cannot create the test key.');
try{
    if(file_put_contents($path,random_bytes(32))!==32)throw new RuntimeException('Cannot write the test key.');
    $db=new Database(['dsn'=>'sqlite::memory:']);
    $schema=file_get_contents(__DIR__.'/schema.sqlite.sql');
    if($schema===false)throw new RuntimeException('Missing test schema.');
    $db->pdo->exec($schema);
    $db->run("INSERT INTO companies VALUES(1,'Test')");
    $vault=new IntegrationVault($db,$path);
    $vault->save(1,$config,'n11');
    $now=time();
    $from=gmdate('c',$now-3600);
    $through=gmdate('c',$now);
    $scan=['from'=>$from,'through'=>$through,'revision'=>'test','type'=>'orders','cursor'=>($now-3600)*1000,'page'=>1];
    $initial=['scan'=>$scan,'lastSuccessAt'=>$from,'failure'=>['code'=>'N11-READ-503'],
        'recentOrders'=>['revision'=>'test','watermark'=>$now-3600,'scan'=>['from'=>$now-3600,'through'=>$now,'page'=>0]]];
    $db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(1,'sync_n11',?,?)",[json_encode($initial,JSON_THROW_ON_ERROR),$from]);
    $db->run("INSERT INTO jobs(company_id,provider,next_run,attempts,error) VALUES(1,'n11',?,1,'prior failure')",[$now]);
    $record=static fn():array=>$db->one("SELECT payload,version FROM records WHERE kind='sync_n11'");
    $state=static fn():array=>json_decode($record()['payload'],true,64,JSON_THROW_ON_ERROR);
    $job=static fn():array=>$db->one("SELECT * FROM jobs WHERE provider='n11'");
    $before=$record();
    $history=new N11SyncAdapter($db,$vault,$orders,$claims);
    expectDeferral(fn()=>$history->syncReadOnly(1,time()-1));
    expectDeferral(fn()=>(new N11ProbeAdapter($db,$vault,$orders))->syncReadOnly(1,time()-1));
    verifyDeadline($record()===$before&&$calls===2,'A deferral cannot replace an earlier failure or advance the history cursor.');

    $requests=[];
    $recent=new RecentOrderReader(n11:new N11ReadClient(static function(string $url)use(&$requests):array{
        parse_str(parse_url($url,PHP_URL_QUERY),$request);
        $requests[]=$request;
        return ['status'=>200,'body'=>'{"page":0,"totalPages":0,"content":[]}'];
    }));
    $historyRead=new N11ReadClient(static function(string $url)use(&$requests):array{
        parse_str(parse_url($url,PHP_URL_QUERY),$request);
        $requests[]=$request;
        throw new ProviderRequestDeferred(time()+1);
    });
    $batch=new FinancialRefreshBatch($db,'n11',new N11SyncAdapter($db,$vault,$historyRead,$claims));
    $adapter=new FrequentOrderAdapter($db,$vault,'n11',new DeliveryRepository($db,new DeliveryCipher($path)),$batch,$recent);
    $alerts=0;
    $queue=new SyncQueue($db,['n11'=>$adapter],static function()use(&$alerts):void{++$alerts;});
    verifyDeadline($queue->runOne($now,['n11'],$now-1),'The pending job was not claimed.');
    $deferred=$job();
    verifyDeadline(!$requests&&$record()===$before&&$alerts===0,'No request, success, failure or alert on local expiry.');
    verifyDeadline($deferred['state']==='pending'&&$deferred['attempts']===1&&$deferred['error']==='prior failure'
        &&$deferred['lease_until']===null&&$deferred['lease_token']===null&&$deferred['next_run']>$now,'The previous queue state must survive.');
    verifyDeadline($queue->runOne($deferred['next_run'],['n11'],time()+30),'The next worker must resume the read.');
    $saved=$state();
    verifyDeadline(array_column($requests,'page')===['0','1']&&(int)$requests[0]['startDate']===$scan['cursor']
        &&(int)$requests[0]['endDate']===$now*1000,'Resume the exact recent window and history page.');
    verifyDeadline($saved['recentOrders']['watermark']===$now&&!isset($saved['recentOrders']['scan'])
        &&$saved['scan']===$scan&&$saved['failure']===$initial['failure']&&$saved['lastSuccessAt']===$from,
        'Only the completed recent read may advance.');
    verifyDeadline(!isset($saved['recentOrders']['historyBackoff'])&&$job()['next_run']===$saved['recentOrders']['nextRequestAt']
        &&$job()['attempts']===1&&$alerts===0,'No history outage or early retry after a committed recent read.');
    verifyDeadline(!$db->one("SELECT id FROM records WHERE kind IN ('sales','stage_n11')"),'Do not publish an incomplete snapshot.');
    echo "n11 süre sınırı, yeniden planlama, sayfa devamı ve gerçek hata koruması geçti.\n";
}finally{
    if(!unlink($path))throw new RuntimeException('Cannot remove the test key.');
}

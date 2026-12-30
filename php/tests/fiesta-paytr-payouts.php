<?php
declare(strict_types=1);
use Omnigo\{FiestaPaytrPayouts as Reports,FiestaWebOrders,DeliveryCipher};
require dirname(__DIR__).'/bootstrap.php';
function ensurePayout(bool $passed,string $message):void{if(!$passed)throw new RuntimeException($message);}
$paid=['date_paid'=>'2026-12-29','currency'=>'TL','sales'=>'120.00','return'=>1.02,'net'=>118.98,'merchant_iban'=>'PRIVATE'];
$sample=['status'=>'success','paid_list'=>[$paid],'future_payments'=>[
    'net_amounts'=>['2026-12-31'=>['TL'=>10.15,'USD'=>3],'2027-01-01'=>['TL'=>-4.11]],
    'sale_amounts'=>['2026-12-31'=>['TL'=>10.15,'USD'=>3]],'return_amounts'=>['2027-01-01'=>['TL'=>4.11]]]];
$rows=Reports::normalize($sample);
ensurePayout(array_column($rows,'netCents')===[11898,1015,300,-411],'Amount conversion');
ensurePayout($rows[1]['currency']==='TRY'&&$rows[2]['currency']==='USD','Currency isolation');
ensurePayout(!str_contains(json_encode($rows,JSON_THROW_ON_ERROR),'PRIVATE'),'No IBAN');
ensurePayout(Reports::normalize(['status'=>'failed'])===[],'Empty period');
foreach([['status'=>'error'],['status'=>'success'],['status'=>'success','paid_list'=>[['net'=>0]]],
    ['status'=>'success','paid_list'=>[['date_paid'=>'2026-02-30']+$paid]],['status'=>'success','paid_list'=>[['net'=>'1.111']+$paid]]] as $bad){
    try{Reports::normalize($bad);throw new RuntimeException('Malformed data accepted');}catch(UnexpectedValueException){}
}
$dir=sys_get_temp_dir().'/fiesta-statement-'.bin2hex(random_bytes(10));
if(!mkdir($dir,0700))throw new RuntimeException('Temp storage');
try{
    $cipher=DeliveryCipher::withKey(random_bytes(32));
    $file=$dir.'/website-paytr-'.FiestaWebOrders::PROJECT.'.enc';
    $cfg=['directVerified'=>true,'merchantId'=>random_int(100,999),'merchantKey'=>bin2hex(random_bytes(8)),'merchantSalt'=>bin2hex(random_bytes(8))];
    $write=static function(array $value)use($file,$cipher):void{
        if(!file_put_contents($file,$cipher->seal(4,'website-paytr:'.FiestaWebOrders::PROJECT,$value)))throw new RuntimeException('Fixture');
    };
    $calls=0;$error=false;
    $reports=new Reports($dir,$cipher,static function(string $a,string $b)use(&$calls,&$error,$sample):array{
        ++$calls;if($error)throw new RuntimeException('Simulated outage');
        return $sample;
    });
    ensurePayout($reports->scheduleHealth(time())===['state'=>'unavailable']&&$calls===0,'No credentials, no transport');
    $write($cfg);
    $dec=fn(bool $force=false)=>$reports->period('2026-12-20','2026-12-31',$force);
    $result=$dec();
    ensurePayout($result['state']==='ready'&&count($result['rows'])===3,'Month filter');
    ensurePayout($result===$dec()&&$calls===1,'Cached read');
    ensurePayout($dec(true)['rows']===$result['rows']&&$calls===2,'Idempotent refresh');
    ensurePayout(count($reports->period('2026-12-30','2027-01-01')['rows'])===3,'Cross-month range');
    ensurePayout(count($reports->period('2026-12-01','2026-12-09')['rows'])===0,'Empty week');
    $error=true;$stale=$dec(true);
    ensurePayout($stale['state']==='stale'&&$stale['rows']===$result['rows'],'Stale snapshot');
    $cfg['merchantId']++;$write($cfg);
    ensurePayout($dec()['state']==='unavailable','Prevent cross-merchant reuse');

    // The health endpoint must never trigger transport, write files or reveal payment amounts.
    $now=(new DateTimeImmutable('2026-12-30T21:01:00Z'))->getTimestamp(); // Dec 31 in Istanbul.
    $before=$calls;
    $write(['directVerified'=>false]+$cfg);
    ensurePayout($reports->scheduleHealth($now)===['state'=>'unavailable'],'Unverified merchant');
    $write($cfg);
    $store=static function(string $month,int $at,array $records)use($dir,$cipher,$cfg):void{
        $key='fiesta-paytr-report-'.FiestaWebOrders::PROJECT.'-'.$month;
        $body=$cipher->seal(4,$key.':'.$cfg['merchantId'],['state'=>'ready','checkedAt'=>$at,'rows'=>$records]);
        if(file_put_contents($dir.'/'.$key.'.enc',$body)!==strlen($body))throw new RuntimeException('Cannot write fixture');
    };
    $local=static fn(string $day,int $net,string $kind='scheduled')=>[
        'date'=>$day,'netCents'=>$net,'kind'=>$kind,'currency'=>'TRY','private'=>'PRIVATE',
    ];
    $prior=[$local('2026-12-30',900),$local('2026-12-31',0),$local('2026-12-31',1300,'settled')];
    $next=[$local('2027-01-01',-100)];
    $store('2026-12',$now-5,$prior);
    $store('2027-01',$now-60,$next);
    $summary=['checkedAt'=>$now-60,'count'=>0,'until'=>'2027-01-31'];
    ensurePayout($reports->scheduleHealth($now)===['state'=>'no_records']+$summary,'Exclude settled, past, nonpositive rows');
    $store('2026-12',$now-5,[...$prior,$local('2026-12-31',140015)]);
    $store('2027-01',$now-60,[...$next,$local('2027-01-31',123401)]);
    $files=static function()use($dir):array{
        $result=[];
        foreach(glob($dir.'/*')?:[] as $path)$result[$path]=hash_file('sha256',$path);
        return $result;
    };
    $saved=$files();
    $summary['count']=2;
    ensurePayout($reports->scheduleHealth($now)===['state'=>'ready']+$summary,'Today through next month, oldest reading and no private fields');
    ensurePayout($reports->scheduleHealth($now+1740)===['state'=>'stale']+$summary,'Older month expires exactly at TTL');
    ensurePayout($saved===$files(),'Health check modified local storage');
    $store('2027-01',$now+61,$next);
    ensurePayout($reports->scheduleHealth($now)===['state'=>'unavailable'],'Future reading');
    foreach([$local('2026-12-31',10),$local('2027-01-30',10,'unknown'),['netCents'=>'10']+$next[0],['currency'=>'']+$next[0]] as $malformed){
        $store('2027-01',$now,[$malformed]);
        ensurePayout($reports->scheduleHealth($now)===['state'=>'unavailable'],'Invalid monthly statement');
    }
    $store('2027-01',$now,$next);
    $write(['merchantId'=>$cfg['merchantId']+1]+$cfg);
    try{
        $different=$reports->scheduleHealth($now);
    }catch(RuntimeException){
        // The outer health service masks authentication failures.
        $different=['state'=>'unavailable'];
    }
    ensurePayout($different===['state'=>'unavailable'],'Merchant-bound statements');
    $write($cfg);
    ensurePayout($reports->scheduleHealth((new DateTimeImmutable('2027-01-01T00:00:00+03:00'))->getTimestamp())===['state'=>'unavailable'],'Missing second month');
    ensurePayout($calls===$before,'Schedule inspection must not contact PayTR');
    echo "Fiesta PayTR payout tests passed\n";
}finally{
    foreach(glob($dir.'/*')?:[] as $path)if(is_file($path))unlink($path);
    rmdir($dir);
}

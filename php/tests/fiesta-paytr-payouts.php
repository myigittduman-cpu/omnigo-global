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
    $write($cfg);
    $calls=0;$error=false;
    $reports=new Reports($dir,$cipher,static function(string $a,string $b)use(&$calls,&$error,$sample):array{
        ++$calls;if($error)throw new RuntimeException('Simulated outage');
        return $sample;
    });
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
    echo "Fiesta PayTR payout tests passed\n";
}finally{
    foreach(glob($dir.'/*')?:[] as $path)if(is_file($path))unlink($path);
    rmdir($dir);
}

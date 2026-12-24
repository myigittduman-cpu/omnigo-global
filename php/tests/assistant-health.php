<?php
declare(strict_types=1);

use Omnigo\AssistantHealth;

require dirname(__DIR__).'/bootstrap.php';

function verifyHealth(bool $ok,string $message):void {
    if (!$ok) throw new RuntimeException($message);
}

verifyHealth(AssistantHealth::answer(['id'=>3,'role'=>'client','company_id'=>1],1,false)==='', 'Customer access');
verifyHealth(AssistantHealth::answer(['id'=>1,'role'=>'admin','company_id'=>2],1,true)==='', 'Out of scope');
$read = new ReflectionMethod(AssistantHealth::class, 'report');
$dir = sys_get_temp_dir().'/health-'.bin2hex(random_bytes(10));
if (!mkdir($dir,0700)) throw new RuntimeException('Temp directory');
$now = strtotime('2026-02-19T00:12:00+03:00');
$slot = static fn(int $at):string => $dir.'/slot-'.(intdiv($at,300)%2016).'.json';
$ready = array_fill_keys(['orders','catalog','requests','questions','payouts'],['status'=>'ready']);
$data = ['complete'=>true, 'capturedAt'=>gmdate('c',$now), 'stores'=>[
    1=>['channels'=>['pazarama'=>['mer2'=>true,'payouts'=>['status'=>'error'],'orders'=>['status'=>'delayed']]+$ready],
        'queueErrors'=>[['provider'=>'pazarama','state'=>'pending','attempts'=>2,'mer2'=>true,'error'=>'private']]],
    2=>['channels'=>['trendyol'=>$ready],'queueErrors'=>[]],
]];
$write = static function(string $path,array $snapshot):void {
    if (!file_put_contents($path,json_encode($snapshot,JSON_THROW_ON_ERROR))) throw new RuntimeException('Write failed');
};
try {
    $write($dir.'/latest.json',$data);
    $write($slot($now),$data);
    $write($slot($now-300),['capturedAt'=>gmdate('c',$now-300),'complete'=>false]+$data);
    $write($slot($now-600),['capturedAt'=>gmdate('c',$now-600-604800)]+$data);
    $result=$read->invoke(null,$dir,1,false,$now);
    foreach (['Pazarama hakediş','MER-2 (1)','MER-2 görülen örnek sayısı 2','Gecikme görülen örnek sayısı 2',
        '00:12, 00:07','1 eksik, 1 kısmi','Hata (2)'] as $needle) verifyHealth(str_contains($result,$needle),$result);
    verifyHealth(!preg_match('/private|Trendyol/',$result),'Other store or error leaked');
    $summary=$read->invoke(null,$dir,2,true,$now);
    verifyHealth($summary==='','Healthy store');
    $alert=$read->invoke(null,$dir,1,true,$now);
    verifyHealth($alert==='Aktarım kesintisi · Pazarama hakediş (19/02/2026 00:12)','Only repeated service failures');
    verifyHealth($read->invoke(null,$dir,1,true,$now+901)==='','Stale');
    verifyHealth($read->invoke(null,$dir,9,true,$now)==='','Missing store');
    $changed=$data;
    $changed['stores'][1]['channels']['pazarama']['payouts']['lastSuccessAt']=gmdate('c',$now-1);
    $write($dir.'/latest.json',$changed);
    verifyHealth($read->invoke(null,$dir,1,true,$now)==='','New success');
    $changed['stores'][1]['channels']['pazarama']['payouts']=['status'=>'ready'];
    $write($dir.'/latest.json',['complete'=>false]+$changed);
    verifyHealth($read->invoke(null,$dir,1,true,$now)==='','Recovered despite delayed orders and queue history');
    $write($dir.'/latest.json',$data);
    $write($slot($now-300),['capturedAt'=>gmdate('c',$now-300)]+$changed);
    verifyHealth($read->invoke(null,$dir,1,true,$now)==='','One failure');
    $write($slot($now-300),['capturedAt'=>gmdate('c',$now-300-604800)]+$data);
    verifyHealth($read->invoke(null,$dir,1,true,$now)==='','Reused slot');
    $write($dir.'/latest.json',['capturedAt'=>gmdate('c',$now+100)]+$data);
    verifyHealth($read->invoke(null,$dir,1,true,$now)==='','Future');
    file_put_contents($dir.'/latest.json','{');
    verifyHealth($read->invoke(null,$dir,1,true,$now)==='','Malformed JSON');
    verifyHealth(str_contains($read->invoke(null,$dir,1,false,$now),'okunamadı'),'Detailed report');
} finally {
    foreach (glob($dir.'/*') as $file) unlink($file);
    rmdir($dir);
}
echo "assistant health OK\n";

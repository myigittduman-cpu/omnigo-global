<?php
declare(strict_types=1);

use Omnigo\{Database,FinanceSchema,FinanceStore,FiestaRenewalWatch,HttpError,UpcomingPayoutAdapter};
require dirname(__DIR__).'/bootstrap.php';

function expectRenewal(bool $ok): void {
    if (!$ok) throw new RuntimeException('Fiesta renewal expectation failed.');
}
$dir = sys_get_temp_dir().'/watch-'.bin2hex(random_bytes(10));
if (!mkdir($dir,0700)) throw new RuntimeException('Workspace');
try {
    $db = new Database(['dsn'=>'sqlite::memory:']);
    $db->pdo->exec('CREATE TABLE companies(id INTEGER PRIMARY KEY,name TEXT NOT NULL)');
    $db->run("INSERT INTO companies VALUES(4,'FIESTA ANKASTRE')");
    FinanceSchema::install($db);
    $finance = new FinanceStore($db);
    $scope = ['store'=>'fiesta','companyId'=>4,'connection'=>'234:1'];
    $now = 1798841000;
    $pulse = ['mode'=>'fiesta-renewal','outcome'=>'waiting','at'=>$now];
    $watch = new FiestaRenewalWatch($dir);
    $received = [];
    $api = static function(string $method,string $route,?array $data=null) use (&$received): array {
        if ($method === 'GET' && str_starts_with($route,'messages?')) return ['resultSizeEstimate'=>0];
        expectRenewal($method==='POST' && $route==='messages?internalDateSource=receivedTime');
        expectRenewal(array_keys($data)===['raw']);
        $received[] = base64_decode(strtr($data['raw'],'-_','+/'), true);
        return ['id'=>'ad4320'];
    };
    $mail = static fn():Closure=>$api;
    foreach ([[['store'=>'vizyona'],[]],[['companyId'=>5],[]],[[],['outcome'=>'bogus']],
        [[],['extra'=>1]],[[],['at'=>$now-600]],[[],['at'=>$now+1000]]] as [$bad,$input]) {
        try {
            $watch->receive($db,$bad+$scope,$input+$pulse,$now);
            throw new RuntimeException('Invalid scope accepted');
        } catch (HttpError) {}
    }
    expectRenewal(!$watch->receive($db,$scope,$pulse,$now)['closed']);
    expectRenewal($watch->tick($now,$mail)['armed']);
    expectRenewal(!$watch->tick($now+300,$mail)['done'] && count($received)===1);
    expectRenewal($watch->tick($now+1300,$mail)['code']==='observer');
    expectRenewal(count($received)===2 && str_contains($received[1],'end 18'));
    $key = UpcomingPayoutAdapter::stateKey('idefix');
    foreach (['renewed'=>'01','verification'=>'11','receipt'=>'15','profile'=>'13','login'=>'12','mismatch'=>'15'] as $code=>$number) {
        unlink($dir.'/fiesta-renewal-watch.json');
        $time = $code==='mismatch'?$now-600:$now;
        $finance->writeState(4,$key,['published'=>['connection'=>'234:1','checkedAt'=>$time,'days'=>['2027-01-04'=>5000]]],$finance->state(4,$key));
        $input = ['outcome'=>$code==='mismatch'?'renewed':$code]+$pulse;
        expectRenewal($watch->receive($db,$scope,$input,$now)['closed']);
        expectRenewal($watch->receive($db,$scope,$pulse,$now)['closed']);
        $count = count($received);
        expectRenewal($watch->tick($now,$mail)['done']);
        expectRenewal($watch->tick($now+500,$mail)['done']);
        expectRenewal(count($received)===$count+1 && str_contains(end($received),'end '.$number));
        expectRenewal(!preg_match('/Fiesta|5000|234:1|send/i',end($received)));
    }
    unlink($dir.'/fiesta-renewal-watch.json');
    $watch->receive($db,$scope,['outcome'=>'report']+$pulse,$now);
    $already = static fn():Closure=>static function(string $method):array {
        expectRenewal($method==='GET');
        return ['messages'=>[['id'=>'abc1']]];
    };
    expectRenewal($watch->tick($now,$already)['done']);
    echo "Watch isolation, receipts, outage and idempotence passed.\n";
} finally {
    foreach (['fiesta-renewal-watch.json','fiesta-renewal-watch.json.lock','fiesta-renewal-watch.json.tmp'] as $file) {
        if (is_file($dir.'/'.$file)) unlink($dir.'/'.$file);
    }
    rmdir($dir);
}

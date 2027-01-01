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
    $shops = ['vizyona'=>[1,'OGW270102V7C'], 'terzioglu'=>[2,'OGW270102T9D']];
    $watches = [];
    $fixture = file_get_contents($dir.'/fiesta-renewal-watch.json');
    foreach ($shops as $name=>[$id,$tag]) {
        $db->run('INSERT INTO companies VALUES(?,?)',[$id,$name]);
        $watches[$name] = $item = new FiestaRenewalWatch($dir,$name);
        $shop = ['store'=>$name,'companyId'=>$id,'connection'=>$id.':2'];
        $input = ['mode'=>$name.'-renewal'] + $pulse;
        foreach ([[$scope,$input],[$shop,$pulse],[['companyId'=>4]+$shop,$input],
            [['store'=>$id===1?'terzioglu':'vizyona']+$shop,$input]] as [$wrong,$event]) {
            try {
                $item->receive($db,$wrong,$event,$now);
                throw new RuntimeException('Cross-store write');
            } catch (HttpError) {}
        }
        expectRenewal(!$item->receive($db,$shop,$input,$now)['closed']);
        expectRenewal($item->tick($now,$mail)['armed'] && str_contains(end($received),$tag.' armed 00'));
        $finance->writeState($id,$key,['published'=>['connection'=>$shop['connection'],
            'checkedAt'=>$id===1?$now:$now-700,'days'=>['2027-01-04'=>2100]]],null);
    }
    foreach ($shops as $name=>[$id,$tag]) {
        $shop = ['store'=>$name,'companyId'=>$id,'connection'=>$id.':2'];
        $input = ['mode'=>$name.'-renewal','outcome'=>'renewed']+$pulse;
        expectRenewal($watches[$name]->receive($db,$shop,$input,$now)['closed']);
        expectRenewal($watches[$name]->tick($now,$mail)['done']);
        expectRenewal(str_contains(end($received),$tag.' end '.($id===1?'01':'15')));
        if ($id===1) expectRenewal(!$watches['terzioglu']->tick($now,$mail)['done']);
        expectRenewal($fixture===file_get_contents($dir.'/fiesta-renewal-watch.json'));
    }
    try {
        new FiestaRenewalWatch($dir,'../fake');
        throw new RuntimeException('Unrecognised watch');
    } catch (InvalidArgumentException) {}
    echo "Three isolated renewal scopes, acknowledgements and deduplication passed.\n";
} finally {
    foreach (['fiesta','vizyona','terzioglu'] as $store) {
        foreach (['','.lock','.tmp'] as $end) {
            $path = $dir.'/'.$store.'-renewal-watch.json'.$end;
            if (is_file($path)) unlink($path);
        }
    }
    rmdir($dir);
}

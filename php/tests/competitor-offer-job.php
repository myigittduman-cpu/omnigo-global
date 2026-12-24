<?php
declare(strict_types=1);

use Omnigo\{CompetitorOfferJob, Database, MarketplaceCatalog, SyncFailure};

require dirname(__DIR__).'/bootstrap.php';

$check = static function (bool $ok, string $why): void {
    if (!$ok) throw new RuntimeException($why);
};
$db = new Database(['dsn'=>'sqlite::memory:']);
$db->run('CREATE TABLE companies (id INTEGER PRIMARY KEY)');
$db->run('INSERT INTO companies VALUES(1),(2),(3)');
$db->run('CREATE TABLE inventory_listings (company_id INTEGER,provider TEXT,listing_key TEXT,
    sku TEXT,evidence TEXT,remote_id TEXT,source_quantity INTEGER)');
$items = [];
$providers = ['trendyol','hepsiburada','amazontr','koctas','teknosa','mediamarkt'];
for ($i=0; $i<101; ++$i) {
    $key = hash('sha256', 'item'.$i);
    $items[] = ['listingKey'=>$key,'quantity'=>$i===0?0:1,'status'=>$i===1?'closed':'active'];
    $evidence = ['identityVerified'=>$i!==2, 'saleActive'=>$i!==3, 'deleted'=>$i===4, 'catalogRemoved'=>$i===5,
        'barcode'=>'barcode'.$i, 'sourceCatalogId'=>'catalog'.$i, 'invoiceCatalogId'=>'invoice'.$i];
    foreach ($providers as $provider) {
        $db->run('INSERT INTO inventory_listings VALUES(?,?,?,?,?,?,?)', [
            $i===6?2:1, MarketplaceCatalog::LABELS[$provider], $key, 'sku'.$i,
            json_encode($evidence, JSON_THROW_ON_ERROR), $i===7?'order-sku:7':'id'.$i, $i===8?0:1,
        ]);
    }
}

$db->run('PRAGMA query_only=ON');
$mode = 'normal';
$reads = $saves = [];
$revision = 'private-revision';
$amazonOnly = false;
$job = new CompetitorOfferJob(
    $db,
    static function (int $id) use (&$amazonOnly): array {
        if ($amazonOnly) return $id === 1 ? ['amazontr'=>'Amazon Türkiye'] : [];
        return match ($id) {
        1 => MarketplaceCatalog::LABELS,
        2 => ['trendyol'=>'Trendyol'],
        default => ['shopify'=>'Shopify'],
        };
    },
    static function (int $company, array $input, bool $prices) use ($items, &$mode): array {
        if ($prices || $input['filter'] !== 'active' || $input['pageSize'] !== 100) throw new RuntimeException();
        $page = $input['page'];
        return ['ready'=>$mode!=='stale', 'page'=>$page, 'total'=>101, 'items'=>array_slice($items,$page*100,100)];
    },
    static function () use (&$revision): string { return $revision; },
    static function (int $company, string $provider, array $keys, int $end) use (&$mode, &$reads, &$revision): array {
        $reads[] = compact('company','provider','keys','end');
        if ($mode==='limited') throw new SyncFailure(429, 9000);
        if ($mode==='failure') throw new RuntimeException('private-credential');
        if ($mode==='partial') array_pop($keys);
        if ($mode==='change') $revision = 'changed';
        return array_fill_keys($keys, ['autoPricingAllowed'=>$mode==='unsafe']);
    },
    static function (int $company, string $provider, string $version, array $summaries, int $when) use (&$saves): void {
        $saves[] = compact('company','provider','version','summaries','when');
    },
);

$state = [];
$now = time();
foreach (['trendyol','hepsiburada','amazontr','koctas','teknosa','amazontr','mediamarkt'] as $index=>$provider) {
    if (isset($state['amazonAt'])) $state['amazonAt'] -= 60;
    $report = $job->run($state, $now+500);
    $check($report['state']==='saved' && $report['connected']===7 && $report['provider']===$provider, 'rotation');
    $check(end($reads)['end']<=time()+20, 'deadline cap');
    $expected = array_slice($items, $index===5?10:9, $provider==='amazontr'?1:10);
    $check(array_keys(end($saves)['summaries'])===array_column($expected,'listingKey'), 'eligible keys');
}
$state['amazonAt'] -= 60;
$report = $job->run($state, time()+20);
$check($report['company']===2 && $report['count']===1 && end($reads)['keys']===[$items[6]['listingKey']], 'isolation');
$state['amazonAt'] -= 60;
$check($job->run($state,time()+20)['provider']==='amazontr', 'third turn');
$job->run($state, time()+20);
$check(end($reads)['keys'][0]===$items[19]['listingKey'], 'resume first page');
$state = ['pairs'=>['1:trendyol'=>['page'=>0,'offset'=>99]]];
$job->run($state, time()+20);
$check($state['pairs']['1:trendyol']['page']===1 && end($reads)['keys']===[$items[99]['listingKey']], 'advance page');
unset($state['last']);
$job->run($state, time()+20);
$check($state['pairs']['1:trendyol']['page']===0 && end($reads)['keys']===[$items[100]['listingKey']], 'wrap page');
$before = count($saves);
foreach (['unsafe','change','failure','limited'] as $mode) {
    $state = [];
    $report = $job->run($state, time()+20);
    $check($report['state']==='backoff' && count($saves)===$before, 'no save on failure');
    $check(!str_contains(json_encode([$report,$state],JSON_THROW_ON_ERROR),'private-'), 'redaction');
}
$check($report['retryAt']>=time()+3598 && $report['retryAt']<=time()+3600, 'retry cap');
$mode = 'normal';
unset($state['last']);
$check($job->run($state,time()+20)['provider']==='hepsiburada', 'skip backoff');
$before = count($reads);
$mode = 'stale';
$check($job->run($state,time()+20)['state']==='not_fresh', 'stale listing');
$check($job->run($state,time())['state']==='deadline' && count($reads)===$before, 'expired');
$state = [];
$mode = 'partial';
foreach ([10,5,2,1] as $expectedSize) {
    unset($state['last'], $state['turn'], $state['pairs']['1:trendyol']['retryAt']);
    $check($job->run($state,time()+20)['state']==='backoff' && count(end($reads)['keys'])===$expectedSize, 'batch split');
}
$check($state['pairs']['1:trendyol']['offset']===10, 'skip broken listing');
$mode = 'normal';
$state = [];
$amazonOnly = true;
foreach (['saved','idle','idle','saved'] as $expectedState) {
    if (isset($state['amazonAt'])) $state['amazonAt'] -= 60;
    $check($job->run($state,time()+20)['state']===$expectedState, 'single Amazon seller');
}
$amazonOnly = false;
$state = ['turn'=>0,'amazonAt'=>time()-181];
$check($job->run($state,time()+20)['provider']==='amazontr','Recover delayed Amazon turn');
$check($job->run($state,time()+20)['provider']!=='amazontr','Respect Amazon interval');
$state = ['turn'=>2,'pairs'=>['1:amazontr'=>['retryAt'=>time()+600]]];
$check($job->run($state,time()+20)['provider']==='trendyol', 'fallback from unavailable Amazon');
$requests = 0;
$subset = [];
$fresh = new CompetitorOfferJob(
    $db,
    static fn(int $company):array=>$company===1?['trendyol'=>'Trendyol','hepsiburada'=>'Hepsiburada']:[],
    static fn():array=>['ready'=>true,'page'=>0,'total'=>12,'items'=>array_slice($items,0,12)],
    static fn():string=>'rev',
    static function (int $company,string $provider,array $keys) use (&$requests,$items,$check):array {
        ++$requests;
        $check($provider==='hepsiburada' && $keys===[$items[10]['listingKey'],$items[11]['listingKey']],
            'Skip recently checked listings, including a fully fresh seller');
        return [$keys[1]=>['autoPricingAllowed'=>false,'listingChecked'=>true]];
    },
    static function(int $company,string $provider,string $version,array $data) use (&$subset):void { $subset=$data; },
    static fn(int $company,string $provider):array=>array_fill_keys(
        array_column(array_slice($items,0,$provider==='trendyol'?12:10),'listingKey'),true),
);
$state = [];
$partial = $fresh->run($state,time()+20);
$check($requests===1 && $partial['state']==='partial' && $partial['missing']===1
    && array_keys($subset)===[$items[11]['listingKey']], 'Only confirmed subset written in one API batch');
$mode='limited';
$state=[];
$job->run($state,time()+20);
$check(!isset($state['pairs']['1:trendyol']['limit']) && $state['pairs']['1:trendyol']['retryAt']>time(),
    'Rate limits do not cause a listing split');
$times = array_fill_keys(array_column(array_slice($items,10,90),'listingKey'),time()-10000);
$times[$items[31]['listingKey']] = time()-21000;
$amazonReads = [];
$priorityJob = new CompetitorOfferJob(
    $db,
    static fn(int $company):array=>$company===1?['amazontr'=>'Amazon Türkiye']:[],
    static fn(int $company,array $input):array=>['ready'=>true,'page'=>$input['page'],'total'=>101,
        'items'=>array_slice($items,$input['page']*100,100)],
    static fn():string=>'rev',
    static function(int $company,string $provider,array $keys) use (&$amazonReads,$items):array {
        $amazonReads[] = [$keys,time()];
        if ($keys===[$items[9]['listingKey']]) throw new SyncFailure(404);
        return array_fill_keys($keys,['autoPricingAllowed'=>false]);
    },
    static function(int $company,string $provider,string $revision,array $data,int $at) use (&$times):void {
        $times[array_key_first($data)]=$at;
    },
    checkTimes:static function() use (&$times):array {return $times;},
);
$state = ['amazonAt'=>time()-179];
$dueAt = $state['amazonAt']+180;
$check($priorityJob->run($state,time()+20)['state']==='backoff' && $amazonReads[0][1]>=$dueAt,
    'Early tick waits for the full Amazon interval before attempting first missing SKU');
$check($priorityJob->run($state,time()+20)['state']==='idle','Never repeat failed request early');
foreach ([100,31,32,33] as $expected) {
    $state['amazonAt']-=180;
    unset($state['pairs']['1:amazontr']['retryAt']);
    $check($priorityJob->run($state,time()+20)['state']==='saved'
        && end($amazonReads)[0]===[$items[$expected]['listingKey']],
        'Missing second page SKU before oldest observation, skipping failed SKU');
}
$check(count($amazonReads)===5 && !isset($times[$items[9]['listingKey']]),'Only successful Amazon reads count');
$state=['amazonAt'=>time()-177];
$check($priorityJob->run($state,time()+5)['state']==='idle','Insufficient deadline never shortens Amazon interval');
$autoReads = [];
$autoJob = new CompetitorOfferJob(
    $db,
    static fn(int $company):array=>$company===1?['amazontr'=>'Amazon Türkiye']:[],
    static fn(int $company,array $input):array=>['ready'=>true,'page'=>$input['page'],'total'=>101,
        'items'=>array_slice($items,$input['page']*100,100)],
    static fn():string=>'rev',
    static function(int $company,string $provider,array $keys) use (&$autoReads):array {
        $autoReads[]=$keys;
        if (count($autoReads)===1) array_shift($keys);
        if (count($autoReads)===3) throw new SyncFailure(502);
        return array_fill_keys($keys,['autoPricingAllowed'=>false,'listingChecked'=>true]);
    },
    static function(int $company,string $provider,string $revision,array $data,int $at) use (&$times):void {
        foreach ($data as $key=>$row) $times[$key]=$at;
    },
    checkTimes:static function() use (&$times):array {return $times;},amazonBatchEnabled:true,
);
$state=[];
$times=array_fill_keys(array_column(array_slice($items,13,87),'listingKey'),time()-100);
$check($autoJob->run($state,time()+20)['state']==='partial' && count($autoReads[0])===5
    && end($autoReads[0])===$items[100]['listingKey'],'Only five due SKUs across two pages');
$check($autoJob->run($state,time()+20)['state']==='idle' && count($autoReads)===1,'No instant retry');
$times=[];
$state['amazonAt']-=180;
$check($autoJob->run($state,time()+20)['state']==='saved' && $autoReads[1]===[$autoReads[0][0]],'Single retry after incomplete batch');
$state['amazonAt']-=180;
$check($autoJob->run($state,time()+20)['state']==='backoff' && count($autoReads[2])===10,'Cap each batch at ten products');
$state['amazonAt']-=180;
unset($state['pairs']['1:amazontr']['retryAt']);
$check($autoJob->run($state,time()+20)['state']==='saved' && $autoReads[3]===[$autoReads[2][0]],'Single retry after failed batch');
echo "competitor-offer-job OK\n";

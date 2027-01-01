<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{Database,DirectMarketplaceFinance,FinanceAdapter,FinanceClient,FinanceMapper,FinanceSchema,
    FinanceStore,IntegrationVault,MarketplaceFinanceRead,MiraklFinanceSummary,SyncFailure,SyncQueue};

function requireBilling(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

function rejectCycle(callable $action, int $status): void
{
    try { $action(); } catch (SyncFailure $error) {
        requireBilling($error->httpStatus === $status, 'Unexpected rejection reason');
        return;
    }
    throw new RuntimeException('Invalid billing cycle accepted');
}

$labels = MiraklFinanceSummary::labels();
requireBilling(count($labels) === 44 && count(array_unique($labels)) === 44, 'Distinct labels for all cycle fields');
$day = (new DateTimeImmutable('today',new DateTimeZone('Europe/Istanbul')))->format('Y-m-d');
$config = ['shopId'=>42,'apiKey'=>'00000000-0000-0000-0000-000000000000','enabled'=>true];
$summary = array_fill_keys(array_keys($labels),0.0);
$summary['total_commissions_incl_tax'] = -14.35;
$summary['total_refund_commissions_excl_tax'] = '2.50';
$summary['total_subscription_incl_tax'] = '1.111';
$summary['unrelated'] = 'discarded';
unset($summary['total_other_invoices_incl_tax']);
$cycle = ['shop'=>['shop_id'=>'42'],'currency_iso_code'=>'TRY','id'=>'cycle-a','date_created'=>$day.'T10:00:00Z',
    'pay_out'=>['state'=>'PAID','transaction_date'=>$day.'T11:00:00Z'],'amount_transferred_to_seller'=>67.83,'summary'=>$summary];
$mapped = FinanceMapper::koctas($cycle,42);
$fields = $mapped['billingSummary'];
requireBilling(array_keys($fields) === array_keys($labels), 'Only allowed fields retained');
requireBilling($fields['total_commissions_incl_tax'] === -1435 && $fields['total_refund_commissions_excl_tax'] === 250
    && $fields['total_other_invoices_incl_tax'] === null && $fields['total_subscription_incl_tax'] === null
    && $fields['total_refund_fee_excl_tax'] === 0, 'Signed cents, absent, malformed and zero fields');
requireBilling($mapped['netCents'] === 6783 && $mapped['state'] === 'sent', 'Summary must not alter the net payment');
foreach (['teknosa','mediamarkt'] as $provider) {
    $page = static fn(array $row)=>DirectMarketplaceFinance::page($provider,['data'=>[$row]],$config);
    requireBilling($page($cycle)['items'] === [$mapped], 'Retain summary in the direct finance feed');
    rejectCycle(fn()=>$page([...$cycle,'shop'=>['shop_id'=>43]]),403);
    rejectCycle(fn()=>$page([...$cycle,'shop_id'=>43]),403);
    rejectCycle(fn()=>$page([...$cycle,'currency_iso_code'=>'EUR']),422);
    foreach (['shop','summary'] as $remove) {
        $legacy = $cycle;
        unset($legacy[$remove]);
        $item = $page($legacy)['items'][0];
        requireBilling(!isset($item['billingSummary']) && $item['netCents'] === 6783, 'Legacy payout preserved without unverifiable detail');
    }
}
$other = [...$cycle,'id'=>'cycle-b','summary'=>['total_commissions_incl_tax'=>'2.05']];
$totals = MiraklFinanceSummary::daily([$mapped,FinanceMapper::koctas($other,42)]);
requireBilling($totals[$day]['total_commissions_incl_tax'] === -1230 && $totals[$day]['total_refund_commissions_excl_tax'] === null,
    'Unknown component must invalidate its own day only');

$db = new Database(['dsn'=>'sqlite::memory:']);
$schema = file_get_contents(__DIR__.'/schema.sqlite.sql');
if ($schema === false) throw new RuntimeException('Missing test schema');
$db->pdo->exec($schema);
$db->run("INSERT INTO companies VALUES(1,'A'),(2,'B')");
FinanceSchema::install($db);
$key = tempnam(sys_get_temp_dir(),'mirakl-billing-');
if ($key === false) throw new RuntimeException('Cannot create fixture');
try {
    if (file_put_contents($key,random_bytes(32)) !== 32) throw new RuntimeException('Cannot write fixture');
    $vault = new IntegrationVault($db,$key);
    $vault->save(1,$config,'koctas');
    $store = new FinanceStore($db);
    $pages = [
        ['data'=>[$cycle],'next_page_token'=>'second'],
        ['data'=>[$other]],
        ['data'=>[[...$cycle,'shop'=>['shop_id'=>77]]]],
    ];
    $client = new FinanceClient(static function ($method,$url) use (&$pages):array {
        requireBilling($method === 'GET' && str_contains($url,'shop_id=42'), 'Read only the configured shop');
        return ['status'=>200,'body'=>json_encode(array_shift($pages),JSON_THROW_ON_ERROR)];
    });
    $adapter = new FinanceAdapter($db,$vault,'koctas',$client);
    $read = static fn()=>json_decode($store->state(1,'koctas')['payload'],true,64,JSON_THROW_ON_ERROR);
    $allowNext = static function () use ($store,$read):void {
        $store->writeState(1,'koctas',[...$read(),'nextRequestAt'=>0],$store->state(1,'koctas'));
    };
    $adapter->syncReadOnly(1,time()+20);
    requireBilling(!isset($read()['billingSummary']), 'No incomplete snapshot published');
    $allowNext();
    $adapter->syncReadOnly(1,time()+20);
    requireBilling($read()['billingSummary'] === $totals && $store->state(2,'koctas') === null, 'Publish once with store isolation');
    $allowNext();
    rejectCycle(fn()=>$adapter->syncReadOnly(1,time()+20),403);
    requireBilling($read()['billingSummary'] === $totals, 'Keep previous published evidence on failure');
    requireBilling($read()['failureStage']==='mapping' && $read()['failureHttp']===200 && $read()['failureCode']===403,
        'A foreign shop row in a successful response is not an HTTP login rejection');

    $allowNext();
    $last=$read();
    $calls=0;
    $response=['status'=>503,'retryAfter'=>90000];
    $client=new FinanceClient(static function()use(&$calls,&$response):array{
        $calls++;
        if($response===null)throw new SyncFailure(503);
        return $response;
    });
    $adapter=new FinanceAdapter($db,$vault,'koctas',$client);
    $job=MarketplaceFinanceRead::JOBS['koctas'];
    $queue=new SyncQueue($db,[$job=>$adapter]);
    $queue->enqueue(1,$job);
    $now=time();
    requireBilling($queue->runOne($now,[$job],$now+4),'Short worker turn handled');
    $deferred=$db->one('SELECT state,attempts,error,next_run FROM jobs WHERE company_id=? AND provider=?',[1,$job]);
    requireBilling($calls===0 && $last===$read() && $deferred['state']==='pending' && (int)$deferred['attempts']===0
        && $deferred['error']===null && (int)$deferred['next_run']>$now && (int)$deferred['next_run']<$now+60,
        'Insufficient worker time spends no quota, publishes no status and consumes no attempt');
    rejectCycle(fn()=>$adapter->syncReadOnly(1,time()+12),503);
    requireBilling($read()['failureStage']==='read' && $read()['failureHttp']===503
        && $read()['nextRequestAt']>=$now+90000,'Retain HTTP outage and longer server cooldown');
    $adapter->syncReadOnly(1,time()+12);
    requireBilling($calls===1,'Never repeat a failed request inside the daily window');
    foreach([[null,'transport',null,503],[['status'=>401],'authentication',401,401],
        [['status'=>200,'body'=>'bad json'],'response',200,502]] as [$response,$stage,$status,$error]){
        $allowNext();
        $now=time();
        rejectCycle(fn()=>$adapter->syncReadOnly(1,time()+12),$error);
        $failed=$read();
        requireBilling($failed['failureStage']===$stage && $failed['failureHttp']===$status
            && $failed['nextRequestAt']>=$now+86400 && $failed['lastSuccessAt']===$last['lastSuccessAt']
            && $failed['billingSummary']===$totals,'Distinguish source failures and retain the last completed snapshot');
    }
    $allowNext();
    $response=['status'=>200,'body'=>json_encode(['data'=>[$cycle,$other]],JSON_THROW_ON_ERROR)];
    $adapter->syncReadOnly(1,time()+12);
    requireBilling($read()['phase']==='ready' && $read()['billingSummary']===$totals
        && !array_intersect(['failureStage','failureCode','failureHttp','failureCurl'],array_keys($read())),
        'A completed recovery clears stale diagnostics');
    $oldStamp=gmdate('c',time()-86400);
    $store->writeState(1,'koctas',[...$read(),'nextRequestAt'=>0,'lastSuccessAt'=>$oldStamp],$store->state(1,'koctas'));
    $db->run("CREATE TRIGGER abort_publish BEFORE UPDATE ON finance_entries BEGIN SELECT RAISE(ABORT,'test'); END");
    rejectCycle(fn()=>$adapter->syncReadOnly(1,time()+12),503);
    requireBilling($read()['failureStage']==='commit' && $read()['lastSuccessAt']===$oldStamp
        && $read()['billingSummary']===$totals,'Failed commit cannot claim a fresh successful publication');
} finally {
    unlink($key);
}
echo "Mirakl financial summary checks passed.\n";

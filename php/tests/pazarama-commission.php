<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{Database,FinanceClient,FinanceSchema,FinanceStore,IntegrationVault,PazaramaAuthClient,
    PazaramaCommissionAdapter,PazaramaCommissionStore,PazaramaCommissionWindow,SyncFailure,SyncQueue};

function verify(bool $result, string $description): void
{
    if (!$result) throw new RuntimeException($description);
}

function reject(callable $action, int $code): void
{
    try {
        $action();
    } catch (SyncFailure $error) {
        verify($error->httpStatus === $code, 'Beklenmeyen aktarım hatası.');
        return;
    }
    throw new RuntimeException('Geçersiz finans kaydı kabul edildi.');
}

$day = '2026-11-09';
$transaction = static fn(string $amount, string $status, string $date = '2026-11-09'): array => [
    'trxId'=>'cab6971e-946b-40ec-97ab-08daed6ab000','trxCode'=>'SIP-1001','status'=>$status,
    'transactionDate'=>$date.'T14:00:00+03:00','allowanceAmount'=>'40.00','amount'=>'50.00',
    'commissionAmount'=>$amount,'transferredDate'=>null,
];
$debit = $transaction('-8.40', 'Satış');
$credit = $transaction('2.40', 'İade');
$result = PazaramaCommissionWindow::read(['totalCommission'=>'-6','transactionList'=>[$debit,$credit]],$day,$day);
verify($result === ['days'=>[$day=>600],'reconciled'=>true], 'Komisyon iadesi masrafı azaltmalı.');
verify(PazaramaCommissionWindow::read(['totalCommission'=>0,'transactionList'=>[]],$day,$day) === ['days'=>[],'reconciled'=>true], 'Boş ve teyitli dönem.');
verify(PazaramaCommissionWindow::read(['totalCommission'=>0,'transactionList'=>[$transaction('0.00','Satış')]],$day,$day)['days'] === [$day=>0], 'Açık sıfır korunmalı.');
verify(PazaramaCommissionWindow::read(['totalCommission'=>-2,'transactionList'=>[$debit,$credit]],$day,$day) ===
    ['days'=>[$day=>600],'reconciled'=>false], 'Kaynak satırları görünmeli, uyuşmayan toplam teyitsiz kalmalı.');
reject(fn()=>PazaramaCommissionWindow::read(['totalCommission'=>'-16.80','transactionList'=>[$debit,$debit]],$day,$day),422);
reject(fn()=>PazaramaCommissionWindow::read(['totalCommission'=>0,'transactionList'=>[$transaction('0.001','Satış')]],$day,$day),422);
reject(fn()=>PazaramaCommissionWindow::read(['totalCommission'=>0,'transactionList'=>[$transaction('0','Satış','2026-11-10')]],$day,$day),422);

$db = new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
$db->run("INSERT INTO companies VALUES(1,'A'),(2,'B')");
$key = tempnam(sys_get_temp_dir(), 'commission-fixture');
file_put_contents($key, random_bytes(32));
try {
    $provider = PazaramaCommissionStore::PROVIDER;
    $vault = new IntegrationVault($db,$key);
    $settings = ['enabled'=>true,'sellerId'=>'00000000-0000-0000-0000-000000000001','apiKey'=>'test','apiSecret'=>'test'];
    $vault->save(1,$settings,'pazarama');
    $commission = new PazaramaCommissionStore($db);
    verify($commission->report(1,$day,$day)['coverage'] === 'unavailable','Şeması olmayan eski kurulumda veri bilinmiyor.');
    FinanceSchema::install($db);
    $requests = 0;
    $httpStatus = 200;
    $auth = new PazaramaAuthClient(fn()=>['status'=>200,'body'=>json_encode([
        'access_token'=>'a.'.base64_encode(json_encode(['client_seller_id'=>$settings['sellerId']])).'.b',
        'token_type'=>'Bearer','expires_in'=>3600,
    ])]);
    $client = new FinanceClient(function ($method,$url,$headers,$body) use (&$requests,&$httpStatus,$transaction): array {
        $requests++;
        verify($method === 'POST' && str_ends_with($url,'/order/paymentAgreement'),'Yalnız mali kayıt okuma servisi çağrılmalı.');
        if ($httpStatus !== 200) return ['status'=>$httpStatus,'retryAfter'=>75];
        $query = json_decode($body,true);
        $date = substr($query['startDate'],0,10);
        return ['status'=>200,'body'=>json_encode(['success'=>true,'data'=>[
            'totalCommission'=>'-1.25','transactionList'=>[$transaction('-1.25','Satış',$date)],
        ]])];
    });
    $adapter = new PazaramaCommissionAdapter($db,$vault,$client,$auth);
    $queue = new SyncQueue($db,[PazaramaCommissionAdapter::JOB=>$adapter]);
    PazaramaCommissionAdapter::schedule($db,$vault,$queue);
    verify(!$queue->runOne(null,null,null,[PazaramaCommissionAdapter::JOB]),'Sipariş işçisi komisyon kaydını almamalı.');
    $range = new DateTimeImmutable('today',new DateTimeZone('Europe/Istanbul'));
    $from = $range->modify('-90 days')->format('Y-m-d');
    $to = $range->modify('-1 day')->format('Y-m-d');
    for ($index=0; $index<3; $index++) {
        $db->run('UPDATE jobs SET next_run=0 WHERE provider=?',[PazaramaCommissionAdapter::JOB]);
        verify($queue->runOne(null,[PazaramaCommissionAdapter::JOB],time()+20),'Kuyruk komisyon aralığını okumalı.');
        if ($index<2) verify($commission->report(1,$from,$to)['coverage'] === 'unavailable','Eksik pencere yayımlanmamalı.');
    }
    $published = $commission->report(1,$from,$to);
    verify($requests === 3 && $published['coverage'] === 'complete' && count($published['items']) === 3,'Tam mali dönem yayımlanmalı.');
    verify(array_sum(array_column($published['items'],'amountCents')) === 375,'Kuruşlar doğrudan mali kaynaktan gelmeli.');
    verify($commission->report(1,$from,$range->format('Y-m-d'))['coverage'] === 'partial','Açık gün tam sayılmamalı.');
    verify($commission->report(2,$from,$to)['coverage'] === 'unavailable','Veri mağazaya özel olmalı.');
    verify(!$db->one("SELECT id FROM records WHERE kind='payments'") && !$db->one('SELECT external_key FROM finance_entries'),'Hakediş arşivi ve ödemeler değişmemeli.');
    $httpStatus = 429;
    reject(fn()=>$adapter->syncReadOnly(1,time()+20),429);
    verify($commission->report(1,$from,$to) === $published,'Hata önceki teyitli dönemi silmemeli.');

    // No-content is a failed read. Rotate the lead interval while preserving the last complete snapshot.
    $finance = new FinanceStore($db);
    $payoutKey = Omnigo\UpcomingPayoutAdapter::stateKey('pazarama');
    foreach ([$provider=>[30,3],$payoutKey=>[14,4]] as $keyName=>[$width,$count]) {
        $starts = [];
        $mode = 'empty';
        $transport = new FinanceClient(function ($method,$url,$headers,$body) use (&$mode,&$starts,$transaction): array {
            $query = json_decode($body,true,32,JSON_THROW_ON_ERROR);
            $date = substr($query['startDate'] ?? $query['allowanceStartDate'],0,10);
            $starts[] = $date;
            if ($mode !== 'ok') return ['status'=>200,'body'=>json_encode([
                'success'=>false,'messageCode'=>'MER-2','message'=>$mode === 'empty' ? 'Reason: No Content' : 'Other',
            ])];
            $row = [...$transaction('-1.25','Satış',$date),'transferredDate'=>$date.'T10:00:00'];
            return ['status'=>200,'body'=>json_encode(['success'=>true,'data'=>[
                'transactionList'=>[$row],'totalCommission'=>'-1.25',
            ]])];
        });
        $reader = $keyName === $provider ? new PazaramaCommissionAdapter($db,$vault,$transport,$auth)
            : new Omnigo\UpcomingPayoutAdapter($db,$vault,provider:'pazarama',finance:$transport,pazaramaAuth:$auth);
        $snapshot = static fn()=>json_decode($finance->state(1,$keyName)['payload']??'{}',true,64,JSON_THROW_ON_ERROR);
        $old = $snapshot()['published'] ?? null;
        $first = $keyName === $provider ? $range->modify('-90 days') : $range;
        $expected = [];
        for ($n=0;$n<$count;$n++) {
            $expected[]=$first->modify('+'.($width*$n).' days')->format('Y-m-d');
            reject(fn()=>$reader->syncReadOnly(1,time()+20),503);
            verify(($snapshot()['published']??null)===$old,'Missing windows must not create a zero or erase a published report.');
        }
        verify($starts===$expected,'All finance windows must be probed even if every one returns no content.');
        $mode='generic';
        reject(fn()=>$reader->syncReadOnly(1,time()+20),503);
        $mode='empty';
        reject(fn()=>$reader->syncReadOnly(1,time()+20),503);
        verify(array_slice($starts,-2)===[$expected[0],$expected[0]],'Other gateway failures must not advance a window.');
        $mode='ok';
        for ($n=1;$n<=$count;$n++) {
            $reader->syncReadOnly(1,time()+20);
            verify(end($starts)===$expected[$n%$count],'Recovery must wrap around to the missing window.');
            if ($n<$count) verify(($snapshot()['published']??null)===$old,'A partial recovery must not publish.');
        }
        verify(array_keys($snapshot()['published']['days'])===$expected && !isset($snapshot()['retryWindow']),'Full recovery must publish all dates in order.');
    }
    $db->run("DELETE FROM records WHERE company_id=1 AND kind='integration_pazarama'");
    verify($commission->report(1,$from,$to)['coverage'] === 'unavailable','Bağlantı ayrıldıktan sonra eski kimliğin verisi gösterilmemeli.');
} finally {
    unlink($key);
}
echo "Pazarama komisyon kaynağı, pencere mutabakatı, kuyruk, hata ve mağaza ayrımı doğrulandı.\n";

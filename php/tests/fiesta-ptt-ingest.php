<?php
declare(strict_types=1);

use Omnigo\{Database, FiestaPttIngest, FinanceSchema, FinanceStore, HttpError, IntegrationVault, Repository, UpcomingPayoutAdapter};
use Omnigo\FiestaPttWorker;
require dirname(__DIR__).'/bootstrap.php';

function mustReject(callable $action): void
{
    try { $action(); }
    catch (HttpError) { return; }
    throw new RuntimeException('Expected rejection');
}

$key = tempnam(sys_get_temp_dir(), 'ptt-test-');
if (!$key) throw new RuntimeException('Temporary key unavailable');
try {
    if (file_put_contents($key, random_bytes(32)) !== 32) throw new RuntimeException('Temporary key failed');
    $db = new Database(['dsn'=>'sqlite::memory:']);
    $db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
    FinanceSchema::install($db);
    $vault = new IntegrationVault($db, $key);
    $repo = new Repository($db);
    $ingest = new FiestaPttIngest($db, $vault);
    $other = $repo->createCompany('TERZİOĞLU SHOP', ['PTT AVM']);
    $vault->save($other, ['enabled'=>true], 'pttavm');
    mustReject($ingest->config(...));
    $fiesta = $repo->createCompany('FIESTA ANKASTRE', ['PTT AVM']);
    mustReject($ingest->config(...));
    $vault->save($fiesta, ['enabled'=>true,'extra'=>'private'], 'pttavm');
    $config = $ingest->config();
    if (array_keys($config) !== ['identity','connection'] || $config['identity'] !== 'Fiesta Ankastre') {
        throw new RuntimeException('Unexpected configuration');
    }
    $day = new DateTimeImmutable('tomorrow', new DateTimeZone('Europe/Istanbul'));
    $row = (object)['date'=>$day->format('Y-m-d'), 'amountCents'=>1400];
    $carry = (object)['date'=>$day->modify('+1 day')->format('Y-m-d'), 'amountCents'=>-150];
    $input = [...$config, 'store'=>'fiesta','provider'=>'pttavm','rows'=>[$row,$carry],'observedAt'=>time()-5];
    foreach ([
        ['store'=>'terzioglu'], ['provider'=>'idefix'], ['identity'=>'Terzioğlu Shop'], ['company'=>$other],
        ['connection'=>'invalid'], ['observedAt'=>time()-400], ['rows'=>[$row,$row]],
        ['rows'=>[(object)[...(array)$row,'extra'=>1]]], ['rows'=>array_fill(0,121,$row)]
    ] as $change) mustReject(fn()=>$ingest->receive($change + $input));
    if ($ingest->receive($input) !== ['accepted'=>true,'count'=>1] || $ingest->receive($input)['accepted']) {
        throw new RuntimeException('Receipt or duplicate handling failed');
    }
    $finance = new FinanceStore($db);
    $state = UpcomingPayoutAdapter::stateKey('pttavm');
    $published = json_decode($finance->state($fiesta,$state)['payload'],true,16,JSON_THROW_ON_ERROR)['published'];
    if ($finance->state($other,$state) || $published['carryForward'][$carry->date] !== -150
        || $published['days'][$row->date] !== 1400) throw new RuntimeException('Unexpected payout state');
    $vizyona = $repo->createCompany('VİZYONA', ['PTT AVM']);
    $vault->save($vizyona, ['enabled'=>true], 'pttavm');
    $stores = ['fiesta'=>[$fiesta,'Fiesta Ankastre'], 'terzioglu'=>[$other,'Terzioğlu Shop'], 'vizyona'=>[$vizyona,'Vizyona']];
    $workers = $inputs = $scopes = [];
    foreach ($stores as $store=>[$id,$identity]) {
        $connection = (new Omnigo\UpcomingPayoutStore($db))->connection($id,'pttavm');
        $scopes[$store] = ['store'=>$store,'companyId'=>$id,'connection'=>$connection];
        $worker = $workers[$store] = new FiestaPttIngest($db,$vault,$scopes[$store]);
        if ($worker->config() !== ['identity'=>$identity,'connection'=>$connection]) throw new RuntimeException('Config mismatch');
        $inputs[$store] = ['store'=>$store,'identity'=>$identity,'connection'=>$connection,'observedAt'=>time()-3,
            'rows'=>[(object)['date'=>$row->date,'amountCents'=>1000+$id]]] + $input;
    }
    foreach ($workers as $store=>$worker) {
        foreach ($inputs as $otherStore=>$data) {
            if ($otherStore === $store) continue;
            mustReject(fn()=>$worker->receive($data));
            foreach (['store','identity','connection'] as $field) {
                mustReject(fn()=>$worker->receive([$field=>$data[$field]] + $inputs[$store]));
            }
        }
        foreach ([null, false, ['bad'=>$row]] as $rows) mustReject(fn()=>$worker->receive(['rows'=>$rows]+$inputs[$store]));
        if ($worker->receive($inputs[$store]) !== ['accepted'=>true,'count'=>1]) throw new RuntimeException('Scoped payout failed');
    }
    foreach ($stores as [$id,$identity]) {
        $snapshot = json_decode($finance->state($id,$state)['payload'],true,16,JSON_THROW_ON_ERROR)['published'];
        if ($snapshot['days'] !== [$row->date=>1000+$id]) throw new RuntimeException('Cross-company overwrite');
    }
    mustReject(fn()=>$ingest->receive($inputs['terzioglu']));
    mustReject(fn()=>(new FiestaPttIngest($db,$vault,['companyId'=>$other]+$scopes['fiesta']))->config());
    mustReject(fn()=>(new FiestaPttIngest($db,$vault,['store'=>'other']+$scopes['fiesta']))->config());
    mustReject(fn()=>(new FiestaPttIngest($db,$vault,[]))->config());
    $zero = (object)['date'=>$day->modify('+2 days')->format('Y-m-d'),'amountCents'=>0];
    $next = (object)['date'=>$day->modify('+3 days')->format('Y-m-d'),'amountCents'=>-10];
    $saved = ['rows'=>[$zero,$next,$row,$carry],'observedAt'=>time()-1]+$inputs['terzioglu'];
    $worker = $workers['terzioglu'];
    $receipt = ['mode'=>'receipt','rows'=>array_reverse($saved['rows']),'observedAt'=>$saved['observedAt'],
        'connection'=>$saved['connection']];
    $missing = ['accepted'=>false,'count'=>0];
    $accepted = ['accepted'=>true,'count'=>1];
    if (FiestaPttWorker::dispatch($worker,['mode'=>'config']) !== $worker->config()
        || FiestaPttWorker::dispatch($worker,$receipt) !== $missing
        || FiestaPttWorker::dispatch($worker,$saved) !== $accepted) throw new RuntimeException('Worker dispatch mismatch');
    $db->pdo->exec('PRAGMA query_only=ON');
    if (FiestaPttWorker::dispatch($worker,$receipt) !== $accepted) throw new RuntimeException('Receipt verification failed');
    foreach ([['observedAt'=>$saved['observedAt']-1],['observedAt'=>$saved['observedAt']+1],
        ['rows'=>[]], ['rows'=>[$row,$carry,$next]], ['rows'=>[$zero,$row,$next]], ['rows'=>[$carry,$next,$zero]],
        ['rows'=>[$zero,$next,$row,(object)['date'=>$carry->date,'amountCents'=>-151]]]] as $change) {
        if ($worker->receipt($change+$receipt) !== $missing) throw new RuntimeException('Wrong receipt matched');
    }
    foreach ([[$row,$row],[(object)['date'=>$row->date,'amountCents'=>100000000001]],
        [(object)['date'=>'2030-02-30','amountCents'=>10]],[(object)['date'=>$row->date,'amountCents'=>1,'extra'=>0]]] as $rows) {
        mustReject(fn()=>$worker->receipt(['rows'=>$rows]+$receipt));
    }
    mustReject(fn()=>$workers['fiesta']->receipt($receipt));
    mustReject(fn()=>$ingest->receipt($receipt));
    $db->pdo->exec('PRAGMA query_only=OFF');
    $empty = ['rows'=>[],'observedAt'=>time()] + $inputs['vizyona'];
    if ($workers['vizyona']->receive($empty) !== ['accepted'=>true,'count'=>0]) throw new RuntimeException('Explicit empty list rejected');
    $emptyReceipt = ['mode'=>'receipt','rows'=>[],'connection'=>$empty['connection'],'observedAt'=>$empty['observedAt']];
    if ($workers['vizyona']->receipt($emptyReceipt) !== ['accepted'=>true,'count'=>0]) throw new RuntimeException('Empty receipt rejected');
    $db->run("UPDATE records SET payload=? WHERE company_id=? AND kind='channels'",[json_encode(['status'=>'inactive','name'=>'PTT AVM']),$vizyona]);
    mustReject($workers['vizyona']->config(...));
    mustReject(fn()=>$workers['vizyona']->receipt($emptyReceipt));
    mustReject(fn()=>$workers['vizyona']->receive($empty));
    $vault->save($other,['enabled'=>true],'pttavm');
    mustReject($workers['terzioglu']->config(...));
    mustReject(fn()=>$workers['terzioglu']->receipt($receipt));
    mustReject(fn()=>$workers['terzioglu']->receive($inputs['terzioglu']));
    $vault->save($fiesta, ['enabled'=>false], 'pttavm');
    mustReject($ingest->config(...));
    mustReject(fn()=>$ingest->receive($input));
    $vault->save($fiesta, ['enabled'=>true], 'pttavm');
    $repo->createCompany('FIESTA ANKASTRE', ['PTT AVM']);
    mustReject($ingest->config(...));
    echo "Fiesta PTT ingest passed\n";
} finally {
    unlink($key);
}

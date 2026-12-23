<?php
declare(strict_types=1);

use Omnigo\{Database, FiestaPttIngest, FinanceSchema, FinanceStore, HttpError, IntegrationVault, Repository, UpcomingPayoutAdapter};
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
    $vault->save($fiesta, ['enabled'=>false], 'pttavm');
    mustReject($ingest->config(...));
    mustReject(fn()=>$ingest->receive($input));
    echo "Fiesta PTT ingest passed\n";
} finally {
    unlink($key);
}

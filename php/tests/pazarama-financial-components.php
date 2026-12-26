<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{Database,FinanceClient,FinanceSchema,FinanceStore,IntegrationVault,PazaramaAuthClient,
    PazaramaCommissionAdapter,PazaramaCommissionStore,PazaramaCommissionWindow};

function checkComponent(bool $valid, string $message): void
{
    if (!$valid) throw new RuntimeException($message);
}

$day = '2026-11-11';
$sale = ['trxId'=>'00000000-0000-0000-0000-000000000002','status'=>'Satış','transactionDate'=>$day.'T10:00:00+03:00',
    'commissionAmount'=>'-15.33','allowanceAmount'=>'77.55','amount'=>'100.01','couponDiscount'=>'0.80',
    'integrationAmount'=>'-1.92','merchantCargoDebt'=>'-5.00','stoppageAmount'=>'-1.01'];
$refund = [...$sale,'status'=>'İade','commissionAmount'=>'5.32','allowanceAmount'=>'-21.04','amount'=>'-26.36',
    'couponDiscount'=>'-0.80','integrationAmount'=>0,'merchantCargoDebt'=>'0.00','stoppageAmount'=>'0.00'];
$agreement = ['totalCommission'=>'-10.01','transactionList'=>[$sale,$refund]];
$expected = ['commissionAmount'=>-1001,'allowanceAmount'=>5651,'couponDiscount'=>0,'integrationAmount'=>-192,
    'merchantCargoDebt'=>-500,'stoppageAmount'=>-101,'amount'=>7365];
$window = PazaramaCommissionWindow::read($agreement,$day,$day,true);
$balancedSale = [...$sale,'orderId'=>123,'allowanceAmount'=>'77.55'];
$balancedRefund = [...$refund,'orderId'=>123,'allowanceAmount'=>'-21.84'];
$check = PazaramaCommissionWindow::read(['totalCommission'=>0,'totalAmount'=>73.65,'totalAllowance'=>0,
    'transactionList'=>[$balancedSale,$balancedRefund]],$day,$day,true);
checkComponent($check['checks'][$day]===['balanced'=>2,'unconfirmed'=>0,'adjustments'=>0], 'Line checks');
checkComponent(!$check['reconciled'] && $check['totals']===['amount'=>true,'commissionAmount'=>false,'allowanceAmount'=>false],
    'Matching lines cannot replace independent statement totals');
checkComponent($check['refundEvents']===[hash('sha256','123')=>[['date'=>$day,'amountCents'=>2636]]], 'Single signed refund');
foreach ([['allowanceAmount'=>-21.83],['currencyCode'=>'EUR'],['orderId'=>0],['couponDiscount'=>null]] as $bad) {
    $badCheck=PazaramaCommissionWindow::read(['totalCommission'=>5.32,'transactionList'=>[[...$balancedRefund,...$bad]]],$day,$day,true);
    checkComponent(!$badCheck['refundEvents'] && $badCheck['checks'][$day]['unconfirmed']===1,'Invalid proof');
}
checkComponent($window['days'] === [$day=>1001] && $window['reconciled'], 'Preserve expense signs and commission checks');
checkComponent($window['components'] === [$day=>$expected], 'Signed daily components must include refunds and explicit zero');
checkComponent(PazaramaCommissionWindow::read(['transactionList'=>[],'totalCommission'=>0],$day,$day,true)['components'] === [],
    'No movements must not generate zero amounts');

$partial = [...$refund,'couponDiscount'=>null,'integrationAmount'=>'0.001','merchantCargoDebt'=>false];
unset($partial['stoppageAmount']);
$other = [...$sale,'transactionDate'=>'2026-11-12T12:00:00+03:00'];
foreach ([[$sale,$partial,$other],[$other,$partial,$sale]] as $rows) {
    $window = PazaramaCommissionWindow::read(['transactionList'=>$rows,'totalCommission'=>0],$day,'2026-11-12',true);
    checkComponent(!$window['reconciled'], 'Unmatched commission totals must remain unverified');
    checkComponent($window['components'][$day] === [...$expected,'couponDiscount'=>null,'integrationAmount'=>null,
        'merchantCargoDebt'=>null,'stoppageAmount'=>null], 'Partial fields must not contribute partial sums');
    checkComponent($window['components']['2026-11-12']['integrationAmount'] === -192, 'Unknown values must stay isolated by day');
}

$db = new Database(['dsn'=>'sqlite::memory:']);
$schema = file_get_contents(__DIR__.'/schema.sqlite.sql');
if ($schema === false) throw new RuntimeException('Missing SQLite schema');
$db->pdo->exec($schema);
$db->run("INSERT INTO companies VALUES(1,'A'),(2,'B')");
FinanceSchema::install($db);
$key = tempnam(sys_get_temp_dir(),'paz-components-');
if ($key === false) throw new RuntimeException('Cannot create fixture');
try {
    if (file_put_contents($key,random_bytes(32)) !== 32) throw new RuntimeException('Cannot write fixture');
    $vault = new IntegrationVault($db,$key);
    $settings = ['enabled'=>true,'sellerId'=>'00000000-0000-0000-0000-000000000001','apiKey'=>'test','apiSecret'=>'test'];
    $vault->save(1,$settings,'pazarama');
    $auth = new PazaramaAuthClient(fn()=>['status'=>200,'body'=>json_encode([
        'access_token'=>'a.'.base64_encode(json_encode(['client_seller_id'=>$settings['sellerId']])).'.b',
        'token_type'=>'Bearer','expires_in'=>3600,
    ])]);
    $starts = [];
    $client = new FinanceClient(function ($method,$url,$headers,$body) use ($agreement,&$starts):array {
        $stamp = json_decode($body,true,32,JSON_THROW_ON_ERROR)['startDate'];
        $starts[] = substr($stamp,0,10);
        foreach ($agreement['transactionList'] as &$row) $row['transactionDate'] = $stamp;
        unset($row);
        return ['status'=>200,'body'=>json_encode(['success'=>true,'data'=>$agreement],JSON_THROW_ON_ERROR)];
    });
    $store = new FinanceStore($db);
    $provider = PazaramaCommissionStore::PROVIDER;
    $from = (new DateTimeImmutable('today',new DateTimeZone('Europe/Istanbul')))->modify('-90 days');
    $previous = ['days'=>['2026-01-01'=>567]];
    $scan = ['sourceVersion'=>(new PazaramaCommissionStore($db))->sourceVersion(1),'from'=>$from->format('Y-m-d'),
        'to'=>$from->modify('+89 days')->format('Y-m-d'),'window'=>$from->modify('+60 days')->format('Y-m-d'),
        'days'=>[$from->format('Y-m-d')=>999],'unreconciled'=>[]];
    $store->writeState(1,$provider,['published'=>$previous,'scan'=>$scan],null);
    $adapter = new PazaramaCommissionAdapter($db,$vault,$client,$auth);
    foreach ([0,30,60] as $index=>$offset) {
        $adapter->syncReadOnly(1,time()+20);
        checkComponent($starts[$index] === $from->modify('+'.$offset.' days')->format('Y-m-d'), 'Restart a legacy scan from the first window');
        $state = json_decode($store->state(1,$provider)['payload'],true,32,JSON_THROW_ON_ERROR);
        if ($index < 2) checkComponent($state['published'] === $previous,'Do not publish partial days');
    }
    checkComponent(!isset($state['scan']) && $state['published']['components'] === array_fill_keys($starts,$expected),
        'Publish all component windows together');
    checkComponent($state['published']['days'] === array_fill_keys($starts,1001), 'Keep legacy report totals');
    checkComponent($store->state(2,$provider) === null,'Maintain tenant isolation');
    $report=(new \Omnigo\FinanceMovementBreakdown($db))->read(1,['Pazarama'],$starts[0],$starts[2]);
    $byName=array_column($report,null,'label');
    checkComponent($byName['Komisyon']['verified']&&!$byName['Hakediş']['verified']&&$byName['Stopaj']['detailOnly'],
        'Only matching totals are verified');
} finally {
    unlink($key);
}
echo "Pazarama signed component coverage verified.\n";

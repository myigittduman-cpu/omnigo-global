<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,DeliveryCipher,RecentOrderSchema,ReconciliationCompare,ReconciliationReference,TrendyolReconciliation};

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->run('CREATE TABLE companies(id INTEGER PRIMARY KEY)');
$db->run('INSERT INTO companies VALUES(1)');
RecentOrderSchema::install($db);
$compare=new ReconciliationCompare($db,DeliveryCipher::withKey(str_repeat('x',32)));
$order=[
    'externalId'=>'TEST-REFUND','createdAt'=>'2026-01-02T00:00:00Z','month'=>'2026-01','state'=>'Teslim edildi',
    'grossCents'=>689000,'cancelCents'=>0,'returnCents'=>689000,'orders'=>1,'refundsVerified'=>true,
    'trendyolSettlementRefund'=>['version'=>1,'lineId'=>'L1','originalCents'=>699000,'couponCancelCents'=>10000,
        'amountCents'=>689000,'transactionDate'=>1767484800000],
    'products'=>[['lineId'=>'L1','quantity'=>1,'shippingState'=>'delivered','grossCents'=>689000,
        'returnCents'=>689000,'cancelledQuantity'=>0,'refundedQuantity'=>1,'netQuantity'=>0,'netCents'=>0]],
];
$key=ReconciliationReference::key($order['externalId']);
$entry=['reference'=>$order['externalId'],'month'=>$order['month'],'state'=>$order['state'],
    'money'=>[689000,0,0,1],'units'=>['L1'=>['state'=>'delivered','amount'=>689000]]];
$db->run("INSERT INTO recent_orders(company_id,provider,external_id,payload,updated) VALUES(1,'trendyol',?,'{}',?)",
    [$order['externalId'],$order['createdAt']]);
$check=static function(string $name,array $stored,array $source,?string $issue)use($db,$compare,$key):void{
    $state=['auditFrom'=>1767225600000,'recentThrough'=>1767571200000,'watermark'=>'2026-01-05T00:00:00Z',
        'phase'=>'ready','auditOrders'=>[$key=>$source]];
    TrendyolReconciliation::publish($state);
    $payload=json_encode($stored,JSON_THROW_ON_ERROR);
    $db->run('UPDATE recent_orders SET payload=?',[$payload]);
    $result=$compare->inspect(1,'trendyol',$state['reconciliationReference']);
    if($result['state']!==($issue?'issue':'healthy')||array_column($result['items'],'type')!==($issue?[$issue]:[]))
        throw new RuntimeException($name.' '.json_encode($result['counts'],JSON_THROW_ON_ERROR));
    if($db->one('SELECT payload FROM recent_orders')['payload']!==$payload)throw new RuntimeException('Order was modified');
};
$check('Verified settlement',$order,$entry,null);
foreach([
    'Missing proof'=>['trendyolSettlementRefund'=>null],
    'Unverified'=>['refundsVerified'=>false],
    'Missing transaction date'=>['trendyolSettlementRefund'=>['transactionDate'=>null]],
    'Different line'=>['trendyolSettlementRefund'=>['lineId'=>'L2']],
    'Invalid coupon'=>['trendyolSettlementRefund'=>['couponCancelCents'=>9999]],
    'Partial refund'=>['returnCents'=>688999],
    'Gross amount changed'=>['grossCents'=>689001],
    'Cancelled'=>['cancelCents'=>1],
    'Quantity changed'=>['orders'=>2],
    'Incomplete refund'=>['products'=>[['refundedQuantity'=>0]]],
] as $name=>$changes)$check($name,array_replace_recursive($order,$changes),$entry,'amount');
$check('Other source line',$order,[...$entry,'units'=>['L2'=>$entry['units']['L1']]],'amount');
$check('Multiple units',$order,[...$entry,'units'=>['L1'=>$entry['units']['L1'],'L2'=>$entry['units']['L1']]],'amount');
$check('Period mismatch',[...$order,'month'=>'2026-02'],$entry,'period');
$check('Status mismatch',[...$order,'state'=>'Kargoda'],$entry,'status');
echo "Trendyol settlement reconciliation OK\n";

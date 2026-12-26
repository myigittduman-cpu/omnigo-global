<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,FinanceRefundsReport,RecentOrderSchema,TrendyolReconciliation};

function verifyRefund(bool $valid,string $name):void
{
    if(!$valid)throw new RuntimeException($name);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
RecentOrderSchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'Store A'),(2,'Store B')");
$created='2026-01-01T10:00:00Z';
foreach([1,2] as $company){
    $db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(?,'channels',?,?)",[
        $company,json_encode(['name'=>'Trendyol','status'=>'active','selected'=>true],JSON_THROW_ON_ERROR),$created,
    ]);
}
$order=['externalId'=>'TR-1','createdAt'=>$created,'orders'=>1,'grossCents'=>689000,'returnCents'=>689000,'cancelCents'=>0,
    'refundsVerified'=>true,'trendyolSettlementRefund'=>['version'=>1,'lineId'=>'L1','amountCents'=>689000,
        'originalCents'=>699000,'couponCancelCents'=>10000,'transactionDate'=>strtotime('2026-01-02T21:20:00Z')*1000],
    'products'=>[['lineId'=>'L1','quantity'=>1,'title'=>'Private','shippingState'=>'delivered','grossCents'=>689000,
        'cancelledQuantity'=>0,'refundedQuantity'=>1,'returnCents'=>689000,'netCents'=>0,'netQuantity'=>0]]];
verifyRefund(TrendyolReconciliation::matchesSettlement(['reference'=>'TR-1','money'=>[689000,0,0,1],'deliveredLineId'=>'L1'],$order),'Audit evidence');
$db->run("INSERT INTO recent_orders(company_id,provider,external_id,payload,updated) VALUES(1,'trendyol','TR-1','{}',?)",[$created]);
$report=new FinanceRefundsReport($db);
$filters=['from'=>'2026-01-03','to'=>'2026-01-03','channel'=>'Trendyol'];
$save=static function(array $value)use($db):void{
    $db->run('UPDATE recent_orders SET payload=? WHERE company_id=1',[json_encode($value,JSON_THROW_ON_ERROR)]);
};
$save($order);
$result=$report->read(1,$filters);
$row=$result['rows'][0];
verifyRefund($result['total']===1&&$row['state']==='completed'&&$row['claimId']==='order:TR-1:L1'
    &&$row['source']==='Finans hareketi'&&$row['eventDate']==='2026-01-03'&&$row['amountCents']===689000,'Verified dated settlement');
verifyRefund($result['coverage'][0]['state']==='partial'&&$result['coverage'][0]['paymentEvidence']===true,'No full coverage assertion');
verifyRefund(!str_contains(json_encode($result,JSON_THROW_ON_ERROR),'Private'),'No product disclosure');
verifyRefund($report->read(2,$filters)['total']===0,'Company isolation');
verifyRefund($report->read(1,[...$filters,'from'=>'2026-01-02','to'=>'2026-01-02'])['total']===0,'Istanbul day filter');
verifyRefund($report->read(1,[...$filters,'orderNumber'=>'TR-2'])['total']===0,'Exact order filter');
foreach([
    'Proof missing'=>['trendyolSettlementRefund'=>null],
    'Different line'=>['trendyolSettlementRefund'=>['lineId'=>'L2']],
    'Unknown verification'=>['refundsVerified'=>false],
    'Incorrect coupon'=>['trendyolSettlementRefund'=>['couponCancelCents'=>10001]],
    'Seconds not milliseconds'=>['trendyolSettlementRefund'=>['transactionDate'=>1767484800]],
    'Before order'=>['trendyolSettlementRefund'=>['transactionDate'=>strtotime('2025-12-01')*1000]],
    'Invalid amount'=>['returnCents'=>688999],
    'Cancelled'=>['cancelCents'=>100],
    'Wrong order'=>['externalId'=>'TR-2'],
    'Multiple products'=>['products'=>[1=>$order['products'][0]]],
    'Line mismatch'=>['products'=>[['netQuantity'=>1]]],
] as $name=>$changes){
    $save(array_replace_recursive($order,$changes));
    $result=$report->read(1,$filters);
    verifyRefund($result['total']===0&&$result['totals']['completedCents']===null,$name);
}
$order['products'][0]['shippingState']='returned';
$save($order);
$result=$report->read(1,[...$filters,'orderNumber'=>'TR-1']);
verifyRefund($result['total']===1&&$result['totals']['completedCents']===689000&&$result['coverage'][0]['undatedCount']===0,'Do not duplicate a returned parcel');
unset($order['trendyolSettlementRefund']);
$save($order);
$result=$report->read(1,[...$filters,'orderNumber'=>'TR-1']);
verifyRefund($result['total']===1&&$result['rows'][0]['state']==='unknown'&&$result['totals']['completedCents']===null,'Shipping alone is not repayment');
echo "Trendyol financial refund evidence passed.\n";

<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{Database,FinanceRefundsReport,FinanceSchema,FinanceStore,PazaramaCommissionStore,PazaramaReturnProjection,RecentOrderSchema};

function checkRefund(bool $ok,string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
RecentOrderSchema::install($db);
FinanceSchema::install($db);
$db->run("INSERT INTO companies VALUES (1,'Bir'),(2,'İki')");
$line=['orderItemId'=>'00000000-0000-0000-0000-000000000002','orderItemStatus'=>8,'quantity'=>1,
    'totalPrice'=>['value'=>125,'valueInt'=>12500,'currency'=>'TL'],
    'orderItemStatusHistory'=>[['historyStatus'=>3,'historyCreatedDate'=>'2026-11-02T12:00:02.01+03:00'],
        ['historyStatus'=>8,'historyCreatedDate'=>'2026-11-10T12:30:00.123+03:00']]];
$order=['orderId'=>'00000000-0000-0000-0000-000000000001','orderNumber'=>123456789,'orderDate'=>'2026-11-02 12:00',
    'orderAmount'=>125,'currency'=>'TL','items'=>[$line]];
$scan=['from'=>'2026-11-01','through'=>'2026-11-30','returnVersion'=>1];
PazaramaReturnProjection::append($scan,[$order]);
$state=['scan'=>$scan];
PazaramaReturnProjection::complete($state);
unset($state['scan']);
foreach ([1,2] as $company) {
    foreach (['integration_pazarama'=>[],'sync_pazarama'=>$state,'channels'=>['name'=>'Pazarama','selected'=>true,'status'=>'active']] as $kind=>$data) {
        $db->run('INSERT INTO records(company_id,kind,payload,updated) VALUES(?,?,?,?)',[$company,$kind,json_encode($data,JSON_THROW_ON_ERROR),gmdate('c')]);
    }
}
$finance=new FinanceStore($db);
$provider=PazaramaCommissionStore::PROVIDER;
$key=hash('sha256','123456789');
$version=(new PazaramaCommissionStore($db))->sourceVersion(1);
$publish=static function(array $events)use($finance,$provider,$key,$version):void {
    $finance->writeState(1,$provider,['published'=>['sourceVersion'=>$version,'from'=>'2026-11-01','to'=>'2026-11-30',
        'refundEvents'=>[$key=>$events]]],$finance->state(1,$provider));
};
$read=static fn(int $company):array=>(new FinanceRefundsReport($db))->read($company,['channel'=>'Pazarama','from'=>'2026-11-01','to'=>'2026-11-30']);
$event=['date'=>'2026-11-12','amountCents'=>12500];
$publish([$event]);
$report=$read(1);
$row=$report['rows'][0];
checkRefund($row['dateKind']==='movement'&&$row['movementCents']===12500&&$row['eventDate']==='2026-11-12','exact posting');
checkRefund($row['amountCents']===null&&$report['totals']['completedCents']===null&&!str_contains(json_encode($report),$key),'not repayment');
checkRefund($read(2)['rows'][0]['dateKind']==='status'&&$read(2)['rows'][0]['eventDate']==='2026-11-10','company isolation');
foreach ([[$event,$event],[[...$event,'amountCents'=>12499]],[[...$event,'date'=>'2026-10-30']]] as $events) {
    $publish($events);
    checkRefund($read(1)['rows'][0]['dateKind']==='status','ambiguous evidence');
}
$publish([$event]);
$db->run("UPDATE records SET version=version+1 WHERE company_id=1 AND kind='integration_pazarama'");
checkRefund($read(1)['rows'][0]['dateKind']==='status','stale connection');
foreach ([[[...$line,'quantity'=>2]],[$line,$line]] as $lines) {
    $scan=[];
    PazaramaReturnProjection::append($scan,[[...$order,'items'=>$lines]]);
    checkRefund(empty($scan['returnEvidence']),'multi-item');
}
foreach (['2026-11-01T11:00:00+03:00','invalid','2099-01-01T00:00:00+03:00'] as $bad) {
    $scan=[];
    $order['items'][0]['orderItemStatusHistory'][1]['historyCreatedDate']=$bad;
    PazaramaReturnProjection::append($scan,[$order]);
    checkRefund($scan['returnItems'][0]['updatedAt']===null,'invalid history');
}
echo "Pazarama refund movements OK\n";

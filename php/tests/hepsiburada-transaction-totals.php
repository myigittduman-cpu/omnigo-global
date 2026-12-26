<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,FinanceSchema,FinanceStore,IntegrationVault,FinanceClient,Repository,UpcomingPayoutAdapter};

function verify(bool $ok,string $message):void
{
    if(!$ok)throw new RuntimeException($message);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$schema=file_get_contents(__DIR__.'/schema.sqlite.sql');
if($schema===false)throw new RuntimeException('Missing test schema');
$db->pdo->exec($schema);
FinanceSchema::install($db);
$company=(new Repository($db))->createCompany('VİZYONA');
$key=tempnam(sys_get_temp_dir(),'hb-totals');
if($key===false)throw new RuntimeException('Cannot create a temporary test key');
try{
    if(file_put_contents($key,random_bytes(32))!==32)throw new RuntimeException('Cannot write a temporary test key');
    $vault=new IntegrationVault($db,$key);
    $merchant='00000000-0000-0000-0000-000000000010';
    $vault->save($company,['enabled'=>true,'merchantId'=>$merchant,'username'=>$merchant,
        'serviceKey'=>'test','userAgent'=>'example_dev'],'hepsiburada');
    $store=new FinanceStore($db);
    $state=static fn()=>json_decode($store->state($company,'upcoming_hepsiburada')['payload'],true,64,JSON_THROW_ON_ERROR);
    $today=new DateTimeImmutable('today',new DateTimeZone('Europe/Istanbul'));
    $tuesday=$today->modify('+'.((9-(int)$today->format('N'))%7).' days');
    $date=$tuesday->modify('-6 days')->format('Y-m-d');
    $due=$tuesday->format('Y-m-d');
    $row=static fn(string $id,string $type,int $amount,string $status='Paid'):array=>[
        'merchantId'=>$merchant,'id'=>$id,'transactionType'=>$type,'status'=>$status,'isIncome'=>$amount>=0,
        'dueDate'=>$date.'T00:00:00','paymentDate'=>$status==='Paid'?$due.'T00:00:00':null,
        'amount'=>['value'=>$amount,'currencyCode'=>'TRY'],
    ];
    $rows=[$row('principal','Payment',100),$row('commission','Commission',-20),$row('transfer','TotalPayment',-80),
        $row('refund','Refund',-15),$row('tax','Stoppage',-2),$row('tax-credit','StoppageRefund',1),
        $row('future','Payment',180,'WillBePaid'),$row('fee','Commission',-30,'WillBePaid'),
        $row('other','Unknown text',-7),$row('other2','Unknown identifier',8),
        [...$row('bad','Commission',-10),'isIncome'=>true],$row('commission','Commission',-20)];
    for($i=0;$i<100;$i++)$rows[]=$row('fee-'.$i,'ProcessingFeeExpense',-1);
    $past=$today->modify('-12 days')->format('Y-m-d');
    $transfer=[...$row('past','TotalPayment',-95),'isIncome'=>true,'dueDate'=>$past.'T12:00:00+03:00'];
    $reader=new FinanceClient(static function(string $method,string $url)use(&$rows,$date,$past,$transfer):array{
        parse_str(parse_url($url,PHP_URL_QUERY),$query);
        $data=$query['DueDateStart']<=$date&&$query['DueDateEnd']>=$date?$rows:[];
        if($query['DueDateStart']<=$past&&$query['DueDateEnd']>=$past)$data[]=$transfer;
        return ['status'=>200,'body'=>json_encode(['count'=>count($data),
            'items'=>array_slice($data,(int)$query['Offset'],100)],JSON_THROW_ON_ERROR)];
    });
    $adapter=new UpcomingPayoutAdapter($db,$vault,provider:'hepsiburada',finance:$reader);
    $step=static fn()=>$adapter->syncReadOnly($company,time()+10);
    $step();
    verify(!isset($state()['published']),'Incomplete page published');
    $step();
    verify(!isset($state()['published']),'Incomplete window published');
    $step();
    $published=$state()['published'];
    verify($published['days']===[$due=>15000],'Paid or duplicate items entered Tuesday forecast');
    $totals=$published['transactionTotals'];
    verify($totals['from']===$date&&$totals['to']===$tuesday->modify('+5 weeks')->format('Y-m-d'),'Date coverage');
    verify($totals['skipped']===2,'Invalid paid details were not excluded');
    $paid=$totals['days'][$date]['Paid'];
    verify($paid['ProcessingFeeExpense']===['amountCents'=>-10000,'count'=>100],'Cross-page total');
    verify($paid['Payment']['amountCents']===10000&&$paid['Refund']['amountCents']===-1500
        &&$paid['Commission']['amountCents']===-2000&&$paid['TotalPayment']['amountCents']===-8000,'Transfer mixing');
    verify($paid['Stoppage']['amountCents']===-200&&$paid['StoppageRefund']['amountCents']===100,'Tax mixing');
    verify($paid['unknown']['income']['amountCents']===800&&$paid['unknown']['expense']['amountCents']===-700,'Unknown signs');
    verify($totals['days'][$date]['WillBePaid']['Commission']['amountCents']===-3000,'Paid and pending combined');
    $json=json_encode($published,JSON_THROW_ON_ERROR);
    foreach([$merchant,'Unknown text','principal',hash('sha256','commission')] as $forbidden){
        verify(!str_contains($json,$forbidden),'Raw metadata escaped');
    }
    $step();$step();$step();
    verify($state()['history']['days'][$past]['Paid']['TotalPayment']['amountCents']===-9500,'Seller transfer missing');
    verify($state()['published']['days']===[$due=>15000],'Historical transfer affected forecast');
    $report=(new \Omnigo\FinanceMovementBreakdown($db))->read($company,['Hepsiburada'],$past,$past);
    verify(array_column($report,'amountCents')===[-9500],'History report missing or duplicated');
    verify($state()['published']['transactionTotals']===$totals,'Repeated snapshot accumulated');
    verify(!$db->one("SELECT id FROM records WHERE kind='payments'"),'Manual payments changed');
    echo "Hepsiburada statement totals OK\n";
}finally{
    unlink($key);
}

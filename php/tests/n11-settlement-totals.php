<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,FinanceSchema,FinanceStore,IntegrationVault,N11FinanceClient,N11SettlementPage,
    Repository,SyncFailure,UpcomingPayoutAdapter};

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
$key=tempnam(sys_get_temp_dir(),'n11-totals');
if($key===false)throw new RuntimeException('Cannot create a temporary test key');
try{
    if(file_put_contents($key,random_bytes(32))!==32)throw new RuntimeException('Cannot write a temporary test key');
    $vault=new IntegrationVault($db,$key);
    $vault->save($company,['enabled'=>true,'apiKey'=>'test','apiSecret'=>'test'],'n11');
    $store=new FinanceStore($db);
    $state=static fn()=>json_decode($store->state($company,'upcoming_n11')['payload'],true,64,JSON_THROW_ON_ERROR);
    $today=new DateTimeImmutable('today',new DateTimeZone('Europe/Istanbul'));
    $date=$today->modify('first day of last month')->format('Y-m-d');
    $due=$today->modify('+3 days')->format('Y-m-d');
    $row=['settlementDate'=>$date,'remittanceDate'=>$due,'paymentAmount'=>'12.15','deductionAmount'=>'2.05',
        'settlementAmount'=>'10.10','status'=>'Wait_Remittance'];
    $other=[...$row,'paymentAmount'=>'21.70','deductionAmount'=>'4.15','settlementAmount'=>'17.55'];
    $rows=[$row,$other,[...$row,'status'=>'Success','remittanceDate'=>$date],
        [...$other,'status'=>'NotConfirmed','remittanceDate'=>'']];
    $reader=new N11FinanceClient(static function(string $url,string $xml)use(&$rows,$date):array{
        $page=str_contains($xml,"<startDate>$date</startDate>")?$rows:[];
        $count=count($page);
        $pages=$count?1:0;
        $body='<Envelope><Body><GetSettlementListResponse><result><status>success</status></result><settlementListData>'
            ."<metadata><currentPage>0</currentPage><pageSize>100</pageSize><totalCount>$count</totalCount><pageCount>$pages</pageCount></metadata>";
        foreach($page as $record){
            $body.='<settlementList>';
            foreach($record as $name=>$value)$body.="<{$name}>{$value}</{$name}>";
            $body.='</settlementList>';
        }
        return ['status'=>200,'body'=>$body.'</settlementListData></GetSettlementListResponse></Body></Envelope>'];
    });
    $adapter=new UpcomingPayoutAdapter($db,$vault,$reader);
    $step=static fn()=>$adapter->syncReadOnly($company,time()+10);
    $finish=static function()use($step,$state):array{
        for($i=0;$i<6;$i++){
            $step();
            $current=$state();
            if(!isset($current['scan']))return $current['published'];
        }
        throw new RuntimeException('Scan did not finish');
    };
    $step();
    verify(!isset($state()['published']),'An incomplete scan must stay private');
    $published=$finish();
    $totals=$published['settlementTotals'];
    verify($totals['version']===1&&$totals['from']===$date
        &&$totals['to']===$today->modify('last day of +2 months')->format('Y-m-d'),'Incorrect settlement window');
    verify($published['days']===[$due=>2765],'Only future confirmed amounts enter the calendar');
    verify(array_keys($totals['days'])===[$date],'Group by settlement date');
    $day=$totals['days'][$date];
    verify($day['pending']===['paymentCents'=>3385,'deductionCents'=>620,'netCents'=>2765],'Installment totals');
    verify($day['sent']===['paymentCents'=>1215,'deductionCents'=>205,'netCents'=>1010],'Sent totals');
    verify($day['estimated']===['paymentCents'=>2170,'deductionCents'=>415,'netCents'=>1755],'Unconfirmed totals');
    $rows[]=$row;
    try{$step();throw new RuntimeException('Duplicate accepted');}
    catch(SyncFailure $error){verify($error->httpStatus===409,'Expected duplicate rejection');}
    verify($state()['published']===$published,'Duplicate changed the last verified snapshot');
    array_pop($rows);
    verify($finish()['settlementTotals']===$totals,'Repeated scans may not accumulate');
    $step();
    $old=$state();
    unset($old['scan']['settlements']);
    $store->writeState($company,'upcoming_n11',$old,$store->state($company,'upcoming_n11'));
    $legacy=$finish();
    verify(!isset($legacy['settlementTotals'])&&$legacy['days']===$published['days'],'Legacy scan invented components');
    $rows=[];
    verify($finish()['settlementTotals']['days']===[],'Empty complete window retained stale data');
    verify(!$db->one("SELECT id FROM records WHERE kind='payments'"),'Manual payments changed');
    echo "n11 settlement totals OK\n";
}finally{
    unlink($key);
}

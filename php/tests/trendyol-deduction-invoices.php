<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{SyncFailure,TrendyolDeductionInvoices as Ledger};
$scan=Ledger::start(1798144560);
$entry=['currency'=>'TRY','affiliate'=>'TRENDYOLTR','sellerId'=>12,'id'=>'1','transactionDate'=>$scan['start']+12000,
 'commissionInvoiceSerialNumber'=>'F1','transactionType'=>'Tedarik Edememe','credit'=>0,'debt'=>300];
$reply=['page'=>0,'totalElements'=>2,'totalPages'=>1,'size'=>500,'content'=>[$entry,[...$entry,'id'=>'2','transactionType'=>'Komisyon Faturası','debt'=>405]]];
foreach([['currency'=>'USD'],['sellerId'=>13],['id'=>'2'],['transactionDate'=>0]] as $bad){
    try{Ledger::collect($scan,[...$reply,'content'=>[[...$entry,...$bad],$reply['content'][1]]],'12');throw new RuntimeException('Invalid invoice');}
    catch(SyncFailure){}
}
$scan=Ledger::collect($scan,$reply,'12');
for($i=0;$i<2;$i++)$scan=Ledger::collect($scan,['page'=>0,'size'=>500,'totalElements'=>0,'totalPages'=>0,'content'=>[]],'12');
$result=Ledger::report(['deductions'=>$scan],'2026-11-01','2026-12-31');
if($scan['page']!==null||$result['penalties']!==30000||count($result['items'])!==2||$result['items'][0]['order']!=='')throw new RuntimeException('Invoice coverage');
if(isset($result['items'][0]['doc']))throw new RuntimeException('Document visibility');
$admin=Ledger::report(['deductions'=>$scan],'2026-11-01','2026-12-31',true);
if($admin['items'][0]['doc']!=='F1')throw new RuntimeException('Admin document');
echo 'Trendyol invoices OK'.PHP_EOL;

<?php
declare(strict_types=1);require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,FinanceSchema,IntegrationVault,QuestionReadTransport,SyncFailure,TrendyolPaymentOrderSync,TrendyolPayoutReadClient};
function check(bool $v,string $label):void{if(!$v)throw new RuntimeException($label);}
$row=['id'=>112360,'status'=>'PAID','amount'=>'8754732.06','payoutDate'=>1793566800000,'paymentType'=>'PAYMENT','sellerId'=>123456,'regionCode'=>'TR'];
$page=['page'=>0,'size'=>10,'totalPages'=>1,'totalElements'=>1,'content'=>[$row]];
$result=TrendyolPayoutReadClient::parse($page,'123456',0);check($result['entries'][0]['netCents']===875473206&&$result['entries'][0]['expectedDate']==='2026-11-02'&&$result['cursor']===null,'Kuruş ve Türkiye tarihi');
foreach([[...$row,'sellerId'=>7],[...$row,'regionCode'=>'AZ'],[...$row,'amount'=>-1],[...$row,'status'=>'PENDING']] as $invalid){try{TrendyolPayoutReadClient::parse([...$page,'content'=>[$invalid]],'123456',0);throw new RuntimeException('Geçersiz kaynak kabul edildi');}catch(SyncFailure){}}
try{TrendyolPayoutReadClient::parse([...$page,'totalElements'=>2],'123456',0);throw new RuntimeException('Yarım sayfa kabul edildi');}catch(SyncFailure){}
check(TrendyolPayoutReadClient::parse([...$page,'totalPages'=>0,'totalElements'=>0,'content'=>[]],'123456',0)['entries']===[],'Doğrulanmış boş yanıt');
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
FinanceSchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'Test A'),(2,'Test B')");
$key=tempnam(sys_get_temp_dir(),'trendyol-payments-');
file_put_contents($key,random_bytes(32));
try{
 $vault=new IntegrationVault($db,$key);
 $config=['enabled'=>true,'supplierId'=>'123456','apiKey'=>'test-key','apiSecret'=>'test-secret'];
 $vault->save(1,$config,'trendyol');
 $calls=0;
 $client=new TrendyolPayoutReadClient(new QuestionReadTransport(function(string $url)use(&$calls,$row):array{
  parse_str((string)parse_url($url,PHP_URL_QUERY),$query);
  check((int)$query['page']===$calls,'Ödeme emirleri sırayla okunur');
  $count=$calls++===0?10:1;
  $entries=[];for($i=0;$i<$count;$i++)$entries[]=[...$row,'id'=>$row['id']+10*(int)$query['page']+$i];
  return ['status'=>200,'body'=>json_encode(['page'=>(int)$query['page'],'size'=>10,'totalPages'=>2,'totalElements'=>11,'content'=>$entries])];
 }));
 $sync=new TrendyolPaymentOrderSync($db,$vault,$client);
 $sync->syncReadOnly(1,time()+20);
 check(TrendyolPaymentOrderSync::latest($db,1)===null,'Yarım tarama yayımlanmaz');
 $sync->syncReadOnly(1,time()+20);
 check(count(TrendyolPaymentOrderSync::latest($db,1)['items'])===11,'Tam tarama bir kez yayımlanır');
 check(TrendyolPaymentOrderSync::latest($db,2)===null,'Başka mağaza ödeme emirlerini göremez');
 $sale=['id'=>111,'transactionType'=>'Satış','sellerId'=>123456,'affiliate'=>'TRENDYOLTR',
    'currency'=>'TRY','credit'=>'449.99','debt'=>0,'commissionAmount'=>'67.4985','sellerRevenue'=>'382.4915',
    'transactionDate'=>(time()-86400)*1000,'paymentDate'=>(time()+86400)*1000];
 $sales=['page'=>0,'size'=>500,'totalPages'=>1,'totalElements'=>4,'content'=>[]];
 for($i=0;$i<4;$i++)$sales['content'][]=[...$sale,'id'=>111+$i];
 $reader=new TrendyolPayoutReadClient(new QuestionReadTransport(function(string $url)use(&$sales):array{
    parse_str((string)parse_url($url,PHP_URL_QUERY),$q);
    check(str_contains($url,'/sellers/123456/settlements?')&&$q['transactionType']==='Sale'
        &&$q['endDate']-$q['startDate']<15*86400000,'Salt okunur satış hareketi');
    return ['status'=>200,'body'=>json_encode($sales)];
 }));
 (new TrendyolPaymentOrderSync($db,$vault,$reader))->syncReadOnly(1,time()+20);
 $pub=TrendyolPaymentOrderSync::latest($db,1);
 $report=TrendyolPaymentOrderSync::earnings($pub,'2000-01-01','2100-01-01');
 check(count($report)===1&&$report[0]['amountCents']===152997&&str_contains($report[0]['status'],'En erken vade'),'Gün sonunda yuvarlama ve vade');
 check(count($pub['items'])===11&&TrendyolPaymentOrderSync::earnings($pub,'2000-01-01','2001-01-01')===[],'Ödeme emirleri ve dönem korunmalı');
 check(!TrendyolPaymentOrderSync::currentEarnings([...$pub,'earningsCheckedAt'=>gmdate('c',time()-7300)]),'Eski kazanç gösterilmemeli');
 $store=new Omnigo\FinanceStore($db);
 $baseline=json_decode($store->state(1,'trendyol_paid_orders')['payload'],true,64,JSON_THROW_ON_ERROR);
 $historyState=$baseline;
 unset($historyState['invoiceScan']);
 $historyState['published']['earnings']=[];
 $historyState['historyScan']['seen']=[];
 $store->writeState(1,'trendyol_paid_orders',$historyState,$store->state(1,'trendyol_paid_orders'));
 $historyCalls=0;
 $historyReader=new TrendyolPayoutReadClient(new QuestionReadTransport(function(string $url)use(&$historyCalls,$sale,$pub):array{
     parse_str((string)parse_url($url,PHP_URL_QUERY),$query);
     $through=$pub['earningsFrom']-$historyCalls*14*86400000-1;
     $from=$through+1-14*86400000;
     check((int)$query['startDate']===$from&&(int)$query['endDate']===$through,'History window boundary');
     $content=$historyCalls++===0?[]:[[...$sale,'id'=>779,'transactionDate'=>$from,'paymentDate'=>null]];
     return ['status'=>200,'body'=>json_encode(['page'=>0,'totalElements'=>count($content),'totalPages'=>count($content),'size'=>500,'content'=>$content])];
 }));
 $historyJob=new TrendyolPaymentOrderSync($db,$vault,$historyReader);
 $historyJob->syncReadOnly(1,time()+20);
 check(!TrendyolPaymentOrderSync::currentHistory(TrendyolPaymentOrderSync::latest($db,1)),'Incomplete history must remain private');
 $historyJob->syncReadOnly(1,time()+20);
 $historyPub=TrendyolPaymentOrderSync::latest($db,1);
 $historyReport=TrendyolPaymentOrderSync::earnings($historyPub,'2000-01-01','2100-01-01');
 check(TrendyolPaymentOrderSync::currentHistory($historyPub)&&count($historyReport)===1
     &&$historyReport[0]['amountCents']===38249&&$historyPub['items']===$pub['items'],'Recover old earnings without changing payment orders');
 check(!TrendyolPaymentOrderSync::currentHistory([...$historyPub,'earningsFrom'=>$pub['earningsFrom']+86400000]),'Do not show shifted history');
 $historyPub['earningsHistory']['checkedAt']=time()-7300;
 check(!TrendyolPaymentOrderSync::currentHistory($historyPub),'Do not show stale history');
 $store->writeState(1,'trendyol_paid_orders',$baseline,$store->state(1,'trendyol_paid_orders'));
 $before=$store->state(1,'trendyol_paid_orders');
 $state=json_decode($before['payload'],true,64,JSON_THROW_ON_ERROR);
 unset($state['published']['earnings'],$state['published']['earningsCheckedAt']);
 $state['draft']=['page'=>8,'connection'=>$pub['connection'],'startedAt'=>time(),'items'=>[]];
 $store->writeState(1,'trendyol_paid_orders',$state,$before);
 $parallel=new TrendyolPaymentOrderSync($db,$vault,$reader);
 $parallel->syncReadOnly(1,time()+20);
 $updated=json_decode($store->state(1,'trendyol_paid_orders')['payload'],true,64,JSON_THROW_ON_ERROR);
 check($updated['draft']['page']===8&&$parallel->nextDelay()===60&&$updated['published']['earnings']===$pub['earnings'],'Refresh earnings without resetting or delaying payment pagination');
 $deductions=new TrendyolPayoutReadClient(new QuestionReadTransport(function(string $url):array{
    check(str_contains($url,'/otherfinancials?')&&str_contains($url,'transactionType=DeductionInvoices'),'Invoice resource');
    return ['status'=>200,'body'=>json_encode(['page'=>0,'totalElements'=>0,'totalPages'=>0,'size'=>500,'content'=>[]])];
 }));
 for($i=0;$i<3;$i++){
    $job=new TrendyolPaymentOrderSync($db,$vault,$deductions);
    $job->syncReadOnly(1,time()+20);
    check($job->nextDelay()===60,'Invoice scan must not postpone the payment draft');
 }
 $snap=json_decode($store->state(1,'trendyol_paid_orders')['payload'],true);
 check($snap['draft']['page']===8&&isset($snap['published']['deductions'])&&!isset($snap['invoiceScan']),'Invoice bootstrap preserves pagination');
 $scan=['from'=>(time()-2*86400)*1000,'until'=>time()*1000,'page'=>0,'days'=>[],'seen'=>[]];
 foreach([['sellerId'=>99],['commissionAmount'=>1],['id'=>112],['transactionType'=>'Return'],['currency'=>'EUR'],['affiliate'=>'TRENDYOLAZ']] as $bad){
    $sales['content'][0]=[...$sale,...$bad];
    try{$reader->sales($config,$scan,time()+10);throw new RuntimeException('Hatalı hareket kabul edildi');}catch(SyncFailure){}
 }
 check(!$db->one("SELECT id FROM records WHERE kind='payments'"),'Banka tahsilatı veya manuel ödeme kaydı oluşmaz');
 Omnigo\AccountSettingsSchema::install($db);
 Omnigo\ProfitabilitySchema::install($db);
 $db->run("INSERT INTO profitability_orders VALUES(1,'trendyol','a','123',100),(2,'trendyol','b','456',100),(1,'trendyol','c','789',2100000000)");
 $snap['published']['deductions']['items']=[['date'=>'2026-12-16','doc'=>'F1','type'=>'Tedarik Edememe','amount'=>30000,'order'=>'']];
 $store->writeState(1,'trendyol_paid_orders',$snap,$store->state(1,'trendyol_paid_orders'));
 $links=new Omnigo\InvoiceOrderLinks($db,Omnigo\DeliveryCipher::withKey(random_bytes(32)));
 $admin=['role'=>'admin','id'=>1];
 $target=$links->resolve(1,$snap['published'],true)['deductions']['items'][0]['target'];
 foreach([[['role'=>'client'],1,'123',403],[$admin,2,'123',409],[$admin,1,'456',422],[$admin,1,'789',422]] as [$actor,$company,$order,$code]){
    try{$links->save($actor,$company,$target+['order'=>$order]);throw new RuntimeException('Invalid match');}
    catch(Omnigo\HttpError $e){check($e->getCode()===$code,'Expected denial');}
 }
 $links->save($admin,1,$target+['order'=>'123']);
 $linked=$links->resolve(1,$snap['published'],false)['deductions']['items'][0];
 check($linked['order']==='123'&&!isset($linked['target']),'No client write reference');
 try{$links->save($admin,1,$target+['order'=>'']);throw new RuntimeException('Stale write');}
 catch(Omnigo\HttpError $e){check($e->getCode()===409,'Version');}
 $links->save($admin,1,[...$target,'version'=>1,'order'=>'']);
 check(!$links->resolve(1,$snap['published'],true)['deductions']['items'][0]['manual'],'Unlink');
 // Simulate a 62-page feed with one minute or more between scheduled runs.
 $pages=[];
 $large=new TrendyolPaymentOrderSync($db,$vault,new TrendyolPayoutReadClient(new QuestionReadTransport(
    function(string $url)use(&$pages,$row):array{
        check(str_contains($url,'/payment-order?'),'Unexpected ledger during large feed test');
        parse_str((string)parse_url($url,PHP_URL_QUERY),$query);
        $page=(int)$query['page'];
        $pages[]=$page;
        $entries=[];
        for($i=0;$i<10;$i++)$entries[]=[...$row,'id'=>10000+10*$page+$i];
        return ['status'=>200,'body'=>json_encode(['page'=>$page,'size'=>10,'totalPages'=>62,'totalElements'=>620,'content'=>$entries])];
    })));
 $store->writeState(1,'trendyol_paid_orders',['published'=>$snap['published']],$store->state(1,'trendyol_paid_orders'));
 for($page=0;$page<61;$page++)$large->syncReadOnly(1,time()+15);
 $progress=json_decode($store->state(1,'trendyol_paid_orders')['payload'],true,64,JSON_THROW_ON_ERROR);
 check(isset($progress['draft']['advancedAt'])&&count($progress['published']['items'])===11,'A partial feed must retain the previous report');
 $progress['draft']['startedAt']=time()-4500;
 $store->writeState(1,'trendyol_paid_orders',$progress,$store->state(1,'trendyol_paid_orders'));
 $large->syncReadOnly(1,time()+15);
 check($pages===range(0,61)&&count(TrendyolPaymentOrderSync::latest($db,1)['items'])===620,'An advancing long payment feed must finish');
 foreach([[4500,1000],[20000,0]] as [$age,$idle]){
    $progress['draft']['startedAt']=time()-$age;
    $progress['draft']['advancedAt']=time()-$idle;
    $store->writeState(1,'trendyol_paid_orders',$progress,$store->state(1,'trendyol_paid_orders'));
    $large->syncReadOnly(1,time()+15);
    check(end($pages)===0,'Stalled or expired feeds must restart from the first page');
 }
 $vault->save(1,[...$config,'apiSecret'=>'changed-secret'],'trendyol');
 check(TrendyolPaymentOrderSync::latest($db,1)===null,'Önceki API bağlantısının sonucu yeni bağlantıya taşınmaz');
}finally{unlink($key);}
echo "Trendyol hakediş okuması: resmî ödeme emri, sayfalama, satıcı, bölge, kuruş ve tarih doğrulandı.\n";

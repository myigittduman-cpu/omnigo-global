<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,Repository,FinanceSchema,NotificationSchema,PushSchema,UpcomingPayoutReviewStore,UpcomingPaymentReceipt,PaymentCalendar,HttpError};
function check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
function denied(int $code,callable $run):void{try{$run();throw new RuntimeException('Geçersiz işlem kabul edildi.');}catch(HttpError $e){check($e->getCode()===$code,$e->getMessage());}}
$db=new Database(['dsn'=>'sqlite::memory:']);$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
FinanceSchema::install($db);NotificationSchema::migrate($db);PushSchema::install($db);UpcomingPayoutReviewStore::install($db);
$repo=new Repository($db);$company=$repo->createCompany('Bir',['Koçtaş']);$other=$repo->createCompany('İki',['Koçtaş']);
$db->run("INSERT INTO users VALUES(1,'admin@example.test','Yönetici','hash','admin',NULL)");
$actor=['id'=>1,'name'=>'Yönetici','role'=>'admin'];$today=(new DateTimeImmutable('today',new DateTimeZone('Europe/Istanbul')))->format('Y-m-d');$day=(new DateTimeImmutable($today))->modify('+1 day')->format('Y-m-d');
$row=['id'=>'panel:Koçtaş:'.$day,'channel'=>'Koçtaş','date'=>$day,'amountCents'=>8603038,'source'=>'marketplace_panel','verification'=>'estimated'];
$reviews=new UpcomingPayoutReviewStore($db);$reviews->observe($company,['today'=>$today,'items'=>[$row],'settled'=>[]]);$reviews->observe($other,['today'=>$today,'items'=>[$row],'settled'=>[]]);
$calendar=new PaymentCalendar($db);$read=fn($id)=>$calendar->report($actor,$id,$today,$today,'all',true)['upcoming']['periodItems'][0];
$service=new UpcomingPaymentReceipt($db);$input=['id'=>$row['id'],'revision'=>$read($company)['receiptRevision'],'actualCents'=>8603038,'paidDate'=>$today];
denied(403,fn()=>$service->approve(['role'=>'client','id'=>2,'name'=>'Müşteri'],$company,$input));
denied(409,fn()=>$service->approve($actor,$company,[...$input,'revision'=>'stale']));
denied(400,fn()=>$service->approve($actor,$company,[...$input,'paidDate'=>'2026-02-30']));
$saved=$service->approve($actor,$company,$input);
check($saved['status']==='paid'&&!empty($saved['paymentApproval']['at'])&&$saved['actualCents']===8603038,'Satır hesaba geçti olarak onaylanmalı.');
$after=$calendar->report($actor,$company,$today,$today,'all',true);
check($after['summary']['receivedCents']===8603038&&$after['upcoming']['paidThisMonthCents']===8603038,'Onay aynı ödeme döneminin hesabına geçen toplamını güncellemeli.');
check($after['upcoming']['remainingCents']===0&&count($after['upcoming']['periodItems'])===1&&!empty($after['upcoming']['periodItems'][0]['paymentApproval']['at']),'Ödenen satır yeşil tik için görünür kalmalı, beklenen toplama eklenmemeli.');
$period=$calendar->report($actor,$company,$today,$today,'all',true,periodStart:$day);
check(count($period['upcoming']['periodItems'])===1&&!empty($period['upcoming']['periodItems'][0]['paymentApproval']['at']),'Dönem filtresi onaylı satırı gizlememeli.');
$counts=fn()=>[$db->one("SELECT COUNT(*) n FROM records WHERE kind='payments'")['n'],$db->one('SELECT COUNT(*) n FROM audit')['n'],$db->one('SELECT COUNT(*) n FROM order_notifications')['n']];$before=$counts();
check($service->approve($actor,$company,$input)['id']===$saved['id']&&$before===$counts(),'Tekrar onayı ikinci ödeme, toplam veya bildirim üretmemeli.');
denied(409,fn()=>$service->approve($actor,$company,[...$input,'actualCents'=>1]));
denied(409,fn()=>$service->approve($actor,$other,$input));
$otherInput=[...$input,'revision'=>$read($other)['receiptRevision'],'paidDate'=>'2035-12-31'];
$db->pdo->exec("CREATE TRIGGER fail_receipt_notice BEFORE INSERT ON order_notifications BEGIN SELECT RAISE(ABORT,'local-test'); END");$before=$counts();
try{$service->approve($actor,$other,$otherInput);throw new RuntimeException('Bildirim hatası bekleniyordu.');}catch(PDOException){}
check($before===$counts(),'Hata ödeme, onay ve bildirimin tamamını geri almalı.');$db->pdo->exec('DROP TRIGGER fail_receipt_notice');
$future=$service->approve($actor,$other,$otherInput);check($future['paidDate']==='2035-12-31','Yönetici geçerli gelecek tarihini de seçebilmeli.');
$manualCompany=$repo->createCompany('Manuel',['Koçtaş']);
$manual=$repo->save($actor,$manualCompany,'payments',['channel'=>'Koçtaş','expectedDate'=>$day,'expectedCents'=>10000,'status'=>'pending','source'=>'Manuel hakediş tahmini'],null);
$manualInput=['id'=>$manual['id'],'version'=>$manual['version'],'actualCents'=>9500,'paidDate'=>'2001-01-01'];
$done=$service->approve($actor,$manualCompany,$manualInput);
check($done['id']===$manual['id']&&$done['version']===$manual['version']+2,'Manuel kaydın kendisi onaylanmalı; ikinci kayıt oluşmamalı.');
check(count($repo->records($manualCompany,'payments',$actor))===1,'Manuel kayıt sayısı korunmalı.');
$legacy=[...$done,'id'=>999,'expectedDate'=>$day];unset($legacy['upcomingReceiptSource']);
$projected=UpcomingPaymentReceipt::project([$row],[$legacy],['Koçtaş']);
check(count($projected)===1&&$projected[0]['id']==='receipt:999'&&!empty($projected[0]['paymentApproval']['at']),'Ödendi Bildirimi üzerinden daha önce onaylanan ödeme ana tabloda da görünmeli.');
check(count(UpcomingPaymentReceipt::project([$row],[$legacy,[...$legacy,'id'=>1000]],['Koçtaş']))===2,'Aynı gündeki iki ayrı onaylı ödeme birlikte görünmeli.');
$pending=[...$row,'id'=>1001,'source'=>'manual','amountCents'=>25000];
$independent=UpcomingPaymentReceipt::project([$row,$pending],[$legacy],['Koçtaş']);
check(count($independent)===2&&in_array(1001,array_column($independent,'id'),true),'Aynı tarihli bağımsız manuel ödeme, eski onay kaydı yüzünden gizlenmemeli.');
$linked=[...$legacy,'upcomingReceiptSource'=>['id'=>$row['id']]];
$independent=UpcomingPaymentReceipt::project([$row,$pending],[$linked],['Koçtaş']);
check(count($independent)===2&&in_array(1001,array_column($independent,'id'),true),'Kaynağı belirli ödeme yalnız kendi tahminini kaldırmalı.');
$legacy['integration']='marketplace';check(count(UpcomingPaymentReceipt::project([],[$legacy],['Koçtaş']))===0,'Eski aktarım ödeme kaydı güncel hesaba geçmiş ödeme gibi gösterilmemeli.');
$deletion=new \Omnigo\PaymentDeletion($db);
denied(409,fn()=>$deletion->delete($actor,$company,$saved['id'],['version'=>$saved['version']-1]));
$deletion->delete($actor,$company,$saved['id'],['version'=>$saved['version']]);
$deleted=$calendar->report($actor,$company,$today,$today,'all',true);
check($deleted['summary']['receivedCents']===0&&$deleted['upcoming']['periodItems']===[],'Yeşil tikli ödeme silinince toplamdan düşmeli ve kaynak tahmin geri gelmemeli.');
$reviews->observe($company,['today'=>$today,'items'=>[$row],'settled'=>[]]);
check($calendar->report($actor,$company,$today,$today,'all',true)['upcoming']['periodItems']===[],'Sonraki aktarım silinen ödemenin tahminini yeniden görünür yapmamalı.');
$audit=$db->one("SELECT before_value FROM audit WHERE action='Hakediş silindi' AND record_id=?",[$saved['id']]);
check(!empty(json_decode($audit['before_value'],true)['paymentApproval']['at']),'Onay ve tutar silme denetim kaydında korunmalı.');
$oldDay=(new DateTimeImmutable($today))->modify('-40 days')->format('Y-m-d');
$historyCompany=$repo->createCompany('Geçmiş',['Koçtaş']);
$history=$repo->save($actor,$historyCompany,'payments',['channel'=>'Koçtaş','expectedDate'=>$oldDay,'expectedCents'=>123456,'status'=>'pending','source'=>'Geçmiş dönem pazaryeri teyidi','verification'=>'confirmed','verificationSource'=>'Pazaryeri API'],null);
$beforeHistory=$calendar->report($actor,$historyCompany,$today,$today,'all',true,periodStart:$oldDay);
check($beforeHistory['summary']['receivedCents']===0&&!isset($history['paymentApproval']),'Geçmiş kayıt manuel onaydan önce hesaba geçmiş sayılmaz.');
$historyDone=$service->approve($actor,$historyCompany,['id'=>$history['id'],'version'=>$history['version'],'actualCents'=>123456,'paidDate'=>$oldDay]);
check($historyDone['status']==='paid'&&!empty($historyDone['paymentApproval']['at']),'Geçmiş dönemdeki kayıt satırdan onaylanabilir.');
check($calendar->report($actor,$historyCompany,$today,$today,'all',true,periodStart:$oldDay)['summary']['receivedCents']===123456,'Onay ilgili geçmiş dönem toplamına girer.');
$pazaramaCompany=$repo->createCompany('Pazarama test',['Pazarama','n11']);
$reported=$repo->save($actor,$pazaramaCompany,'payments',['channel'=>'Pazarama','expectedDate'=>$day,
    'expectedCents'=>4133778,'status'=>'sent','source'=>'Omnigo girişi'],null);
$repo->save($actor,$pazaramaCompany,'payments',['channel'=>'n11','expectedDate'=>$day,
    'expectedCents'=>50000,'status'=>'sent','source'=>'Omnigo girişi'],null);
$report=$calendar->report($actor,$pazaramaCompany,$day,$day,'all',true,periodStart:'');
check($report['upcoming']['reportedItems']===[['id'=>'reported:'.$reported['id'],'channel'=>'Pazarama','date'=>$day,
    'amountCents'=>4133778,'source'=>'reported']],'Pazarama aktarımı ana tablo ve belge modelinde bir kez görünmeli.');
check($report['summary']['sentCents']===4183778&&$report['upcoming']['remainingCents']===0,'Gösterim bankaya geçen veya beklenen toplamı artırmamalı.');
check($calendar->report($actor,$pazaramaCompany,$day,$day,'n11',true,periodStart:'')['upcoming']['reportedItems']===[],
    'Pazarama aktarımı başka pazaryeri filtresine girmemeli.');
check($calendar->report($actor,$company,$day,$day,'all',true,periodStart:'')['upcoming']['reportedItems']===[],
    'Pazarama aktarımı başka mağazada görünmemeli.');
echo "Satırdan ödeme onayı: toplam, yeşil tik verisi, dönem, tarih serbestliği, idempotans, bildirim, geri alma ve müşteri ayrımı doğrulandı.\n";

<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{CustomerNotificationPolicy,CustomerServiceNotifications,Database,MobilePushMessage,NotificationAudience,OperationalNotifications,Repository,PaymentApproval,PaymentDeletion,PaymentCalendar,NotificationSchema,PushSchema,HttpError,UpcomingPayoutReviewStore};
function check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
function denied(callable $call,int $code):void{try{$call();throw new RuntimeException('İşlem reddedilmedi');}catch(HttpError $e){check($e->getCode()===$code,$e->getMessage());}}
$db=new Database(['dsn'=>'sqlite::memory:']);$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));NotificationSchema::migrate($db);PushSchema::install($db);
$repo=new Repository($db);$company=$repo->createCompany('Örnek A');$other=$repo->createCompany('Örnek B');
$db->run("INSERT INTO users VALUES(1,'admin@example.test','Omnigo','x','admin',NULL),(2,'client@example.test','Müşteri','x','client',?)",[$company]);
$admin=['id'=>1,'name'=>'Omnigo','role'=>'admin'];$client=['id'=>2,'name'=>'Müşteri','role'=>'client'];$approval=new PaymentApproval($db);
$base=['channel'=>'Hepsiburada','expectedDate'=>'2026-11-03','expectedCents'=>100000,'status'=>'pending','source'=>'Elle giriş'];
$pending=$repo->save($admin,$company,'payments',$base,null);
denied(fn()=>$approval->approve($admin,$company,$pending['id'],['version'=>1]),409);
$paid=[...$base,'status'=>'paid','paidDate'=>'2026-11-03','actualCents'=>90000,'confirmation'=>'Banka teyidi','notes'=>'Tutar farkı korunacak'];
$saved=$repo->save($admin,$company,'payments',[...$paid,'paymentApproval'=>['at'=>'forged','userId'=>2]],null);
check(!PaymentApproval::isApproved($saved),'Genel kayıt isteği onay bilgisini üretememeli');
$otherPayment=$repo->save($admin,$other,'payments',$paid,null);
$before=(new PaymentCalendar($db))->report($admin,$company,'2026-11-01','2026-11-30')['summary'];
$notifications=(int)$db->one('SELECT COUNT(*) n FROM order_notifications')['n'];
denied(fn()=>$approval->approve($client,$company,$saved['id'],['version'=>1]),403);
denied(fn()=>$repo->save($client,$company,'payments',$paid,null),403);
denied(fn()=>$repo->save($client,$company,'payments',[...$paid,'version'=>1],$pending['id']),403);
denied(fn()=>$approval->approve($admin,$other,$saved['id'],['version'=>1]),404);
denied(fn()=>$approval->approve($admin,$company,$saved['id'],['version'=>2]),409);
denied(fn()=>$approval->approve($admin,$company,$saved['id'],['version'=>'1']),400);
$done=$approval->approve($admin,$company,$saved['id'],['version'=>1]);
check(PaymentApproval::isApproved($done)&&$done['version']===2&&$done['paymentApproval']['userId']===1,'Onay kullanıcı ve sürümle kaydolmalı');
foreach($paid as $key=>$value)check($done[$key]===$value,'Finansal bilgi değişti: '.$key);
$after=(new PaymentCalendar($db))->report($admin,$company,'2026-11-01','2026-11-30')['summary'];
check($before['receivedCents']===0&&$before['sentCents']===90000&&$after['receivedCents']===90000&&$after['sentCents']===0,'Yalnız onay, aktarım bildirimini hesaba geçen toplamına taşımalı');
check(array_sum($before)===array_sum($after),'Onay aynı tutarı iki kez saymamalı');
check($approval->approve($admin,$company,$saved['id'],['version'=>1])===$done,'Tekrarlanan istek aynı sonucu vermeli');
check((int)$db->one("SELECT COUNT(*) n FROM audit WHERE action='Ödeme onaylandı'")['n']===1,'Onay bir kez denetim kaydına girmeli');
check((int)$db->one('SELECT COUNT(*) n FROM order_notifications')['n']===$notifications+1,'Onay tek bir müşteri bildirimi üretmeli.');
$approvalNotice=$db->one('SELECT * FROM order_notifications ORDER BY id DESC LIMIT 1');
$noticeDetail=(new OperationalNotifications($db))->detail($company,(int)$approvalNotice['id']);
check($noticeDetail['operation']===CustomerServiceNotifications::APPROVED&&$noticeDetail['targetId']===$saved['id']
    &&$noticeDetail['message']==='Hakedişiniz hesaba yattı.'&&$noticeDetail['payoutDate']===$paid['paidDate'],'Onay bildirimi doğru hakedişi ve ödeme tarihini göstermeli.');
check(NotificationAudience::permits([...$client,'company_id'=>$company],$approvalNotice)
    &&CustomerNotificationPolicy::recipient($db,[...$client,'company_id'=>$company],$approvalNotice)
    &&!NotificationAudience::permits($admin,$approvalNotice),'Onay bildirimi yalnızca ilgili mağazanın izinli kullanıcılarına gitmeli.');
$approvalPush=MobilePushMessage::create([],$approvalNotice,'test','client');
check(str_contains($approvalPush['body'],'Hakedişiniz hesaba yattı.')&&str_contains($approvalPush['url'],'view=payments')
    &&str_contains($approvalPush['url'],'noticeId='.(int)$approvalNotice['id']),'Onay cihaz bildirimi doğru metinle hakediş detayına gitmeli.');
denied(fn()=>$repo->save($admin,$company,'payments',[...$paid,'version'=>2,'actualCents'=>1],$saved['id']),409);
denied(fn()=>(new PaymentDeletion($db))->delete($admin,$company,$saved['id'],['version'=>1]),409);
check(!PaymentApproval::isApproved($repo->records($other,'payments',$admin)[0]),'Diğer müşteri etkilenmemeli');
$withNote=$repo->save($admin,$company,'payments',[...$paid,'version'=>2,'correctApproved'=>true,'notes'=>'Ek açıklama'],$saved['id']);
check(PaymentApproval::isApproved($withNote)&&$withNote['version']===3,'Açıklama düzenlemesi banka onayını korumalı.');
$corrected=$repo->save($admin,$company,'payments',[...$paid,'version'=>3,'correctApproved'=>true,'actualCents'=>91000,'confirmation'=>''],$saved['id']);
check(!PaymentApproval::isApproved($corrected)&&$corrected['version']===4,'Tutar düzenlenince yeniden onay istenmeli.');
$reapproved=$approval->approve($admin,$company,$saved['id'],['version'=>4]);
check(PaymentApproval::isApproved($reapproved)&&$reapproved['actualCents']===91000,'Tutar ve tarihle ödeme yeniden onaylanabilmeli.');
$legacy=$repo->save($admin,$company,'payments',$paid,null);$db->run('UPDATE records SET payload=? WHERE id=?',[json_encode([...$paid,'integration'=>'hepsiburada']),$legacy['id']]);
denied(fn()=>$approval->approve($admin,$company,$legacy['id'],['version'=>1]),409);

$periodCompany=$repo->createCompany('on günlük ödeme örneği',['Hepsiburada','n11']);
UpcomingPayoutReviewStore::install($db);
$reviews=new UpcomingPayoutReviewStore($db);
$planned='2026-10-31';$bankDay='2026-11-01';
$reviews->observe($periodCompany,['today'=>'2026-10-21','items'=>[
    ['id'=>'hepsiburada:'.$planned,'date'=>$planned,'channel'=>'Hepsiburada','amountCents'=>100000,'source'=>'marketplace','verification'=>'estimated'],
    ['id'=>'n11:'.$planned,'date'=>$planned,'channel'=>'n11','amountCents'=>29000,'source'=>'marketplace','verification'=>'confirmed'],
]]);
$calendar=new PaymentCalendar($db);
$scope=fn(string $start):array=>$calendar->report($admin,$periodCompany,'2026-10-01','2026-10-31',includeUpcoming:true,periodStart:$start);
$beforeBank=$scope('2026-10-21');
check($beforeBank['periodView']&&$beforeBank['from']==='2026-10-20'&&$beforeBank['to']==='2026-10-31'
    &&count($beforeBank['upcoming']['periodItems'])===2,'Planlanan ödemeler ayın son dönemine girmeli.');
$bankReceipt=$repo->save($admin,$periodCompany,'payments',[...$paid,'expectedDate'=>$planned,'paidDate'=>$bankDay],null);
$first=$scope('2026-10-21');
check($first['items']===[]&&$first['summary']['sentCents']===0
    &&array_column($first['upcoming']['periodItems'],'channel')===['n11'],
    'Bildirilmiş ödeme eski dönemin tahmininden ve listelerinden düşmeli; diğer pazaryeri korunmalı.');
check(in_array(['start'=>'2026-11-01','end'=>'2026-11-09'],$first['upcoming']['periods'],true),
    'Yalnız banka bildirimi olan dönem de açılabilmeli.');
$next=$scope('2026-11-01');
check($next['to']==='2026-11-09'&&$next['summary']['sentCents']===90000&&$next['summary']['receivedCents']===0
    &&$next['items'][0]['calendarDate']===$bankDay&&count($next['items'])===1,'Bildirim yalnız banka gününün ait olduğu döneme girmeli.');
$approval->approve($admin,$periodCompany,$bankReceipt['id'],['version'=>1]);
$next=$scope('2026-11-01');
check($next['summary']['receivedCents']===90000&&$next['summary']['sentCents']===0&&PaymentApproval::isApproved($next['items'][0]),
    'Ödeme, onayla aynı dönemde bir kez Hesaba geçen toplamına taşınmalı.');
$separate=$repo->save($admin,$periodCompany,'payments',[...$base,'expectedDate'=>$planned,'expectedCents'=>25000],null);
$older=$scope('2026-10-21');
check($older['summary']['estimatedCents']===25000&&in_array($separate['id'],array_column($older['upcoming']['periodItems'],'id'),true),
    'Aynı günde ayrıca bekleyen farklı bir manuel kayıt varsa onaylı ödeme onu gizlememeli.');
$historicEstimate=function(string $date)use($db,$periodCompany,$base):int{
    $payload=Omnigo\Validation::record('payments',[...$base,'channel'=>'n11','expectedDate'=>$date,
        'expectedCents'=>29000,'source'=>Omnigo\UpcomingManualPayout::SOURCE]);
    $db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(?,'payments',?,?)",
        [$periodCompany,json_encode($payload,JSON_THROW_ON_ERROR),gmdate('c')]);
    return $db->insertId();
};
$sameEstimate=$historicEstimate($planned);
$separateEstimate=$historicEstimate('2026-10-30');
$reconciled=$scope('2026-10-21');
$upcomingIds=array_column($reconciled['upcoming']['periodItems'],'id');
check(in_array('n11:'.$planned,$upcomingIds,true)&&!in_array($sameEstimate,$upcomingIds,true)
    &&in_array($separateEstimate,$upcomingIds,true),
    'Yalnız aynı kanaldaki aynı gün ve tutarın eski manuel tahmini ikinci kez gösterilmez.');
check(in_array($sameEstimate,array_column($repo->records($periodCompany,'payments',$admin),'id'),true),
    'Canlı tahminle aynı tutar gösterimden düşse de manuel kayıt korunur.');
$today=new DateTimeImmutable('today',new DateTimeZone('Europe/Istanbul'));
$due=$today->modify('-1 day')->format('Y-m-d');
$current=$today->format('Y-m-d');
$tomorrow=$today->modify('+1 day')->format('Y-m-d');
$queueCompany=$repo->createCompany('Teyit sırası',['Hepsiburada','n11']);
foreach([$current,$tomorrow] as $date)$repo->save($admin,$queueCompany,'payments',[...$base,'expectedDate'=>$date],null);
$unconfirmed=$repo->save($admin,$queueCompany,'payments',[...$paid,'expectedDate'=>$due,'paidDate'=>$due],null);
$reviews->observe($queueCompany,['today'=>$due,'items'=>[
    ['id'=>'n11:'.$due,'date'=>$due,'channel'=>'n11','amountCents'=>10000,'source'=>'marketplace','verification'=>'confirmed'],
    ['id'=>'hepsiburada:'.$due,'date'=>$due,'channel'=>'Hepsiburada','amountCents'=>100000,'source'=>'marketplace','verification'=>'estimated'],
]]);
$queue=fn(array $actor,string $channel='all',?string $period=null):array=>
    $calendar->report($actor,$queueCompany,$current,$tomorrow,$channel,true,periodStart:$period)['awaitingConfirmation'];
$waiting=$queue($admin);
check(array_column($waiting,'amountCents')===[90000,10000]&&$waiting[0]['id']===$unconfirmed['id']
    &&$waiting[0]['version']===1,'Vadesi geçen ödeme takvim dışında da görünmeli, gerçek tutar tahminle çift sayılmamalı.');
check($queue($admin,'n11','')===[$waiting[1]],'Dönem görünümü kanal filtresini korumalı.');
$viewer=[...$client,'company_id'=>$queueCompany];
$visible=$queue($viewer);
check(array_column($visible,'amountCents')===[90000,10000]&&!isset($visible[0]['notes']),'Müşteri sadece kendi mağazasının teyit listesini görmeli.');
denied(fn()=>$approval->approve($viewer,$queueCompany,$unconfirmed['id'],['version'=>1]),403);
$approval->approve($admin,$queueCompany,$unconfirmed['id'],['version'=>1]);
check($queue($admin)===[$waiting[1]]&&$queue($viewer,'Hepsiburada')===[],'Yönetici teyidi iki görünümde de bekleyen kaydı kaldırmalı.');
echo "Ödeme onayı: yetki, müşteri, sürüm, tek kayıt, korunan tutar, teyit sırası, düzenleme ve silme sürüm koruması geçti.\n";

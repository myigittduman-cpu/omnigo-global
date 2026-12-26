<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{CustomerNotificationPolicy,Database,MobilePushMessage,NotificationAudience,NotificationSchema,OperationalNotifications,PaymentApprovalReminder,PushSchema,UpcomingPayoutReviewStore};

function check(bool $ok,string $message): void{if(!$ok)throw new RuntimeException($message);}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
NotificationSchema::migrate($db);
PushSchema::install($db);
UpcomingPayoutReviewStore::install($db);
$db->run("INSERT INTO companies VALUES(1,'Birinci mağaza'),(2,'İkinci mağaza')");
$db->run("INSERT INTO users VALUES(1,'admin@example.test','Yönetici','x','admin',NULL),(2,'client@example.test','Müşteri','x','client',1),(3,'second@example.test','İkinci yönetici','x','admin',NULL)");
$users=array_column($db->all('SELECT id,role,company_id FROM users'),null,'id');

$day='2026-11-26';
$base=['channel'=>'PTT AVM','expectedDate'=>$day,'status'=>'pending','expectedCents'=>6481497];
$seed=function(int $company,array $overrides=[])use($db,$base): int{
    $db->run('INSERT INTO records(company_id,kind,payload,updated,version) VALUES(?,?,?,?,1)',
        [$company,'payments',json_encode([...$base,...$overrides],JSON_THROW_ON_ERROR),gmdate('c')]);
    return $db->insertId();
};
$pending=$seed(1);
$sent=$seed(2,['status'=>'sent']);
$unapproved=$seed(2,['status'=>'paid','actualCents'=>6481497,'paidDate'=>$day]);
$seed(1,['status'=>'paid','paymentApproval'=>['at'=>'2026-11-26T12:59:00Z']]);
$seed(1,['integration'=>'archive']);
$seed(1,['archivedAt'=>'2026-11-26T10:00:00Z']);
$seed(1,['expectedDate'=>'2026-11-24']);
$seed(1,['expectedDate'=>'2026-11-27']);
$seed(1,['expectedDate'=>'']);
$seed(1,['paymentStateUnknown'=>true]);
$seed(1,['channel'=>'Teknosa']);
$seed(1,['channel'=>'Hepsiburada','expectedCents'=>0]);
$seed(1,['expectedCents'=>10000]);
$review=['id'=>'hepsiburada:'.$day,'channel'=>'Hepsiburada','date'=>$day,'amountCents'=>19000,'verification'=>'confirmed','source'=>'marketplace'];
$db->run('INSERT INTO upcoming_payout_reviews(company_id,payout_key,channel,payment_date,approved_payload) VALUES(?,?,?,?,?)',
    [1,hash('sha256','hepsiburada:'.$day),'Hepsiburada',$day,json_encode([$review],JSON_THROW_ON_ERROR)]);
$reminder=new PaymentApprovalReminder($db);
check($reminder->run(new DateTimeImmutable('2026-11-26T20:59:59Z'))===0,'İstanbul saatinde vade günü bitmeden bildirim oluşmamalı.');
check($reminder->run(new DateTimeImmutable('2026-11-26T21:00:00Z'))===3,'İki mağazada yalnız önceki günün üç mağaza ve kanal grubu bildirilir.');
check($reminder->run(new DateTimeImmutable('2026-11-27T13:00:00Z'))===0,'Aynı ödeme için tekrar bildirim oluşmamalı.');
$rows=$db->all('SELECT * FROM order_notifications ORDER BY id');
check(count($rows)===6,'Her mağaza ve kanal için iki ayrı alıcı grubu olmalı.');
foreach($rows as $event){
    $payload=json_decode($event['payload'],true,32,JSON_THROW_ON_ERROR);
    check($payload['payoutDate']===$day,'Bildirim doğru tarihle eşleşmeli.');
    $admin=$payload['audience']==='admin';
    $clientEligible=!$admin&&(int)$event['company_id']===1;
    $target=$payload['targetId']??null;
    check($target===($payload['payoutChannel']==='Hepsiburada'?null:((int)$event['company_id']===1?$pending:$sent)),'Ödeme kaydı veya yayımlanmış takvim doğru gruplanmalı.');
    check(!array_intersect(['expectedCents','actualCents'],array_keys($payload)),'Bildirim tutar taşımamalı.');
    foreach([1,3] as $id)check(NotificationAudience::permits($users[$id],$event)===$admin
        && CustomerNotificationPolicy::recipient($db,$users[$id],$event)===$admin,'Yönetici yalnız kendisine ayrılmış bildirimi almalı.');
    check(NotificationAudience::permits($users[2],$event)===$clientEligible
        && CustomerNotificationPolicy::recipient($db,$users[2],$event)===$clientEligible,'Hakediş erişimi mağaza sınırları içinde kalmalı.');
    $detail=(new OperationalNotifications($db))->detail((int)$event['company_id'],(int)$event['id']);
    check($detail['message']===PaymentApprovalReminder::message($payload['payoutChannel'])&&$detail['createdAt']==='2026-11-26T21:00:00+00:00','Zil detayı saat ve mesajı göstermeli.');
    $push=MobilePushMessage::create([],$event,'test');
    check(str_contains($push['url'],'view=payments')&&str_contains($push['body'],'yönetici teyidi bekleniyor.'),'Cihaz bildirimi hakediş ekranına gitmeli.');
}
echo "Hakediş hatırlatması: yerel saat, tarih, banka onayı, tekilleştirme, yöneticiler ve bildirim yönlendirmesi geçti.\n";

<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\PaymentPeriods;

function checkPeriods(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
$dates=['2026-11-01','2026-11-15','2026-11-16','2026-11-30','2026-12-01'];
$schedule=static fn(string $today,string $selected=''):array =>
    PaymentPeriods::schedule($dates,[],'2026-11-01','2026-12-31',$today,$selected);
[$current,$periods]=$schedule('2026-11-15');
checkPeriods($current===['start'=>'2026-11-01','end'=>'2026-11-15'],'Son gün bitene kadar mevcut 15 günlük dönem korunmalı.');
checkPeriods($periods[0]===$current,'Güncel dönem birinci sayfada olmalı.');
[$current,$periods]=$schedule('2026-11-16');
checkPeriods(array_column($periods,'start')===['2026-11-16','2026-11-01','2026-12-01'],'Yeni dönemde önceki dönem ikinci sayfaya geçmeli.');
checkPeriods($current===['start'=>'2026-11-16','end'=>'2026-11-30'],'Her dönem iki uç dahil 15 gün sürmeli.');
checkPeriods($schedule('2026-11-30')[0]===$current,'Dönemin son gününde erkenden sonraki döneme geçilmemeli.');
[$current,$periods]=$schedule('2026-12-01','2026-11-01');
checkPeriods($current['start']==='2026-11-01','Kullanıcının açtığı arşiv dönemi korunmalı.');
checkPeriods(array_column($periods,'start')===['2026-12-01','2026-11-16','2026-11-01'],'Arşive bakmak güncel dönem sırasını değiştirmemeli.');
[$current,$periods]=PaymentPeriods::schedule(['2026-11-01'],[],'2026-12-01','2026-12-31','2026-12-01','');
checkPeriods($periods[0]===$current&&$current['start']==='2026-12-01','Yeni dönemde ödeme olmasa bile birinci sayfa açılmalı.');
[$current,$periods]=PaymentPeriods::schedule(['2026-12-20','2027-01-04'],[],'2027-01-01','2027-01-31','2027-01-04','');
checkPeriods(array_column($periods,'start')===['2027-01-04','2026-12-20'],'Yıl geçişinde de eski dönem ikinci sayfada kalmalı.');
[$current,$periods]=PaymentPeriods::schedule(['2026-10-17','2026-11-16'],[],'2026-11-01','2026-11-30','2026-11-29','');
checkPeriods(array_column($periods,'start')===['2026-11-16','2026-11-01','2026-10-17'],'Ödeme olmayan önceki 15 günlük dönem atlanmamalı; ikinci sayfa daima bir önceki dönem olmalı.');
echo "15 günlük dönem sırası, gün sonu devri ve arşiv seçimi doğrulandı.\n";

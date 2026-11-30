<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\PaymentPeriods;
function checkPeriods(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
foreach([2026,2028] as $year)for($month=1;$month<=12;$month++){
 $prefix=sprintf('%04d-%02d-',$year,$month);$last=(int)(new DateTimeImmutable($prefix.'01'))->format('t');$seen=[];
 foreach([1,11,21] as $start){$period=PaymentPeriods::containing('2001-01-19',$prefix.sprintf('%02d',$start));
  checkPeriods($period===['start'=>$prefix.sprintf('%02d',$start),'end'=>$prefix.sprintf('%02d',$start===21?$last:$start+9)],'Ay içi sabit dönem sınırları doğru olmalı.');
  for($day=$start;$day<=($start===21?$last:$start+9);$day++){checkPeriods(!isset($seen[$day]),'Günler çakışmamalı.');$seen[$day]=true;checkPeriods(PaymentPeriods::containing('2030-12-31',$prefix.sprintf('%02d',$day))===$period,'Ödeme ve başlangıç kaydından bağımsız takvim dönemi kullanılmalı.');}
 }checkPeriods(count($seen)===$last,'Şubat ve ay sonları dahil bütün günler bir kez kapsanmalı.');
}
$dates=['2026-10-17','2026-11-01','2026-11-15','2026-11-30','2026-12-01'];
$schedule=fn($today,$selected='')=>PaymentPeriods::schedule($dates,[],'2026-11-01','2026-12-31',$today,$selected);
[$current,$periods]=$schedule('2026-11-20');checkPeriods($current===['start'=>'2026-11-11','end'=>'2026-11-20'],'20. gün bitene kadar ikinci dönem açık kalmalı.');
[$current,$periods]=$schedule('2026-11-21');checkPeriods($current===['start'=>'2026-11-21','end'=>'2026-11-30'],'21. gün ay sonu dönemi açılmalı.');
checkPeriods(array_column($periods,'start')===['2026-11-21','2026-11-11','2026-11-01','2026-10-21','2026-10-11','2026-12-01'],'Güncel dönem ilk, ödeme olmasa bile önceki dönemler sırayla gelmeli.');
checkPeriods($schedule('2026-11-30')[0]===$current,'Ayın son gününde dönem erken kapanmamalı.');
[$chosen,$periods]=$schedule('2026-12-01','2026-11-16');checkPeriods($chosen===['start'=>'2026-11-11','end'=>'2026-11-20']&&$periods[0]['start']==='2026-12-01','Eski kayıtlı seçim yeni sınırlara uyarlanmalı; güncel dönem yine ilk sayfada kalmalı.');
[$current,$periods]=PaymentPeriods::schedule([],[],'2027-01-01','2027-01-31','2027-01-01','');checkPeriods($periods===[$current]&&$current===['start'=>'2027-01-01','end'=>'2027-01-10'],'Ödeme olmayan yeni yıl da ilk sayfada açılmalı.');
echo "On günlük dönemler: tüm aylar, artık yıl, son gün, arşiv ve boş dönem sırası doğrulandı.\n";

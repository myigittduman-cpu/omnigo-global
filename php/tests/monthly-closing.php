<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{MonthlyClosingReport,Database,Repository,KoctasOrderMapper,HttpError,CustomerTableVisibility,CustomerAccountRoles};
function check(bool $ok,string $name):void{if(!$ok)throw new RuntimeException($name);}
$clock=new DateTimeImmutable('2026-11-30T12:00:00+03:00');
check(MonthlyClosingReport::range('2026-11',$clock)===['2026-11-01','2026-11-30'],'Ay sonu dahil');
check(MonthlyClosingReport::range('2028-02',new DateTimeImmutable('2028-03-01'))===['2028-02-01','2028-02-29'],'Artık yıl');
check(MonthlyClosingReport::range('2026-11',new DateTimeImmutable('2026-11-10T23:00:00Z'))===['2026-11-01','2026-11-11'],'Türkiye saati');
foreach(['2026-12','2026-13','2026-1','invalid'] as $month){try{MonthlyClosingReport::range($month,$clock);throw new RuntimeException('Ay reddedilmeli');}catch(HttpError $e){check($e->getCode()===400,'Geçersiz ay');}}
$db=new Database(['dsn'=>'sqlite::memory:']);$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
$repo=new Repository($db);$company=$repo->createCompany('Örnek',['Koçtaş']);$other=$repo->createCompany('Diğer',['Koçtaş']);
$save=function($id,$kind,$value)use($db){$db->run('INSERT INTO records(company_id,kind,payload,updated) VALUES(?,?,?,?)',[$id,$kind,json_encode($value),gmdate('c')]);};
$save($company,'sync_koctas',['startDate'=>'2026-10-31T21:00:00Z','watermark'=>'2026-11-30T21:00:00Z']);
$line=['order_line_state'=>'SHIPPED','price'=>300,'quantity'=>3,'offer_sku'=>'A','product_title'=>'Örnek','cancelations'=>[['amount'=>100,'quantity'=>1]],'refunds'=>[]];
foreach([[$company,'one','SHIPPED',$line],[$company,'two','CANCELED',[...$line,'cancelations'=>[['amount'=>300,'quantity'=>3]]]],[$other,'foreign','SHIPPED',$line]]as[$id,$key,$state,$item]){
 $save($id,'order_koctas',KoctasOrderMapper::map(['order_id'=>$key,'currency_iso_code'=>'TRY','created_date'=>'2026-11-04T10:00:00Z','order_state'=>$state,'order_lines'=>[$item],'customer'=>['name'=>'Gizli kişi']]));
}
$admin=['id'=>1,'role'=>'admin'];$service=new MonthlyClosingReport($db);$report=$service->report($admin,$company,'2026-11',$clock);
check($report['totals']['orders']===2&&$report['totals']['salesOrders']===1&&$report['totals']['cancelledOrders']===1&&$report['totals']['returnedOrders']===0,'Kısmi iptal tam sipariş sayısını azaltmaz');
check($report['totals']['turnoverCents']===60000&&$report['totals']['cancelledTurnoverCents']===40000&&$report['totals']['salesTurnoverCents']===20000,'Tutarlar ve şirket yalıtımı');
check($report['fields']===['turnoverCents','cancelledTurnoverCents','returnCents','afterReturnsCents','orders','cancelledOrders','returnedOrders'],'Döküm sırası ve iade adedi');
check(!str_contains(json_encode($report),'Gizli kişi')&&!str_contains(json_encode($report),'Örnek'),'Kişisel bilgi ve ürün ayrıntısı rapora çıkmaz');
$empty=$service->report($admin,$other,'2026-11',$clock);check($empty['partial']&&$empty['totals']['orders']===null,'Eksik aktarım sıfır değildir');
$access=['pages'=>['overview'=>'shown'],'grants'=>['overview'=>['view'=>true,CustomerTableVisibility::CANCELLATIONS=>false,CustomerTableVisibility::TURNOVER=>false]]];
$hidden=MonthlyClosingReport::visible($report,false,$access);check($hidden['fields']===['salesOrders']&&array_keys($hidden['totals'])===['salesOrders'],'İzin dışındaki bilgiler sunucudan çıkarılır');
$access['grants']['overview'][CustomerTableVisibility::CANCELLATIONS]=true;$access['grants']['overview'][CustomerTableVisibility::TURNOVER]=true;
$visible=MonthlyClosingReport::visible($report,false,$access);check(!isset($visible['totals']['turnoverCents'])&&!isset($visible['totals']['orders'])&&$visible['totals']['salesTurnoverCents']===20000,'Müşterinin mevcut ciro gösterim kuralı korunur');
$access['storeRole']=CustomerAccountRoles::LOGISTICS;$limited=MonthlyClosingReport::visible($report,false,$access);check(!array_filter($limited['fields'],fn($f)=>str_ends_with($f,'Cents')),'Lojistik tutar göremez');
try{$service->report(['id'=>9,'role'=>'client','company_id'=>$other],$company,'2026-11',$clock);throw new RuntimeException('Başka şirket reddedilmeli');}catch(HttpError $e){check($e->getCode()===403,'Şirket yalıtımı 403');}
echo "Ay kapanışı: takvim, tutar, iptal, eksik veri ve yetki sınırları geçti.\n";

<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/fixtures/dashboard-context.php';
require_once __DIR__.'/fixtures/financial-visibility.php';
use Omnigo\{DashboardDateRange,HttpError,Database,Repository,MarketplaceSalesSummary};
function check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
$db=new Database(['dsn'=>'sqlite::memory:']);$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));prepareDashboardTestSchema($db);
$repo=new Repository($db);$company=$repo->createCompany('Örnek');$other=$repo->createCompany('Diğer');
$channels=$repo->records($company,'channels',dashboardTestActor($db,'admin'));$clock=new DateTimeImmutable('2026-10-11T16:00:00+03:00');
$save=function(int $firm,string $kind,array $value)use($db){$db->run('INSERT INTO records(company_id,kind,payload,updated) VALUES(?,?,?,?)',[$firm,$kind,json_encode($value),gmdate('c')]);};
$save($company,'sync_koctas',['startDate'=>'2026-08-01T00:00:00+03:00','watermark'=>$clock->format(DATE_ATOM)]);
foreach([['2026-10-10T21:00:00Z',10000,1000,500],['2026-10-10T09:00:00Z',5000,0,0],['2026-10-10T20:00:00Z',7000,0,0],['2026-09-12T00:00:00+03:00',11000,0,0]] as [$created,$gross,$cancel,$returns]){
 $save($company,'order_koctas',['externalId'=>$created,'createdAt'=>$created,'orders'=>1,'grossCents'=>$gross,'cancelCents'=>$cancel,'returnCents'=>$returns,'products'=>[['sku'=>'A','title'=>'Örnek','quantity'=>2,'netQuantity'=>1,'grossCents'=>$gross,'cancelCents'=>$cancel,'returnCents'=>$returns,'netCents'=>$gross-$cancel-$returns]]]);
}
$save($other,'order_koctas',['createdAt'=>'2026-10-11T12:00:00+03:00','orders'=>1,'grossCents'=>99000000,'cancelCents'=>0,'returnCents'=>0]);
$service=new MarketplaceSalesSummary($db);
foreach(['2026-10-10','2026-10-11','2026-10-12'] as $day){
 $save($company,'tasks',['channel'=>'Tüm kanallar','date'=>$day,'status'=>'planned','visibility'=>'client','title'=>$day]);
 $save($company,'payments',['channel'=>'Koçtaş','expectedDate'=>$day,'paidDate'=>'','status'=>'pending','expectedCents'=>1000,'actualCents'=>0]);
}
foreach(['2026-09','2026-10','2026-11'] as $month)$save($company,'reports',['channel'=>'Tüm kanallar','month'=>$month,'status'=>'published','title'=>$month]);
$before=json_encode($db->all('SELECT * FROM records ORDER BY id'));
$range=['from'=>'2026-10-11','to'=>'2026-10-11'];
$result=$service->dashboard($company,$channels,'2026-10',$clock,$range);
$item=array_column($result['channels'],null,'channel')['Koçtaş'];
check($item['periods']['month']['amountCents']===8500,'Günlük aralık iptal ve iadeyi aynı hesapla düşer');
check($result['currentMonthTurnoverCents']===22000,'Toplam ciro, seçilen tek günün yerine ayın tüm brüt aktarımını kullanır');
check(count($item['days'])===1&&$item['days'][0]['date']==='2026-10-11','Grafik yalnız seçili günü gösterir');
$span=$service->dashboard($company,$channels,'2026-10',$clock,['from'=>'2026-09-12','to'=>'2026-10-10']);
$item=array_column($span['channels'],null,'channel')['Koçtaş'];
check($item['periods']['month']['amountCents']===23000,'Ay aşan aralık tüm günleri içerir, sonraki güne taşmaz');
check($span['currentMonthTurnoverCents']===22000,'Satış tablosunun tarih seçimi cari ay cirosunu değiştirmez');
$current=$service->dashboard($company,$channels,'2026-09',$clock,['from'=>'2026-09-12','to'=>'2026-09-12'],customerView:true,homeMonth:true);
foreach([true,false] as $money){
    $home=\Omnigo\CustomerDashboardAccess::homeMonth($current['channels'],$money,$current['date']);
    $channel=array_column($home['channels'],null,'channel')['Koçtaş'];
    check($home['month']==='2026-10'&&$home['showAmounts']===$money,'Current month is independent of the selected range');
    check($channel===['channel'=>'Koçtaş','orders'=>3]+($money?['turnoverCents'=>21000]:[]),'Monthly orders and permitted turnover after cancellations, before returns');
    $incomplete=\Omnigo\CustomerDashboardAccess::homeMonth([['channel'=>'A','periods'=>['homeMonth'=>['available'=>true,'partial'=>true,'salesOrders'=>3,'salesTurnoverCents'=>21000]]],['channel'=>'B']],$money,$current['date']);
    foreach($incomplete['channels'] as $row)check($row===['channel'=>$row['channel'],'orders'=>null]+($money?['turnoverCents'=>null]:[]),'No made-up zeroes for missing or partial data');
}
allowFinancialVisibility($db,$company);
$admin=$repo->dashboard(dashboardTestActor($db,'admin'),$company,'2026-10',$range);
$client=$repo->dashboard(dashboardTestActor($db,'client',$company),$company,'2026-10',$range);
foreach([$admin,$client] as $dashboard){
    check(isset($dashboard['homeMonth']['channels']),'Shared home chart exists for both portals');
    foreach($dashboard['marketplaceSales']['channels'] as $channel)check(!isset($channel['periods']['homeMonth']),'Private aggregation must not escape');
}
$currentAdmin=$service->dashboard($company,$channels,'2026-09',$clock,includePeriodMetrics:true,homeMonth:true);
check(\Omnigo\CustomerDashboardAccess::homeMonth($currentAdmin['channels'],true,$currentAdmin['date'])===\Omnigo\CustomerDashboardAccess::homeMonth($current['channels'],true,$current['date']),'Shared monthly totals stay scoped and match across roles');
$a=array_column($admin['sales'],null,'channel')['Koçtaş'];$c=array_column($client['sales'],null,'channel')['Koçtaş'];
check($a['grossCents']===10000&&$a['cancelCents']===1000&&$a['returnCents']===500&&\Omnigo\CustomerSensitiveVisibility::redact(\Omnigo\CustomerTurnoverDisplay::project($a),['cancellations'=>false,'returns'=>false])===$c,'İki panel aynı fatura bazlı aralığı gösterir; müşteri iptal/iade kırılımını almaz');
check($admin['dateRange']===$range,'Yanıt uygulanan aralığı taşır');
check(count($admin['tasks'])===1&&$admin['tasks'][0]['date']==='2026-10-11','Çalışmalar yalnız tarih aralığından gelir');
check(count($admin['payments'])===1&&$admin['summary']['expectedCents']===1000,'Hakedişler ve toplamları aynı tarih aralığındadır');
check(array_column($admin['reports'],'month')===['2026-10'],'Aylık raporlar aralıkla kesişen dönemden gelir');
check(!DashboardDateRange::includes('','2026-10-01','2026-10-28'),'Tarihsiz kayıt gün aralığına dahil edilmez');
try{$repo->dashboard(dashboardTestActor($db,'admin'),$company,'2026-10',['from'=>'2026-10-12','to'=>'2026-10-11']);throw new RuntimeException('Ters aralık reddedilmedi');}catch(HttpError $e){check($e->getCode()===400,'Geçersiz aralık hatası');}
check($before===json_encode($db->all('SELECT * FROM records ORDER BY id')),'Tarih filtresi sipariş ve bağlantı kayıtlarını değiştirmez');
$archivePath=tempnam(sys_get_temp_dir(),'overview-');
if($archivePath===false)throw new RuntimeException('Arşiv testi için geçici dosya açılamadı.');
try{
    $order=static fn(string $at,int $gross):array=>[
        'externalId'=>$at,'createdAt'=>$at,'orders'=>1,'grossCents'=>$gross,'cancelCents'=>0,'returnCents'=>0,
    ];
    $boundary='2026-07-31T21:00:00Z';
    $snapshot=['from'=>'2026-07-01T00:00:00+03:00','untilExclusive'=>'2026-08-02T00:00:00+03:00',
        'refundsVerified'=>true,'orders'=>[$order('2026-07-31T20:59:59Z',3000),$order($boundary,99999)]];
    $fixture=['version'=>1,'companyId'=>$company,'companyName'=>'Örnek','providers'=>['koctas'=>$snapshot]];
    if(file_put_contents($archivePath,json_encode($fixture,JSON_THROW_ON_ERROR))===false)throw new RuntimeException('Arşiv yazılamadı.');
    $save($company,'order_koctas',$order($boundary,4000));
    $history=new MarketplaceSalesSummary($db,archive:new \Omnigo\HistoricalSalesArchive($db,$archivePath));
    $read=static fn(int $id,string $to):array=>$history->dashboard($id,[['name'=>'Koçtaş']],'2026-07',$clock,
        ['from'=>'2026-07-31','to'=>$to])['channels'][0];
    $verifiedArchive=new \Omnigo\HistoricalSalesArchive($db,$archivePath);
    check(\Omnigo\ReportPeriod::historyStart($db,$company,$channels,'2026-10-11',$verifiedArchive)==='2026-07-01','Archive extends the live period');
    check(\Omnigo\ReportPeriod::historyStart($db,$other,$channels,'2026-10-11',$verifiedArchive)==='2026-10-01','History start remains company scoped');
    $archived=$read($company,'2026-07-31');
    check($archived['periods']['month']['orders']===1&&$archived['days'][0]['grossCents']===3000,'Arşiv günü tek başına okunur');
    $merged=$read($company,'2026-08-01');
    check($merged['periods']['month']['orders']===2&&$merged['periods']['month']['grossCents']===7000,'Gece yarısı sınırında yalnız canlı değer sayılır');
    check(array_column($merged['days'],'grossCents')===[3000,4000],'Arşiv ve canlı grafik günleri ayrılır');
    check(!$read($other,'2026-08-01')['available'],'Arşiv diğer mağazaya taşınmaz');
    $compare=static function(array $input,int $id)use($archivePath,$db):array{
        if(file_put_contents($archivePath,json_encode($input,JSON_THROW_ON_ERROR))===false)throw new RuntimeException('Archive fixture write failed.');
        $service=new MarketplaceSalesSummary($db,archive:new \Omnigo\HistoricalSalesArchive($db,$archivePath));
        return $service->dashboard($id,[['name'=>'Koçtaş']],'2026-08',new DateTimeImmutable('2026-08-11T12:00:00+03:00'),
            ['from'=>'2026-08-01','to'=>'2026-08-11'],includePeriodMetrics:true,homeMonth:true);
    };
    $comparison=$compare($fixture,$company);
    $totals=$comparison['periodMetrics']['all'];
    check($totals['previousMonth']['turnoverCents']===3000&&!$totals['previousMonth']['partial']
        &&$totals['month']['turnoverCents']===4000&&$totals['year']['turnoverCents']===7000,
        'Current filter must not hide prior-month history or duplicate the cutover order.');
    check($compare($fixture,$other)['periodMetrics']['all']['previousMonth']['turnoverCents']===null,'Comparison must retain company scope.');
    $fixture['providers']['koctas']['unverifiedOrderTimes']=['2026-07-15T16:00:00+03:00',$boundary];
    $comparison=$compare($fixture,$company);
    $totals=$comparison['periodMetrics']['all'];
    $periods=$comparison['channels'][0]['periods'];
    check($totals['previousMonth']['partial']&&!$totals['month']['partial']&&!$periods['month']['partial']
        &&!$periods['homeMonth']['partial']&&$periods['thirty']['partial']&&!$periods['seven']['partial'],
        'Unverified archive dates only affect overlapping windows before the live cutoff.');
    unset($fixture['providers']['koctas']['unverifiedOrderTimes']);
    $fixture['providers']['koctas']['untilExclusive']='2026-07-31T12:00:00+03:00';
    $comparison=$compare($fixture,$company);
    check($comparison['periodMetrics']['all']['previousMonth']['partial']&&!$comparison['periodMetrics']['all']['month']['partial']
        &&$comparison['channels'][0]['periods']['thirty']['partial']&&!$comparison['channels'][0]['periods']['month']['partial'],
        'A partial-day gap affects July and the rolling month but not August.');
    $fixture['providers']['koctas']['refundsVerified']=false;
    $comparison=$compare($fixture,$company);
    check($comparison['periodMetrics']['all']['previousMonth']['returnCents']===null
        &&$comparison['periodMetrics']['all']['month']['returnCents']===0&&$comparison['channels'][0]['refundsVerified'],
        'Archive refund coverage cannot override verified live refunds.');
}finally{unlink($archivePath);}
$today=\Omnigo\SalesCalendar::day('now');
$first=(new DateTimeImmutable($today))->modify('-400 days')->format('Y-m-d');
$db->run("UPDATE records SET payload=? WHERE company_id=? AND kind='sync_koctas'",[json_encode(['startDate'=>$first.'T00:00:00+03:00','watermark'=>gmdate('c')]),$company]);
$actor=dashboardTestActor($db,'admin');
$all=$repo->dashboard($actor,$company,substr($today,0,7),['from'=>$first,'to'=>$today]);
check($all['marketplaceSales']['historyStart']===$first,'Long history remains valid at the second range check');
check(\Omnigo\ReportPeriod::isHistory($first,$today,$db,$company,$actor),'Long history is recognized on reports');
$history=\Omnigo\ReportPeriod::isHistory($first,$today,$db,$company,$actor,'Koçtaş');
$detail=(new \Omnigo\SalesAnalytics($db))->report($actor,$company,'Koçtaş',$first,$today,0,historyPreset:$history);
check($detail['available'],'Sales detail accepts validated long history');
check(!\Omnigo\ReportPeriod::isHistory($first,$today,$db,$other,$actor),'Long history is not valid for another store');
$save($company,'order_n11',['externalId'=>'before','createdAt'=>$first.'T06:00:00+03:00','orders'=>1,'grossCents'=>1,'cancelCents'=>0,'returnCents'=>0]);
$list=(new \Omnigo\OrderList($db))->listing($actor,$company,['from'=>$today,'to'=>$today,'history'=>'1','provider'=>'n11']);
check($list['total']===1&&$list['historyStart']===$first,'Order history retains the provider and finds older orders');
echo "Tarih aralığı: gün/ay sınırları, iptal/iade neti, müşteri yalıtımı, iki panel eşliği ve salt okunurluk geçti.\n";

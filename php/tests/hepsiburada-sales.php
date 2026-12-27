<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/fixtures/dashboard-context.php';
require_once __DIR__.'/fixtures/financial-visibility.php';
use Omnigo\{Database,Repository,IntegrationVault,RecentOrderSchema,HepsiburadaClaims,HepsiburadaOrderMapper,HepsiburadaOrderDiscovery,HepsiburadaReadClient,HepsiburadaSalesSync,HepsiburadaSalesPublisher,SyncFailure,SyncQueue};
function check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
function fails(callable $fn,int $status):void{try{$fn();}catch(SyncFailure $e){check($e->httpStatus===$status,'Hata kodu');return;}throw new RuntimeException('Hata bekleniyordu.');}
$merchant='12345678-1234-1234-1234-123456789012';$fixtureMonthStart=(new DateTimeImmutable('first day of this month',new DateTimeZone('Europe/Istanbul')))->setTime(0,0)->getTimestamp();$date=gmdate('c',max(time()-300,$fixtureMonthStart));$zone=new DateTimeZone('Europe/Istanbul');$from=(new DateTimeImmutable('first day of this month',$zone))->setTime(0,0)->format(DATE_ATOM);$month=substr($from,0,7);
$number='9912345678';$line=['id'=>'test-line-1','merchantId'=>$merchant,'orderNumber'=>$number,'name'=>'Örnek ürün','merchantSKU'=>'SKU-1','quantity'=>2,'totalPrice'=>['currency'=>'TRY','amount'=>'300.25'],'status'=>'Delivered','lastStatusUpdateDate'=>$date,'shippingAddress'=>['city'=>'Ankara']];
$order=HepsiburadaOrderMapper::map(['orderNumber'=>$number,'orderDate'=>$date,'items'=>[$line]],$merchant,$number)['order'];
$raw=['number'=>'12345','orderNumber'=>$number,'lineItemId'=>'test-line-1','quantity'=>1,'orderDate'=>$date,'status'=>'Refunded','refundAmount'=>'100.05','refundCurrency'=>'TRY','refundDate'=>gmdate('c',max(time()-100,$fixtureMonthStart)),'finalizedWith'=>'Refund'];
$claim=HepsiburadaClaims::map($raw,'Refunded',$merchant);$applied=HepsiburadaClaims::apply($order,[$claim,$claim]);
check($applied['returnCents']===10005&&$applied['products'][0]['netCents']===20020,'Tekil, gerçek geri ödeme tutarı; miktarla tekrar çarpılmaz');
check($applied['products'][0]['netQuantity']===1,'İade adedi');
foreach(['Accepted','AwaitingAction','Rejected','Cancelled'] as $status){$pending=HepsiburadaClaims::map([...$raw,'status'=>$status,'refundAmount'=>0,'refundCurrency'=>'','refundDate'=>''],$status,$merchant);check(HepsiburadaClaims::apply($order,[$pending])['returnCents']===0,'Bekleyen/red talep düşülmez');}
fails(fn()=>HepsiburadaClaims::map([...$raw,'refundCurrency'=>'USD'],'Refunded',$merchant),422);
fails(fn()=>HepsiburadaClaims::map([...$raw,'merchantId'=>'other'],'Refunded',$merchant),422);
fails(fn()=>HepsiburadaClaims::apply($order,[[...$claim,'amountCents'=>40000]]),422);
fails(fn()=>HepsiburadaClaims::apply($order,[[...$claim,'lineId'=>'missing']]),422);
fails(fn()=>HepsiburadaClaims::apply($order,[$claim,[...$claim,'amountCents'=>99]]),409);
$cancelled=$order;$cancelled['cancelCents']=30025;$cancelled['products'][0]['cancelCents']=30025;$cancelled['products'][0]['cancelledQuantity']=2;
check(HepsiburadaClaims::apply($cancelled,[[...$claim,'amountCents'=>30025,'quantity'=>2]])['returnCents']===0,'İptal tutarı tekrar iade diye düşülmez');
$db=new Database(['dsn'=>'sqlite::memory:']);$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));prepareDashboardTestSchema($db);RecentOrderSchema::install($db);
$repo=new Repository($db);$company=$repo->createCompany('Örnek');$other=$repo->createCompany('Diğer');
$db->run("INSERT INTO recent_orders(company_id,provider,external_id,payload,updated) VALUES(?,'hepsiburada',?,?,?)",[$company,$number,json_encode($order),gmdate('c')]);
$state=['phase'=>'live','watermark'=>gmdate('c'),'feedCompletedAt'=>array_fill_keys(HepsiburadaOrderDiscovery::FEEDS,gmdate('c')),'pendingOrders'=>[]];
$db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(?,'sync_hepsiburada',?,?)",[$company,json_encode($state),gmdate('c')]);
$key=tempnam(sys_get_temp_dir(),'hb-sales-');file_put_contents($key,random_bytes(32));
try{
 $vault=new IntegrationVault($db,$key);$config=['merchantId'=>$merchant,'username'=>$merchant,'serviceKey'=>'synthetic','userAgent'=>'test_dev','enabled'=>true,'ordersEnabled'=>true,'salesEnabled'=>true,'salesStartDate'=>$from,'revision'=>'one'];$vault->save($company,$config,'hepsiburada');
 $rate=false;$invalid=false;$missing=false;$calls=[];
 $reader=new HepsiburadaReadClient(function($url)use(&$rate,&$invalid,&$missing,&$calls,$raw){
  $calls[]=$url;if($rate&&str_contains($url,'/Refunded?'))return ['status'=>429,'retryAfter'=>180];
  $items=[];if(str_contains($url,'/Refunded?')&&str_contains($url,'offset=0'))$items=array_fill(0,10,[...$raw,'refundAmount'=>$invalid?400:$raw['refundAmount'],'orderNumber'=>$missing?'9912345679':$raw['orderNumber']]);
  if(str_contains($url,'/Accepted?'))$items=[
   [...$raw,'status'=>'Accepted','number'=>'2001','claimDate'=>$raw['orderDate']],
   [...$raw,'status'=>'Accepted','number'=>'2002','claimDate'=>'bad date'],
   [...$raw,'status'=>'Accepted','number'=>'2003','claimDate'=>'2000-01-01T00:00:00Z'],
   [...$raw,'status'=>'Accepted','number'=>'2004'],
  ];
  return ['status'=>200,'body'=>json_encode($items)];
 });
 $sync=new HepsiburadaSalesSync($db,$vault,$reader);
 check(HepsiburadaSalesSync::idleDeadline(100,122,150)===null,'Short windows remain available for orders');
 check(HepsiburadaSalesSync::idleDeadline(100,134,150)===131,'Leave the order poll a safety margin');
 check(HepsiburadaSalesSync::idleDeadline(100,150,115)===null,'Respect the worker deadline');
 $snapshot=fn()=>$db->one("SELECT payload FROM records WHERE company_id=? AND kind='sync_hepsiburada'",[$company])['payload'];
 $unchanged=$snapshot();
 try{$sync->syncReadOnly($company,time()+8);throw new RuntimeException('Expected a deferred read');}
 catch(\Omnigo\ProviderRequestDeferred){check(!$calls&&$snapshot()===$unchanged,'No HTTP read must leave the checkpoint unchanged');}
 $sync->syncReadOnly($company,time()+40);
 $financial=json_decode($db->one("SELECT payload FROM records WHERE company_id=? AND kind='sync_hepsiburada'",[$company])['payload'],true)['financial'];
 $requests=array_column($financial['returnRequests']['items'],null,'id');
 check($requests[2001]['createdAt']===$date&&$requests[2001]['amountCents']===null,'Talep tarihi ödeme anlamına gelmez');
 foreach([2002,2003,2004] as $id)check($requests[$id]['createdAt']===null,'Hatalı tarihte sipariş tarihine dönülmez');
 check(count($financial['refunds'])===1&&isset($financial['refunds'][12345]),'İade talepleri ödenmiş iade olarak kaydedilmez');
 $report=(new \Omnigo\FinanceRefundsReport($db))->read($company,['channel'=>'Hepsiburada','from'=>$month.'-01','to'=>(new DateTimeImmutable('today',$zone))->format('Y-m-d')]);
 $shown=array_column($report['rows'],null,'claimId');
 check($shown[2001]['dateKind']==='claim'&&$shown[2001]['state']==='approved'&&$shown[2001]['amountCents']===null,'Talep günü ve onay durumu korunur');
 check($report['totals']['completedCents']===10005&&$report['totals']['completedCount']===1&&$shown[12345]['dateKind']==='payment','Yalnız teyitli ödeme finansal toplama girer');
 $sale=$db->one("SELECT id,payload FROM records WHERE company_id=? AND kind='sales'",[$company]);$value=json_decode($sale['payload'],true);
 check($value['grossCents']===30025&&$value['returnCents']===10005&&$value['refundsVerified'],'Tam sayfalama sonrası doğru aylık özet');
 check(count(array_filter($calls,fn($u)=>str_contains($u,'offset=10')))===1,'Tam dolu son sayfadan sonra boş sayfa okunur');
allowFinancialVisibility($db,$company);
 $admin=$repo->dashboard(dashboardTestActor($db,'admin'),$company,$month);$client=$repo->dashboard(dashboardTestActor($db,'client',$company),$company,$month);
 check($admin['summary']['netCents']===20020&&\Omnigo\CustomerSensitiveVisibility::redact(\Omnigo\CustomerTurnoverDisplay::project($admin['sales']),['cancellations'=>false,'returns'=>false])===$client['sales'],'Yönetici ve müşteri aynı tutarı okur; iptal/iade kırılımı yalnız Omnigo’da');
 check($repo->dashboard(dashboardTestActor($db,'client',$other),$other,$month)['sales']===[],'Firma izolasyonu');
 $reset=function()use($db,$company){$row=$db->one("SELECT id,payload FROM records WHERE company_id=? AND kind='sync_hepsiburada'",[$company]);$s=json_decode($row['payload'],true);$s['financial']['nextRequestAt']=0;$db->run('UPDATE records SET payload=? WHERE id=?',[json_encode($s),$row['id']]);};
 \Omnigo\ProviderRequestGate::install($db);
 $queue=new SyncQueue($db,['Hepsiburada Satış'=>$sync]);$queue->enqueue($company,'Hepsiburada Satış');
 $due=json_decode($db->one("SELECT payload FROM records WHERE company_id=? AND kind='sync_hepsiburada'",[$company])['payload'],true)['financial']['nextRequestAt'];
 $callCount=count($calls);
 check($queue->runOne(null,['Hepsiburada Satış'],time()+40),'Yerel satış aralığı kontrol edilmeli');
 $job=$db->one("SELECT * FROM jobs WHERE provider='Hepsiburada Satış' AND company_id=?",[$company]);
 $gate=fn()=>$db->one("SELECT retry_until FROM provider_request_gates WHERE provider='hepsiburada' AND company_id=?",[$company]);
 check($job['state']==='pending'&&(int)$job['attempts']===0&&$job['error']===null&&(int)$job['next_run']===$due&&count($calls)===$callCount,'Yerel satış beklemesi yeni istek ve hata oluşturmamalı');
 check($gate()&&(int)$gate()['retry_until']===0,'Satış beklemesi diğer Hepsiburada görevlerini engellememeli');
 $reset();$sync->syncReadOnly($company,time()+40);
 check((int)$db->one("SELECT COUNT(*) n FROM records WHERE company_id=? AND kind='sales'",[$company])['n']===1,'Tekrarlanan görev satış satırı çoğaltmaz');
 $row=$db->one("SELECT id,payload FROM records WHERE company_id=? AND kind='sync_hepsiburada'",[$company]);$held=json_decode($row['payload'],true);$held['isolatedOrderCount']=1;$held['financial']['nextRequestAt']=0;
 $db->run('UPDATE records SET payload=? WHERE id=?',[json_encode($held),$row['id']]);$beforeHeld=$db->one('SELECT payload FROM records WHERE id=?',[$sale['id']])['payload'];
 $sync->syncReadOnly($company,time()+40);check($db->one('SELECT payload FROM records WHERE id=?',[$sale['id']])['payload']===$beforeHeld,'Ayrılan sipariş tamamlanmadan finansal başarı yayımlanmaz');
 $held=json_decode($db->one('SELECT payload FROM records WHERE id=?',[$row['id']])['payload'],true);check(isset($held['financial']['scan']),'Finans taraması beklemede korunur');$held['isolatedOrderCount']=0;$db->run('UPDATE records SET payload=? WHERE id=?',[json_encode($held),$row['id']]);$reset();$sync->syncReadOnly($company,time()+40);
 $before=$db->one('SELECT payload FROM records WHERE id=?',[$sale['id']])['payload'];$rate=true;$reset();
 $db->run("UPDATE jobs SET next_run=0 WHERE provider='Hepsiburada Satış' AND company_id=?",[$company]);
 $queue->runOne(null,['Hepsiburada Satış'],time()+40);
 check((int)$gate()['retry_until']>=time()+179,'Gerçek API sınırı ortak isteklere uygulanmalı');
 check($db->one("SELECT next_run FROM jobs WHERE provider='Hepsiburada Satış'")['next_run']>=time()+179,'Finans kuyruğu Retry-After uygular');
 check($db->one('SELECT payload FROM records WHERE id=?',[$sale['id']])['payload']===$before,'API hatası önceki finansal özeti korur');
 $rate=false;$invalid=true;$reset();fails(fn()=>$sync->syncReadOnly($company,time()+40),422);
 check($db->one('SELECT payload FROM records WHERE id=?',[$sale['id']])['payload']===$before,'Tutarsız tutar atomik olarak reddedilir');
 $invalid=false;$missing=true;$reset();$sync->syncReadOnly($company,time()+40);$s=json_decode($db->one("SELECT payload FROM records WHERE company_id=? AND kind='sync_hepsiburada'",[$company])['payload'],true);
 check(isset($s['pendingOrders']['9912345679'])&&isset($s['financial']['scan']),'Eksik kaynak sipariş sıraya alınır, eksik özet yayımlanmaz');
 check($db->one('SELECT payload FROM records WHERE id=?',[$sale['id']])['payload']===$before,'Eksik siparişte son doğru tutar korunur');
 // A later refund belongs to the original order month, never to the refund payment month.
 $oldOrder=$order;$oldOrder['externalId']='8812345678';$oldOrder['createdAt']='2026-09-30T20:59:59Z';$oldClaim=[...$claim,'orderNumber'=>'8812345678','orderedAt'=>$oldOrder['createdAt'],'refundedAt'=>'2026-10-02T10:00:00+03:00'];
 $db->run("INSERT INTO recent_orders(company_id,provider,external_id,payload,updated) VALUES(?,'hepsiburada',?,?,?)",[$other,$oldOrder['externalId'],json_encode($oldOrder),gmdate('c')]);
 $db->transaction(fn()=>(new HepsiburadaSalesPublisher($db))->publish($other,'2026-09-01T00:00:00+03:00','2026-10-17T12:00:00+03:00',[$oldClaim]));
 $sales=$repo->records($other,'sales',dashboardTestActor($db,'admin'));$by=array_column($sales,null,'month');check($by['2026-09']['returnCents']===10005&&$by['2026-10']['returnCents']===0,'İade siparişin ayından düşülür; Türkiye ay sınırı');
 echo "Hepsiburada satışları: tutar, iptal/iade çakışması, statü, sayfalama, tekrar, firma/rol izolasyonu, kuyruk, atomiklik ve ay sınırı geçti.\n";
}finally{unlink($key);}


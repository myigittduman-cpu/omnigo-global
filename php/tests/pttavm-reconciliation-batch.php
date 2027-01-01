<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,DeliverySchema,ShipmentSchema,NotificationSchema,RecentOrderSchema,IntegrationVault,DeliveryCipher,DeliveryRepository,MarketplaceReadClient,PttavmSyncAdapter,SyncQueue,ReconciliationMonitor,ReconciliationPresentation};
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);}
$db=new Database(['dsn'=>'sqlite::memory:']);$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
DeliverySchema::install($db);ShipmentSchema::install($db);NotificationSchema::migrate($db);RecentOrderSchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'Test'),(2,'Diğer')");
$db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(1,'channels',?,?)",[json_encode(['name'=>'PTT AVM','status'=>'active']),gmdate('c')]);
$key=tempnam(sys_get_temp_dir(),'ptt-batch-');file_put_contents($key,random_bytes(32));
try{
 $vault=new IntegrationVault($db,$key);$cipher=new DeliveryCipher($key);$delivery=new DeliveryRepository($db,$cipher);
 $zone=new DateTimeZone('Europe/Istanbul');$now=new DateTimeImmutable('now',$zone);
 $config=['apiKey'=>'test','accessToken'=>'test','revision'=>'r1','enabled'=>true,'storeName'=>'Test Mağaza','startDate'=>$now->modify('-145 days')->format(DATE_ATOM)];$vault->save(1,$config,'pttavm');
 $requests=[];$failAt=null;$pauseCount=0;$failure=['status'=>429,'retryAfter'=>180];
 $reader=new MarketplaceReadClient(function($url,$headers,$deadline)use(&$requests,&$failAt,&$failure){
     parse_str(parse_url($url,PHP_URL_QUERY),$q);$requests[]=$q+['deadline'=>$deadline];
     return count($requests)===$failAt?$failure:['status'=>200,'body'=>'[]'];
 });
 $adapter=new PttavmSyncAdapter($db,$vault,$delivery,$reader,function()use(&$pauseCount){$pauseCount++;});
 $state=fn()=>json_decode($db->one("SELECT payload FROM records WHERE company_id=1 AND kind='sync_pttavm'")['payload'],true);
 $reset=function()use($db,$state){$s=$state();$s['nextRequestAt']=0;$db->run("UPDATE records SET payload=? WHERE company_id=1 AND kind='sync_pttavm'",[json_encode($s)]);$db->run("UPDATE jobs SET next_run=0 WHERE company_id=1 AND provider='PTT AVM'");};
 (new SyncQueue($db))->enqueue(1,'PTT AVM');$queue=new SyncQueue($db,['PTT AVM'=>$adapter]);
 $queue->runOne(null,null,time()+40);$s=$state();
 check(count($requests)===6&&$pauseCount===4&&!isset($s['scan'])&&!isset($s['reconciliationDraft']),'Beş aylık geçmiş tek sınırlı bütçede tamamlanır');
 check(strtotime($requests[0]['startDate'])>strtotime($requests[1]['startDate']),'Güncel siparişler önce okunur');
 $monitor=new ReconciliationMonitor($db,$cipher);$check=$monitor->check(1,'pttavm',false);
 check($check!==null&&$check['state']==='healthy','Kuyruk tamamlanınca gerçek mutabakat yapılabilir');
 $s['reconciliationCheck']=$check;check(ReconciliationPresentation::summary($s)['state']==='healthy','Tamamlanan kontrol bekliyor olarak gizlenmez');
 $saveState=static function(array $s)use($db):void{
     $db->run("UPDATE records SET payload=? WHERE company_id=1 AND kind='sync_pttavm'",[json_encode($s,JSON_THROW_ON_ERROR)]);
 };
 $reset();$requests=[];$started=time();$queue->runOne(null,null,time()+40);
 check(count($requests)===1&&$state()['reconciliationReference']===$s['reconciliationReference']&&$state()['nextRequestAt']>=$started+60,'Taze geçmişte yalnız güncel siparişler okunur, mutabakat saati değişmez');
 $expired=$state();$expired['reconciliationReference']['capturedAt']=gmdate('c',time()-120);$saveState($expired);
 $reset();$requests=[];$queue->runOne(null,null,time()+40);
 check(count($requests)===6&&$state()['reconciliationReference']['capturedAt']!==$expired['reconciliationReference']['capturedAt'],'120 saniye sonra aynı gün içinde yeni tam tarama başlar');
 $expired=$state();$expired['historyLastSuccessAt']=gmdate('c',time()-120);$saveState($expired);
 $reset();$requests=[];$failAt=3;$queue->runOne(null,null,time()+40);$s=$state();$cursor=$s['scan']['cursor'];$oldRef=$s['reconciliationReference'];
 check(count($requests)===3&&isset($s['scan'])&&$monitor->check(1,'pttavm',false)===null,'429 sonrasında başka istek ve sahte başarılı mutabakat yok');
 check((int)$db->one("SELECT next_run FROM jobs WHERE provider='PTT AVM'")['next_run']>=time()+179,'Retry-After korunur');
 $s['historyLastSuccessAt']=gmdate('c');$saveState($s);
 $reset();$requests=[];$failAt=null;$queue->runOne(null,null,time()+40);
 check((new DateTimeImmutable($requests[1]['startDate'],$zone))->getTimestamp()===strtotime($cursor)&&!isset($state()['scan']),'Kesintiden sonra kaydedilen tarih aralığından devam');
 $config['revision']='r2';$config['startDate']=$now->modify('-300 days')->format(DATE_ATOM);$vault->save(1,$config,'pttavm');$reset();$requests=[];$queue->runOne(null,null,time()+40);
 check(count($requests)===9&&isset($state()['scan'])&&$monitor->check(1,'pttavm',false)===null,'Çok uzun geçmiş sekiz pencere sınırında kalır; eksik kontrol sağlıklı sayılmaz');
 $reset();$requests=[];$queue->runOne(null,null,time()+10);
 check(count($requests)===1&&isset($state()['scan']),'Süre daralınca güncel aktarım korunur ve geçmiş sonraki işe kalır');
 $reset();$requests=[];$before=$state();$started=time();
 $queue->runOne(null,['PTT AVM'],$started+3);
 $job=$db->one("SELECT * FROM jobs WHERE company_id=1 AND provider='PTT AVM'");
 check(!$requests&&$before===$state()&&$job['state']==='pending'&&(int)$job['attempts']===0&&$job['error']===null&&(int)$job['next_run']>$started,
     'İlk bağlantıya süre yetmezse sipariş, başarı zamanı ve hata sayacı değişmeden iş ertelenir');
 $queue->enqueue(2,'PTT AVM');
 $other=$db->one("SELECT * FROM jobs WHERE company_id=2 AND provider='PTT AVM'");
 $reset();$requests=[];$queue->runOne(null,['PTT AVM'],time()+22,[],1);
 check(count($requests)===1&&$state()['scan']===$before['scan']&&$state()['reconciliationDraft']===$before['reconciliationDraft'],
     'Kalan sürede sıradaki mağazanın güncel siparişleri için yer bırakılır, geçmiş ilerletilmez');
 $reset();$requests=[];$deadline=time()+40;$queue->runOne(null,['PTT AVM'],$deadline,[],1);
 check(count($requests)>1&&$requests[0]['deadline']===$deadline&&$requests[1]['deadline']<=$deadline-11&&!isset($state()['scan']),
     'Yeterli sürede geçmiş kaldığı yerden daha kısa bir istek süresiyle devam eder');
 check($other===$db->one("SELECT * FROM jobs WHERE company_id=2 AND provider='PTT AVM'"),'Sıradaki mağazanın işine dokunulmaz');
 $db->run("UPDATE jobs SET next_run=? WHERE company_id=2 AND provider='PTT AVM'",[time()+3600]);
 $expired=$state();$expired['historyLastSuccessAt']=gmdate('c',time()-120);$saveState($expired);
 $reset();$requests=[];$failAt=2;$failure=['status'=>200,'body'=>'{}'];$started=time();
 $queue->runOne(null,['PTT AVM'],time()+40);
 $failed=$state();$job=$db->one("SELECT * FROM jobs WHERE company_id=1 AND provider='PTT AVM'");
 check(count($requests)===2&&(int)$job['attempts']===1&&$job['error']!==null&&$failed['phase']==='error'&&$failed['code']===422
     &&!empty($failed['recentOrders']['historyBackoff'])&&$failed['recentOrders']['historyNextAt']>=$started+300
     &&$failed['historyFailure']['code']===422&&$failed['reconciliationReference']===$expired['reconciliationReference'],
     'İlk geçmiş sayfası geçersizse gerçek hata ve eski mutabakat kanıtı korunur');
 $failAt=null;$reset();$requests=[];$queue->runOne(null,['PTT AVM'],time()+40);
 $waiting=$state();$job=$db->one("SELECT * FROM jobs WHERE company_id=1 AND provider='PTT AVM'");
 check(count($requests)===1&&$job['state']==='pending'&&(int)$job['next_run']<=time()+60
     &&count($waiting['recentOrders']['orderReadCoverage'])===count($failed['recentOrders']['orderReadCoverage'])+1
     &&$waiting['historyFailure']===$failed['historyFailure']&&$waiting['phase']==='error'&&$monitor->check(1,'pttavm',false)===null
     &&(new \Omnigo\IntegrationHealthSnapshot($db))->company(1)['pttavm']['status']==='error',
     'Geçmişteki 422 güncel siparişleri yarım saat durdurmaz ve tek güncel okuma geçmiş hatasını kapatmaz');
 $health=(new \Omnigo\ConnectionHealth($db))->report(['role'=>'admin'])['items'][0];
 check($health['status']==='retry'&&str_contains($health['message'],'Geçmiş'),'Geçmişteki aksama bağlantı ekranında ayrı gösterilir');
 $waiting['recentOrders']['historyNextAt']=time()-1;$saveState($waiting);
 $reset();$requests=[];$queue->runOne(null,['PTT AVM'],time()+40);
 check(isset($state()['scan'])&&isset($state()['historyFailure'])&&$monitor->check(1,'pttavm',false)===null,
     'Yarım kalan tarama düzelme kanıtı olmaz');
 $reset();$requests=[];$queue->runOne(null,['PTT AVM'],time()+40);
 $complete=$state();
 check($complete['phase']==='ready'&&!isset($complete['code'])&&!isset($complete['historyFailure'])
     &&empty($complete['recentOrders']['historyBackoff'])&&!isset($complete['recentOrders']['historyNextAt'])
     &&$monitor->check(1,'pttavm',false)['state']==='healthy','Geçmiş hatası tam taramadan sonra kapanır');
 $complete['historyLastSuccessAt']=gmdate('c',time()-120);$saveState($complete);
 $reset();$requests=[];$failAt=2;$failure=['status'=>403];$queue->runOne(null,['PTT AVM'],time()+40);
 $blocked=$db->one("SELECT * FROM jobs WHERE company_id=1 AND provider='PTT AVM'");
 check($blocked['state']==='blocked'&&$blocked['error']===SyncQueue::AUTHORIZATION_ERROR&&$state()['code']===403,
     'Geçmişteki gerçek yetki reddi işin tamamını engeller');
 $failAt=null;
 for($pass=0;$pass<2;$pass++){$reset();$requests=[];$queue->runOne(null,['PTT AVM'],time()+40);}
 check($state()['phase']==='ready'&&!isset($state()['historyFailure']),'Yetki dönüşü tam tarama doğrulanır');
 \Omnigo\ProviderRequestGate::install($db);
 $due=$state()['nextRequestAt'];$requests=[];
 $db->run("UPDATE jobs SET next_run=0 WHERE company_id=1 AND provider='PTT AVM'");
 check($queue->runOne(null,['PTT AVM'],time()+40),'Yerel bekleme kontrolü çalışmalı');
 $job=$db->one("SELECT * FROM jobs WHERE company_id=1 AND provider='PTT AVM'");
 $gate=$db->one("SELECT retry_until FROM provider_request_gates WHERE company_id=1 AND provider='pttavm'");
 check($job['state']==='pending'&&(int)$job['attempts']===0&&$job['error']===null&&(int)$job['next_run']===$due&&!$requests,'Yerel bekleme hata ve yeni istek oluşturmamalı');
 check($gate&&(int)$gate['retry_until']===0,'Yerel sipariş beklemesi diğer PTT aktarım türlerini engellememeli');
 $expired=$state();$expired['historyLastSuccessAt']=gmdate('c',time()-120);$saveState($expired);
 $reset();$failAt=3;$failure=['status'=>429,'retryAfter'=>180];
 $queue->runOne(null,['PTT AVM'],time()+40);
 $gate=$db->one("SELECT retry_until FROM provider_request_gates WHERE company_id=1 AND provider='pttavm'");
 check((int)$gate['retry_until']>=time()+179&&$state()['code']===429,'Gerçek API sınırı sağlayıcının tüm isteklerinde korunmalı');
 check(!$db->all("SELECT * FROM records WHERE company_id=2"),'Diğer müşteriye yazılmaz');
 echo "PTT AVM: çok aylı tamamlanmış mutabakat, önce güncel aktarım, 429/süre/sayfa sınırı, kaldığı yerden devam ve firma izolasyonu geçti.\n";
}finally{unlink($key);}

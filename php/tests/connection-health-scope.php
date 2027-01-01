<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,Repository,ConnectionHealth,HttpError,MarketplaceServiceHealth,KoctasQuestionAdapter};
function check(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);}
$db=new Database(['dsn'=>'sqlite::memory:']);$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
$repository=new Repository($db);$one=$repository->createCompany('Birinci müşteri');$two=$repository->createCompany('İkinci müşteri');
$health=new ConnectionHealth($db);$admin=['id'=>1,'role'=>'admin'];
foreach([$one,$two] as $company){
 $report=$health->report($admin,0,$company);check($report['company']['id']===$company,'Seçili müşteri');
 check(count($report['items'])===6,'Altı mevcut pazaryeri');check(count(array_unique(array_column($report['items'],'companyId')))===1,'Tek müşteri');
 foreach($report['items'] as $row)check($row['companyId']===$company,'Diğer müşteri görünmez');
 check($report['hasMore']===false,'Şirketler arası sayfalama yok');
}
try{$health->report(['id'=>2,'role'=>'client'],0,$one);throw new RuntimeException('Yetki denetimi eksik');}catch(HttpError $e){check($e->getCode()===403,'Müşteri hesabı erişemez');}
try{$health->report($admin,0,999);throw new RuntimeException('Firma denetimi eksik');}catch(HttpError $e){check($e->getCode()===404,'Bilinmeyen firma');}
$service=new MarketplaceServiceHealth($db);
$db->run("INSERT INTO users VALUES(1,'admin@example.test','Omnigo','hash','admin',NULL)");
$now=time();$stamp=gmdate('c',$now);
// Legacy inbox scans cannot replace the scheduled question worker or its per-company checkpoint.
$db->run("INSERT INTO inbox_jobs(id,company_id,kind,user_id,payload,state,next_run,created) VALUES('health-done',?,'scan',1,'{}','done',?,?)",[$one,$now,$stamp]);
$db->run("INSERT INTO inbox_jobs(id,company_id,kind,user_id,payload,state,next_run,created) VALUES('health-current',?,'scan',1,'{}','pending',?,?)",[$one,$now+120,gmdate('c',$now+1)]);
$readKoctas=static function(int $company)use($service,$db):array {
 $jobs=array_column($db->all('SELECT provider,state,next_run,attempts,error FROM jobs WHERE company_id=?',[$company]),null,'provider');
 return $service->channel($company,'koctas',[],$jobs,true,true)['questions'];
};
$koctas=$readKoctas($one);
check($koctas['status']==='missing_queue'&&$koctas['lastSuccessAt']===null,'Koçtaş görevini eski gelen kutusu taraması karşılamaz.');
foreach([$one,$two] as $company){
 $db->run("INSERT INTO jobs(company_id,provider,state,next_run,attempts) VALUES(?,?,'pending',?,0)",[$company,KoctasQuestionAdapter::JOB,$now+120]);
}
check($readKoctas($one)['status']==='waiting','İlk Koçtaş soru taraması tamamlanmadan başarı gösterilmez.');
$db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,?)',[
 KoctasQuestionAdapter::stateKey($one),json_encode(['phase'=>'ready','lastSuccessAt'=>$stamp,'lastPageAt'=>$stamp],JSON_THROW_ON_ERROR),$now
]);
foreach([['pending',0,'ready'],['pending',1,'retry'],['running',1,'running'],['failed',2,'error'],['blocked',1,'error']]as[$jstate,$attempts,$expected]){
 $db->run('UPDATE jobs SET state=?,attempts=? WHERE company_id=? AND provider=?',[$jstate,$attempts,$one,KoctasQuestionAdapter::JOB]);
 $current=$readKoctas($one);
 check($current['status']===$expected&&$current['lastSuccessAt']===$stamp&&$current['lastProgressAt']===$stamp,'Planlı soru kontrolü ve son başarılı taraması doğru gösterilir.');
 check($current['nextRunAt']===($jstate==='pending'?gmdate('c',$now+120):null),'Yalnız planlanmış istek zamanlanmış gösterilir.');
}
$other=$readKoctas($two);
check($other['status']==='waiting'&&$other['lastSuccessAt']===null&&$other['lastProgressAt']===null,'Soru kontrolü başka mağazaya taşınmaz.');
check($service->channel($one,'koctas',[],[],false,true)['questions']['status']==='not_configured','Bağlanmamış Koçtaş');
check($service->channel($one,'koctas',[],[],true,false)['questions']['status']==='inactive','Pasif Koçtaş');
$jobs=['PTT AVM'=>['state'=>'pending','next_run'=>$now+60,'attempts'=>0]];
$ptt=$service->channel($one,'pttavm',['lastSuccessAt'=>$stamp],$jobs,true,true)['requests'];
check($ptt['status']==='probe'&&$ptt['coverage']==='order_status_returns'&&$ptt['lastSuccessAt']===$stamp,'PTT siparişten gelen iadeler ve son okuma');
$jobs['PTT AVM']['attempts']=1;
check($service->channel($one,'pttavm',['lastSuccessAt'=>$stamp],$jobs,true,true)['requests']['status']==='retry','PTT kaynak hatası tekrar denemede görünür');
$jobs['PTT AVM']=['state'=>'blocked','next_run'=>$now+3600,'attempts'=>2,'error'=>'Pazaryeri yetkisi doğrulanamadı.'];
$denied=$service->channel($one,'pttavm',[],$jobs,true,true)['requests'];
check($denied['status']==='error'&&str_contains($denied['message'],'erişimi reddediyor'),'Yetki hatası güvenli açıklamayla gösterilmeli');
$jobs['PTT AVM']['error']='PRIVATE body token';
$pttFailure=$service->channel($one,'pttavm',[],$jobs,true,true)['requests'];
check($pttFailure['status']==='error'&&$pttFailure['message']==='Siparişteki iptal ve iade durumları okunur. Açık iade taleplerini satıcı panelinden kontrol edin.'
    &&!str_contains(json_encode($pttFailure,JSON_THROW_ON_ERROR),'PRIVATE'),'Ham kuyruk hatası yerine yalnız güvenli kapsam açıklaması gösterilir.');
$jobs=['Yaklaşan: Pazarama'=>['state'=>'pending','next_run'=>$now+3600,'attempts'=>2,'error'=>Omnigo\PazaramaFinanceFailure::MESSAGE]];
check($service->payout($one,'pazarama',$jobs,true,true)['message']===Omnigo\PazaramaFinanceFailure::MESSAGE,'Yalnız tanınan sabit finans açıklaması gösterilir');
$fiesta=$repository->createCompany('FIESTA ANKASTRE');
$db->run('CREATE TABLE inventory_change_events(company_id INT,event_key TEXT,state TEXT,created TEXT,payload TEXT)');
foreach([[$one,'listing_stock'],[$fiesta,'listing_stock'],[$fiesta,'sent']] as $values)
    $db->run('INSERT INTO inventory_change_events(company_id,state) VALUES(?,?)',$values);
check($health->report($admin,0,$fiesta)['company']['pendingListings']===1,'Yalnız seçili mağazanın bekleyen ilanları');
check($health->report($admin,0,$one)['company']['pendingListings']===null,'Ortak stok kapsamı dışında sayı gösterilmez');
$status=new ReflectionMethod(ConnectionHealth::class,'amazonShippingStatus');
$db->run("INSERT INTO application_preferences VALUES(?,'{}',3,0)",["direct_marketplace:$fiesta:amazontr"]);
$key="direct_sync:$fiesta:amazontr:orders";
foreach([[2,'permission_required',null],[3,'permission_required','permission_required'],[3,'PRIVATE',null]] as [$version,$raw,$expected]){
    $sync=['connectionVersion'=>$version,'shippingReport'=>['status'=>$raw,'id'=>'PRIVATE']];
    $db->run('INSERT OR REPLACE INTO application_preferences VALUES(?,?,1,0)',[$key,json_encode($sync,JSON_THROW_ON_ERROR)]);
    check($status->invoke($health,$fiesta)===$expected,'Yalnız geçerli bağlantının izin verilen rapor durumu');
}
echo "Bağlantı kontrolü müşteri ayrımı ve yetki testleri geçti.\n";

// An order stream can recover while the same store's question queue is still failing.
$observed=time();
$saveState=static fn(string $kind,array $state)=>$db->run(
    'INSERT INTO records(company_id,kind,payload,updated) VALUES(?,?,?,?)',
    [$one,$kind,json_encode($state,JSON_THROW_ON_ERROR),gmdate('c',$observed)]
);
$saveState('integration_pazarama',[]);
$saveState('sync_pazarama',['salesPublished'=>true,'watermark'=>gmdate('c',$observed)]);
$saveState('integration_health',['pazarama'=>[
    'open'=>true,'detectedAt'=>gmdate('c',$observed-45),
    'waitingFor'=>['Pazarama'=>gmdate('c',$observed-60),'Pazarama Sorular'=>null],
]]);
$db->run("INSERT INTO jobs(company_id,provider,state,next_run,attempts) VALUES(?,'Pazarama','pending',?,0),(?,'Pazarama Sorular','failed',?,5)",[$one,$observed+60,$one,$observed+60]);
$db->run("INSERT INTO jobs(company_id,provider,state,next_run,attempts,error) VALUES(?,?,'pending',?,3,?)",
    [$one,Omnigo\UpcomingPayoutAdapter::JOBS['pazarama'],$observed+3600,Omnigo\PazaramaFinanceFailure::MESSAGE]);
$readPazarama=static function()use($health,$admin,$one):array {
    $report=$health->report($admin,0,$one);
    return array_column($report['items'],null,'channel')['Pazarama'];
};
$item=$readPazarama();
$payout=$item['services']['payouts'];
check($payout['status']==='retry'&&$payout['failedScans']===3&&$payout['message']===Omnigo\PazaramaFinanceFailure::MESSAGE,
    'Pazarama MER-2 açıklaması aktarım özeti için hizmet alanına taşınır.');
check($item['status']==='ready'&&$item['services']['questions']['status']==='error','Sipariş yeniden başarılı olsa da açık soru arızası kendi durumunda görünür');
$db->run("UPDATE jobs SET state='running' WHERE company_id=? AND provider='Pazarama'",[$one]);
check($readPazarama()['status']==='ready','Bir sonraki arka plan çalışması, son sağlıklı sipariş durumunu değiştirmez');
$db->run("UPDATE jobs SET attempts=1,lease_until=? WHERE company_id=? AND provider='Pazarama'",[time()+90,$one]);
check($readPazarama()['status']==='ready','A fresh order success survives an active first poll');
$db->run("UPDATE jobs SET attempts=2 WHERE company_id=? AND provider='Pazarama'",[$one]);
check($readPazarama()['status']==='error','An open incident survives an active retry');
$db->run("UPDATE jobs SET attempts=1,lease_until=? WHERE company_id=? AND provider='Pazarama'",[time()-1,$one]);
check($readPazarama()['status']==='error','An expired lease cannot confirm recovery');
$db->run("UPDATE jobs SET state='pending',attempts=0,lease_until=NULL WHERE company_id=? AND provider='Pazarama'",[$one]);
$db->run("UPDATE records SET payload=? WHERE company_id=? AND kind='sync_pazarama'",[json_encode(['salesPublished'=>true,'watermark'=>gmdate('c',$observed-60)],JSON_THROW_ON_ERROR),$one]);
check($readPazarama()['status']==='error','Arızadan önceki başarılı kontrol arızayı kapatmaz');
$db->run("UPDATE jobs SET state='pending',attempts=0 WHERE company_id=? AND provider='Pazarama Sorular'",[$one]);
$saveState('sync_pazarama_questions',['phase'=>'syncing','lastPageAt'=>gmdate('c',$observed)]);
check($readPazarama()['services']['questions']['status']==='running','A new page is progress, not a completed recovery');
$db->run("UPDATE records SET payload=? WHERE company_id=? AND kind='sync_pazarama_questions'",[json_encode([
    'phase'=>'syncing','lastSuccessAt'=>gmdate('c',$observed-120),'lastPageAt'=>gmdate('c',$observed)
],JSON_THROW_ON_ERROR),$one]);
check($readPazarama()['services']['questions']['status']==='running','Recent pre-incident completion must not obscure fresh scan progress');
$db->run("UPDATE jobs SET attempts=1 WHERE company_id=? AND provider='Pazarama Sorular'",[$one]);
check($readPazarama()['services']['questions']['status']==='error','A new retry stays visible');
$db->run("UPDATE jobs SET attempts=0 WHERE company_id=? AND provider='Pazarama Sorular'",[$one]);
$db->run("UPDATE records SET payload=? WHERE company_id=? AND kind='sync_pazarama_questions'",[json_encode(['phase'=>'syncing','lastPageAt'=>gmdate('c',$observed-600)],JSON_THROW_ON_ERROR),$one]);
check($readPazarama()['services']['questions']['status']==='error','Old progress does not suppress an incident');
$db->run("UPDATE records SET payload=? WHERE company_id=? AND kind='sync_pazarama_questions'",[json_encode(['lastSuccessAt'=>gmdate('c',$observed)],JSON_THROW_ON_ERROR),$one]);
check($readPazarama()['services']['questions']['status']==='ready','Diğer kapsam açık olsa da doğrulanmış soru aktarımı kendi durumunda iyileşir');

// Older test/restored schemas may not yet have finance storage. The health screen
// must remain readable; once installed, PTT question evidence is store scoped.
\Omnigo\FinanceSchema::install($db);
$db->run('INSERT INTO finance_sync(company_id,provider,payload,version) VALUES(?,?,?,1)',[$one,\Omnigo\PttavmQuestionClient::STATE_KEY,json_encode(['lastSuccessAt'=>$stamp])]);
$db->run("INSERT INTO jobs(company_id,provider,state,next_run,attempts) VALUES(?,'PTT AVM Sorular','pending',?,0)",[$one,$now+60]);
$db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(?,'integration_pttavm','{}',?)",[$one,$stamp]);
$pttHealth=array_column($health->report($admin,0,$one)['items'],null,'channel')['PTT AVM']['services']['questions'];
check($pttHealth['status']==='ready'&&$pttHealth['lastSuccessAt']===$stamp,'Finans şeması kuruluysa gerçek PTT soru durumu okunur.');
$otherPtt=array_column($health->report($admin,0,$two)['items'],null,'channel')['PTT AVM']['services']['questions'];
check($otherPtt['status']==='not_configured'&&$otherPtt['lastSuccessAt']===null,'Diğer mağazaya soru tarihi sızmaz.');

$old=gmdate('c',$now-1800);
$saveState('integration_idefix',[]);
$saveState('sync_idefix',['lastSuccessAt'=>$old,'watermark'=>$old,'startDate'=>'2026-11-01T00:00:00Z','ordersPublished'=>true,
    'recentOrders'=>['lastSuccessAt'=>$stamp,'watermark'=>$now]]);
$db->run("INSERT INTO jobs(company_id,provider,state,next_run,attempts) VALUES(?,'idefix','pending',?,0)",[$one,$now+60]);
$idefix=array_column($health->report($admin,0,$one)['items'],null,'channel')['idefix'];
check($idefix['status']==='ready'&&$idefix['lastSuccessAt']===$stamp,'Yeni sipariş kontrolü başarılıysa eski arşiv saati bağlantıyı arızalı göstermez.');
$db->run("UPDATE records SET payload=? WHERE company_id=? AND kind='integration_health'",[json_encode(['idefix'=>[
    'open'=>true,'detectedAt'=>gmdate('c',$now-600),'waitingFor'=>['idefix'=>gmdate('c',$now-700)]
]],JSON_THROW_ON_ERROR),$one]);
$readIdefix=static fn()=>array_column($health->report($admin,0,$one)['items'],null,'channel')['idefix']['status'];
$db->run("UPDATE jobs SET state='running',attempts=1,lease_until=? WHERE company_id=? AND provider='idefix'",[$now+90,$one]);
check($readIdefix()==='ready','A first poll retains verified recent order coverage');
$db->run("UPDATE jobs SET attempts=2 WHERE company_id=? AND provider='idefix'",[$one]);
check($readIdefix()==='error','Retry cannot hide an incident');
$db->run("UPDATE jobs SET attempts=1 WHERE company_id=? AND provider='idefix'",[$one]);
foreach([360=>'running',650=>'error',1200=>'error'] as $age=>$expected){
    $db->run("UPDATE records SET payload=? WHERE company_id=? AND kind='sync_idefix'",[json_encode([
        'watermark'=>gmdate('c',$now-$age),'ordersPublished'=>true,'startDate'=>'2026-11-01T00:00:00Z'
    ],JSON_THROW_ON_ERROR),$one]);
    check($readIdefix()===$expected,'Only a post-incident read supports an active poll');
}
check(\Omnigo\SyncFreshness::recentOrderSuccess(['recentOrders'=>['lastSuccessAt'=>$stamp,'watermark'=>$now-3600]],$old)===$old,'Geçmişe yetişen tarama güncel aktarım sayılmaz.');
check(\Omnigo\SyncFreshness::recentOrderSuccess(['recentOrders'=>['lastSuccessAt'=>$stamp]],$old)===$old,'Tamamlanmış kapsama kanıtı olmadan saat güncellenmez.');

// Pazarama support case 3587773: an empty feed is not a verified zero payout.
Omnigo\RecentOrderSchema::install($db);
$db->run("DELETE FROM application_preferences WHERE preference_key=?",["direct_marketplace:$fiesta:amazontr"]);
$job=Omnigo\UpcomingPayoutAdapter::JOBS['pazarama'];
$db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(?,'integration_pazarama','{}',?)",[$fiesta,$stamp]);
$db->run("INSERT INTO jobs(company_id,provider,state,next_run,attempts,error) VALUES(?,?,'pending',?,400,?)",
    [$fiesta,$job,$now+3600,Omnigo\PazaramaFinanceFailure::MESSAGE]);
$warnings=static fn():array=>$service->payoutWarnings($fiesta,['Pazarama']);
check($warnings()[0]['status']==='retry','Doğrulanmış sipariş taraması yoksa MER-2 korunur.');
$db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(?,'sync_pazarama',?,?)",
    [$fiesta,json_encode(['salesPublished'=>true,'watermark'=>$old]),$stamp]);
check($warnings()[0]['status']==='retry','Eski sipariş kontrolü boş dönem kanıtı sayılmaz.');
$db->run("UPDATE records SET payload=? WHERE company_id=? AND kind='sync_pazarama'",
    [json_encode(['salesPublished'=>true,'watermark'=>$old,'recentOrders'=>['lastSuccessAt'=>$stamp,'watermark'=>$now]]),$fiesta]);
check($warnings()[0]['status']==='retry','Generic MER-2 must stay actionable even without orders.');
$db->run('UPDATE jobs SET error=? WHERE company_id=? AND provider=?',[Omnigo\PazaramaFinanceFailure::NO_CONTENT,$fiesta,$job]);
check($warnings()===[['channel'=>'Pazarama','status'=>'no_records']],'Boş Fiesta hakedişleri yalnız ilgili kanalda bilgi olarak gösterilir.');
$payout=array_column($health->report($admin,0,$fiesta)['items'],null,'channel')['Pazarama']['services']['payouts'];
check($payout['status']==='no_records'&&$payout['failedScans']===0&&$payout['nextRunAt']===gmdate('c',$now+3600)
    &&$payout['lastSuccessAt']===null&&$payout['count']===null,'Sahte başarı veya sıfır tutar üretilmeden tarama sürer.');
$pending=$db->one('SELECT state,next_run,attempts,error FROM jobs WHERE company_id=? AND provider=?',[$fiesta,$job]);
check($pending['attempts']===400&&$pending['next_run']===$now+3600,'Kuyruk değiştirilmez.');
foreach([['state'=>'blocked'],['error'=>'other'],['next_run'=>$now-3600]] as $change){
    $result=$service->payout($fiesta,'pazarama',[$job=>$change+$pending],true,true);
    check($result['status']===($change===['state'=>'blocked']?'error':'retry'),'Gerçek arızalar ve gecikmiş kuyruk korunur.');
}
$db->run("INSERT INTO recent_orders(company_id,provider,external_id,payload,updated) VALUES(?,'pazarama','test','{}',?)",[$fiesta,$stamp]);
check($warnings()[0]['status']==='retry','İlk güncel sipariş geldiğinde MER-2 yeniden görünür.');
$db->run('DELETE FROM recent_orders WHERE company_id=?',[$fiesta]);
$db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(?,'order_pazarama','{}',?)",[$fiesta,$stamp]);
check($warnings()[0]['status']==='retry','Kayıtlı satış varsa boş hakediş varsayılmaz.');
$db->run("DELETE FROM records WHERE company_id=? AND kind='order_pazarama'",[$fiesta]);
$db->run('INSERT INTO finance_sync(company_id,provider,payload,version) VALUES(?,?,?,1)',
    [$fiesta,Omnigo\UpcomingPayoutAdapter::stateKey('pazarama'),json_encode(['published'=>['days'=>['2026-12-22'=>100]]])]);
check($warnings()[0]['status']==='retry','Önceden alınmış hakedişler varsa hata görünür kalır.');
$terzi=$repository->createCompany('TERZİOĞLU SHOP');
foreach([$terzi,$two] as $id){
    $db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(?,'sync_pazarama',?,?)",
        [$id,json_encode(['salesPublished'=>true,'watermark'=>gmdate('c')]),$stamp]);
}
$db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(?,'integration_pazarama','{}',?)",[$terzi,$stamp]);
check(!$service->emptyPazaramaPeriod($two),'Out-of-scope stores cannot enter the empty period path.');
$failure=new class implements Omnigo\ReadOnlyAdapter {
    public function syncReadOnly(int $companyId,int $deadline): void {throw new Omnigo\PazaramaFinanceFailure(true);}
};
foreach([$job, Omnigo\PazaramaCommissionAdapter::JOB] as $name){
    $db->run("INSERT INTO jobs(company_id,provider,state,next_run,attempts) VALUES(?,?,'pending',?,400)",[$terzi,$name,$now]);
    $queue=new Omnigo\SyncQueue($db,[$name=>$failure]);
    check($queue->runOne($now,[$name],null,[],$terzi),'Finance probe not claimed');
    $waiting=$db->one("SELECT * FROM jobs WHERE company_id=? AND provider=?",[$terzi,$name]);
    check($waiting['state']==='pending'&&(int)$waiting['attempts']===0&&$waiting['next_run']>=$now+3600
        &&$waiting['error']===Omnigo\PazaramaFinanceFailure::NO_CONTENT,'Empty period must retain diagnostic and retry');
}
$financeAlerts = static fn(): array => array_filter(Omnigo\TransferSnapshot::collect($db)['stores'][$terzi]['queueErrors'],
    static fn(array $item): bool => in_array($item['provider'], ['unknown','pazarama'], true));
check(!$financeAlerts(), 'Scheduled empty finance probes must not generate alerts');
$db->run('UPDATE jobs SET next_run=? WHERE company_id=? AND provider=?',[$now-180,$terzi,$job]);
check(count($financeAlerts())===1, 'An overdue finance probe must remain visible');
$db->run('UPDATE jobs SET next_run=? WHERE company_id=? AND provider=?',[$now+3600,$terzi,$job]);
$payout=$service->payout($terzi,'pazarama',[$job=>$waiting],true,true);
check($payout['status']==='no_records'&&$payout['count']===null&&$payout['lastSuccessAt']===null,'No false payout confirmation');
$db->run("INSERT INTO recent_orders(company_id,provider,external_id,payload,updated) VALUES(?,'pazarama','first','{}',?)",[$terzi,$stamp]);
check($service->payout($terzi,'pazarama',[$job=>$waiting],true,true)['status']==='retry','First order must surface outstanding finance errors immediately');
check(array_column($financeAlerts(),'provider')===['pazarama','pazarama'], 'First order must expose both probes under Pazarama');
Omnigo\PazaramaCommissionAdapter::resumeAfterFirstOrder($db);
foreach([$job, Omnigo\PazaramaCommissionAdapter::JOB] as $type){
    $resumed=$db->one('SELECT * FROM jobs WHERE company_id=? AND provider=?',[$terzi,$type]);
    check((int)$resumed['next_run']<=time() && $resumed['error']===Omnigo\PazaramaFinanceFailure::MESSAGE,'First order must wake both probes without clearing errors');
}
check((int)$db->one('SELECT next_run FROM jobs WHERE company_id=? AND provider=?',[$fiesta,$job])['next_run']===$now+3600,'Other store schedule must stay unchanged');
check($queue->runOne(time(),[$name],null,[],$terzi),'Follow-up probe not claimed');
Omnigo\PazaramaCommissionAdapter::resumeAfterFirstOrder($db);
check((int)$db->one('SELECT next_run FROM jobs WHERE company_id=? AND provider=?',[$terzi,$name])['next_run']>=$now+3600,'An active failure must keep its cooldown');
check((int)$db->one("SELECT attempts FROM jobs WHERE company_id=? AND provider=?",[$terzi,$name])['attempts']===1,'Active periods count failures');

// Only an actual, current panel observation is evidence of estimated payouts.
$finance=new Omnigo\FinanceStore($db);
$panelHealth=new MarketplaceServiceHealth($db,[],static fn():int=>$now);
foreach(['idefix','pttavm'] as $provider){
    $db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(?,?,'{}',?)",[$fiesta,'integration_'.$provider,$stamp]);
    $connection=(new Omnigo\UpcomingPayoutStore($db))->connection($fiesta,$provider);
    $key=Omnigo\UpcomingPayoutAdapter::stateKey($provider);
    $valid=['connection'=>$connection,'checkedAt'=>$now-75,'days'=>[gmdate('Y-m-d',$now+86400)=>2500]];
    foreach([['connection'=>'obsolete'],['checkedAt'=>$now+1],['checkedAt'=>$now-3601],['days'=>[]],['days'=>['invalid'=>0]],[]] as $override){
        $finance->writeState($fiesta,$key,['published'=>$override+$valid],$finance->state($fiesta,$key));
        $result=$panelHealth->channel($fiesta,$provider,[],[],true,true)['payouts'];
        if($override){
            check(empty($result['readVerified'])&&!isset($result['coverage']),$provider.' must not verify invalid panel data');
            continue;
        }
        check($result['status']==='probe'&&$result['readVerified']&&$result['coverage']==='estimated_payouts'
            &&$result['lastSuccessAt']===gmdate('c',$now-75)&&$result['count']===1
            &&str_contains($result['message'],'tahmini hakediş')&&str_contains($result['message'],'Banka tahsilatı ayrıca doğrulanır'),
            $provider.' must retain exact panel time and distinguish estimated payments');
        check(!isset($panelHealth->channel($terzi,$provider,[],[],true,true)['payouts']['coverage']),'No cross-store evidence');
    }
}

// Verify isolated wake-up after profitability reconciliation.
Omnigo\ProfitabilitySchema::install($db);
$db->run("UPDATE jobs SET attempts=0,error=?,next_run=? WHERE company_id=? AND provider=?",[Omnigo\PazaramaFinanceFailure::NO_CONTENT,$now+3600,$fiesta,$job]);
$insertOrder="INSERT INTO profitability_orders(company_id,provider,external_id,order_number,ordered_at) VALUES(?,?,?,?,?)";
foreach(['n11','pazarama'] as $market){
    $db->run($insertOrder,[$fiesta,$market,'test','123',$now]);
    Omnigo\PazaramaCommissionAdapter::resumeAfterFirstOrder($db);
    $due=(int)$db->one('SELECT next_run FROM jobs WHERE company_id=? AND provider=?',[$fiesta,$job])['next_run'];
    check(($due<=time())===($market==='pazarama'),'Only a Pazarama order may wake the finance job');
}

// Web feed diagnostics are scoped to the selected Vizyona account, never a global report.
check(!isset($health->report($admin,0,$one)['vizyonaWeb']),'Different company name must not unlock web diagnostics');
$db->run('UPDATE companies SET name=? WHERE id=?',['VİZYONA',$one]);
$web=$health->report($admin,0,$one)['vizyonaWeb']??[];
check(isset($web['configured'],$web['sourceState'])&&!array_diff(array_keys($web),['configured','sourceState','attemptedAt']),'Only web source health is exposed');
check(!isset($health->report($admin,0,$two)['vizyonaWeb'])&&!isset($health->report($admin)['vizyonaWeb']),'Web status belongs to one selected store');

// A worker's first unexpired lease must not invalidate an already verified order recovery.
foreach(['n11'=>'n11','pttavm'=>'PTT AVM'] as $key=>$channel){
    $base=['lastSuccessAt'=>gmdate('c',$now-30),'watermark'=>gmdate('c',$now-30),'startDate'=>'2026-11-01T00:00:00Z',
        $key==='n11'?'salesPublished':'ordersPublished'=>true];
    if($key==='n11')$saveState('integration_n11',[]);
    $saveState('sync_'.$key,$base);
    $db->run("UPDATE records SET payload=? WHERE company_id=? AND kind='integration_health'",[json_encode([$key=>[
        'open'=>true,'detectedAt'=>gmdate('c',$now-600),'waitingFor'=>[$channel=>gmdate('c',$now-700)]
    ]],JSON_THROW_ON_ERROR),$one]);
    $db->run("INSERT INTO jobs(company_id,provider,state,next_run,attempts,lease_until) VALUES(?,?,'running',?,1,?)",[$one,$channel,$now,$now+90]);
    $reportStatus=static fn()=>array_column($health->report($admin,0,$one)['items'],null,'channel')[$channel]['status'];
    check($reportStatus()==='ready','A verified order read survives the next poll for '.$key);
    foreach([['lastSuccessAt'=>gmdate('c',$now-180)],['phase'=>'error'],['failure'=>true],
        ['recentOrders'=>['historyBackoff'=>true]],['financialSnapshotHeld'=>true]] as $change){
        $db->run('UPDATE records SET payload=? WHERE company_id=? AND kind=?',[json_encode($change+$base,JSON_THROW_ON_ERROR),$one,'sync_'.$key]);
        check($reportStatus()==='error','An old, incomplete or failed read cannot prove recovery for '.$key);
    }
    $db->run('UPDATE records SET payload=? WHERE company_id=? AND kind=?',[json_encode($base,JSON_THROW_ON_ERROR),$one,'sync_'.$key]);
    foreach([[2,$now+60],[1,$now-1]] as [$attempts,$until]){
        $db->run('UPDATE jobs SET attempts=?,lease_until=? WHERE company_id=? AND provider=?',[$attempts,$until,$one,$channel]);
        check($reportStatus()==='error','Retries and expired claims must not clear the incident for '.$key);
    }
}

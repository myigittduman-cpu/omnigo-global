<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,IntegrationHealthSnapshot,SyncFreshness};
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);}
$db=new Database(['dsn'=>'sqlite::memory:']);$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
$db->run("CREATE TABLE finance_sync(company_id INT,provider TEXT,payload TEXT)");$db->run("INSERT INTO companies VALUES(1,'Örnek')");
$now=time();$db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(1,'channels',?,?)",[json_encode(['name'=>'n11','status'=>'active']),gmdate('c',$now)]);
$db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(1,'integration_n11','{}',?)",[gmdate('c',$now)]);
$db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(1,'sync_n11',?,?)",[json_encode(['lastSuccessAt'=>gmdate('c',$now),'phase'=>'ready']),gmdate('c',$now)]);
$db->run("INSERT INTO jobs(company_id,provider,state,next_run) VALUES(1,'n11','pending',?),(1,'n11 Hakediş','pending',?)",[$now+1000,$now+3600]);
$db->run("INSERT INTO finance_sync VALUES(1,'n11',?)",[json_encode(['lastSuccessAt'=>gmdate('c',$now-3600)])]);
$health=new IntegrationHealthSnapshot($db);
foreach([119=>'healthy',120=>'healthy',121=>'warning',300=>'warning',301=>'error'] as $age=>$expected)check($health->company(1,$now+$age)['n11']['status']===$expected,'Gecikme sınırı: '.$age);
check($health->company(1,$now+301)['n11']['requiredJobs']===['n11'],'Hakediş kuyruğu yanlış gecikme üretmemeli');
$db->run("UPDATE records SET payload=? WHERE kind='channels'",[json_encode(['name'=>'n11','status'=>'inactive'])]);check($health->company(1,$now+301)['n11']['status']==='inactive','Pasif bağlantı uyarılmamalı');
$db->run("INSERT INTO companies VALUES(2,'Diğer')");
foreach(['koctas'=>Omnigo\KoctasQuestionAdapter::JOB,'pttavm'=>Omnigo\PttavmQuestionClient::JOB] as $provider=>$questionJob){
    $channel=IntegrationHealthSnapshot::PROVIDERS[$provider];
    $stamp=gmdate('c',$now);
    foreach(['channels'=>['name'=>$channel,'status'=>'active'],'integration_'.$provider=>[],
        'sync_'.$provider=>['lastSuccessAt'=>$stamp],'sync_'.$provider.'_questions'=>['lastSuccessAt'=>$stamp]] as $kind=>$value){
        $db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(1,?,?,?)",[$kind,json_encode($value),$stamp]);
    }
    foreach([$channel,$questionJob] as $job)$db->run("INSERT INTO jobs(company_id,provider,state,next_run) VALUES(1,?,'pending',?)",[$job,$now+60]);
    $incident=['detectedAt'=>gmdate('c',$now-30),'waitingFor'=>[$questionJob=>null]];
    $write=function(int $id,array $state)use($db,$provider){
        $json=json_encode($state,JSON_THROW_ON_ERROR);
        if($provider==='koctas'){
            $db->run("INSERT OR REPLACE INTO application_preferences VALUES(?,?,1,0)",[Omnigo\KoctasQuestionAdapter::stateKey($id),$json]);
        }else{
            $db->run("DELETE FROM finance_sync WHERE company_id=? AND provider=?",[$id,Omnigo\PttavmQuestionClient::STATE_KEY]);
            $db->run("INSERT INTO finance_sync VALUES(?,?,?)",[$id,Omnigo\PttavmQuestionClient::STATE_KEY,$json]);
        }
    };
    $read=fn()=>$health->company(1,$now)[$provider];
    $write(2,['lastSuccessAt'=>$stamp]);
    check($read()['jobs'][$questionJob]['successAt']===null,'Another store or a legacy record must not prove recovery.');
    foreach([['phase'=>'verified','checkedAt'=>$stamp,'watermark'=>$stamp],['lastSuccessAt'=>gmdate('c',$now-60)],
             ['phase'=>'syncing','lastSuccessAt'=>$stamp],['failure'=>['code'=>429],'lastSuccessAt'=>$stamp]] as $partial){
        $write(1,$partial);
        check(!IntegrationHealthSnapshot::recovered($read(),$incident),'Incomplete or stale scan must not resolve '.$questionJob);
    }
    $write(1,['phase'=>'ready','lastSuccessAt'=>$stamp]);
    check(IntegrationHealthSnapshot::recovered($read(),$incident),'A complete new scan must resolve '.$questionJob);
}
echo "Aktarım tazeliği, hakediş ayrımı, pasif bağlantılar ve mağazaya özel soru aktarım kanıtları geçti.\n";

<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{Database,IntegrationVault,KoctasQuestionAdapter,MarketplaceServiceHealth,ProviderRequestGate,SyncFailure,SyncQueue};

function check(bool $ok,string $message): void
{
    if(!$ok) throw new RuntimeException($message);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
$db->run("INSERT INTO companies VALUES(1,'Firma A'),(2,'Firma B')");
$db->run("INSERT INTO company_profiles(company_id,payload) VALUES(2,?)",['{"setupOptions":{"live":[]}}']);
$key=tempnam(sys_get_temp_dir(),'koctas-questions-');
file_put_contents($key,random_bytes(32));
try {
    $vault=new IntegrationVault($db,$key);
    foreach([1,2] as $company) $vault->save($company,['enabled'=>true,'shopId'=>$company,'apiKey'=>'test']);
    $seen=[];
    $adapter=new KoctasQuestionAdapter($db,$vault,function(array $config,?string $cursor)use(&$seen):array{
        $seen[]=[(int)$config['shopId'],$cursor];
        return $cursor===null?['data'=>[],'next_page_token'=>'ikinci']:['data'=>[]];
    });
    $job=KoctasQuestionAdapter::JOB;
    check(ProviderRequestGate::jobProvider($job)==='koctas','Koçtaş istek kilidi kullanılmalı.');
    $queue=new SyncQueue($db,[$job=>$adapter]);
    KoctasQuestionAdapter::schedule($db,$vault,$queue);
    KoctasQuestionAdapter::schedule($db,$vault,$queue);
    check(count($db->all('SELECT id FROM jobs'))===1,'Kuyruk tekil ve mağaza kapsamında olmalı.');
    $health=fn()=>(new MarketplaceServiceHealth($db))->channel(
        1,'koctas',[],[$job=>$db->one('SELECT * FROM jobs WHERE company_id=1')],true,true
    )['questions'];
    check($queue->runOne(null,[$job]),'İlk sayfa kuyruktan işlenmeli.');
    check($health()['status']==='running'&&$health()['lastSuccessAt']===null,'İlk sayfa başarı olarak gösterilmemeli.');
    $keyName=KoctasQuestionAdapter::stateKey(1);
    $row=$db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',[$keyName]);
    $state=json_decode($row['preference_value'],true,32,JSON_THROW_ON_ERROR);
    $state['nextRequestAt']=0;
    $db->run('UPDATE application_preferences SET preference_value=? WHERE preference_key=?',[json_encode($state,JSON_THROW_ON_ERROR),$keyName]);
    $db->run('UPDATE jobs SET next_run=0');
    check($queue->runOne(null,[$job]),'Son sayfa kuyruktan işlenmeli.');
    check($seen===[[1,null],[1,'ikinci']],'Sonraki sayfa aynı mağazanın kaldığı yerden başlamalı.');
    check($health()['status']==='ready'&&$health()['lastSuccessAt']!==null,'Tamamlanan okuma sağlıklı gösterilmeli.');
    try {
        $adapter->syncReadOnly(2,time()+30);
        throw new RuntimeException('Kapalı mağaza okundu.');
    } catch(SyncFailure $error) {
        check($error->httpStatus===403,'Kapalı mağaza için okuma engellenmeli.');
    }
    echo "Koçtaş soru kuyruğu, sayfalama ve mağaza yalıtımı doğrulandı.\n";
} finally {
    unlink($key);
}

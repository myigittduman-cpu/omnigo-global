<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,CustomerTransferStart,StoreSetupRun,DirectMarketplaceStore,DirectMarketplaceConnections,
    DirectMarketplaceSyncAdapter,NotificationSchema,RecentOrderSchema,InventorySchema,IntegrationImportSchema,
    FinanceSchema,DirectMarketplaceTransfers,HttpError};
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
NotificationSchema::migrate($db);
RecentOrderSchema::install($db);
IntegrationImportSchema::install($db);
StoreSetupRun::install($db);
FinanceSchema::install($db);
$db->run("INSERT INTO companies VALUES(10,'Example'),(11,'Other')");
$db->run("INSERT INTO users VALUES(1,'admin@example.test','Test','-', 'admin',NULL)");
$profile=['setupOptions'=>['live'=>['orders'],'manual'=>[]],'workspacePolicy'=>['inventory'=>['mode'=>'marketplace']]];
foreach([10,11] as $id)$db->run('INSERT INTO company_profiles(company_id,payload,version) VALUES(?,?,1)',[$id,json_encode($profile)]);
$key=tempnam(sys_get_temp_dir(),'og-setup-');
function checkSetup(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
try{
    file_put_contents($key,random_bytes(32));
    $actor=['id'=>1,'role'=>'admin'];
    $direct=new DirectMarketplaceConnections($db,new DirectMarketplaceStore($db,$key));
    foreach([10,11] as $id)$direct->saveStore($id,'mediamarkt',['version'=>0,'storeName'=>'Example','action'=>'add'],$actor);
    $start=new CustomerTransferStart($db,$key);
    $input=['profileVersion'=>1,'connections'=>['mediamarkt'=>['marketVersion'=>1,'version'=>1,
        'apiHost'=>'https://mediamarktsaturn.mirakl.net','shopId'=>'42','apiKey'=>'fixture-key']]];
    $result=$start->request($actor,10,$input,true);
    checkSetup($result['markets']->mediamarkt['state']==='scheduled','Direct marketplace was not scheduled');
    $plan=$db->one('SELECT plan FROM store_setup_runs WHERE company_id=10')['plan'];
    checkSetup(!str_contains($plan,'fixture-key'),'Credentials exposed');
    try{$start->request($actor,10,$input,true);throw new RuntimeException('Stale credentials accepted');}
    catch(HttpError $error){}
    $start->request($actor,10,['profileVersion'=>1,'connections'=>[]],true);
    checkSetup($db->one('SELECT plan FROM store_setup_runs WHERE company_id=10')['plan']===$plan,'Retry replaced plan');
    $events=static function(int $company)use($db):array{
        return array_map(static function(array $row):string{
            $data=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
            checkSetup($data['recipientId']===1&&$data['audience']==='admin','Invalid recipient');
            return $data['events'][0];
        },$db->all("SELECT payload FROM order_notifications WHERE company_id=? AND payload LIKE '%store_setup_%' ORDER BY id",[$company]));
    };
    StoreSetupRun::check($db,10,$key);
    checkSetup($events(10)===[StoreSetupRun::STARTED],'Unexpected notification during normal wait');
    $job=DirectMarketplaceTransfers::jobs('mediamarkt')['orders'];
    $db->run("UPDATE jobs SET state='failed' WHERE company_id=10 AND provider=?",[$job]);
    StoreSetupRun::check($db,10,$key);
    StoreSetupRun::check($db,10,$key);
    checkSetup($events(10)===[StoreSetupRun::STARTED,StoreSetupRun::ISSUE],'Missing or repeated failure event');
    $db->run("UPDATE jobs SET state='pending' WHERE company_id=10 AND provider=?",[$job]);
    $state=static function(string $type,int $version,array $extra=[])use($db,$key):void{
        $progress=$extra+['lastCompletedAt'=>gmdate('c'),'connectionVersion'=>$version,'comparison'=>['state'=>'healthy']];
        $db->run('INSERT OR REPLACE INTO application_preferences VALUES(?,?,1,?)',
            [DirectMarketplaceSyncAdapter::stateKey(10,'mediamarkt',$type),json_encode($progress),time()]);
        StoreSetupRun::check($db,10,$key);
    };
    $state('orders',2);
    $state('reconciliation',1);
    checkSetup(StoreSetupRun::status($db,10)['state']==='waiting','Stale comparison accepted');
    $state('reconciliation',2,['page'=>2]);
    checkSetup(StoreSetupRun::status($db,10)['state']==='waiting','Partial comparison accepted');
    $state('reconciliation',2);
    checkSetup($events(10)===[StoreSetupRun::STARTED,StoreSetupRun::ISSUE,StoreSetupRun::EVENT],'Completion mismatch');
    $start->request($actor,11,['profileVersion'=>1,'connections'=>[]],true);
    StoreSetupRun::check($db,11,$key);
    checkSetup($events(11)===[StoreSetupRun::ISSUE],'Missing credentials must not produce start or completion');
    $db->run("INSERT INTO companies VALUES(12,'Classic')");
    $profile['setupOptions']['live']=['orders','returns','payments'];
    $db->run('INSERT INTO company_profiles(company_id,payload,version) VALUES(?,?,1)',[12,json_encode($profile)]);
    $channel=['name'=>'PTT AVM','storeName'=>'Example','status'=>'active'];
    $db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(12,'channels',?,?)",[json_encode($channel),gmdate('c')]);
    $ptt=['version'=>0,'marketVersion'=>1,'apiKey'=>'fixture','accessToken'=>'fixture'];
    $result=$start->request($actor,12,['profileVersion'=>1,'connections'=>['pttavm'=>$ptt]],true);
    checkSetup($result['markets']->pttavm['state']==='scheduled','Classic marketplace was not scheduled');
    $db->run("UPDATE integration_import_runs SET state='complete',finished_at=? WHERE company_id=12",[gmdate('c')]);
    StoreSetupRun::check($db,12,$key);
    checkSetup($events(12)===[StoreSetupRun::STARTED],'Premature completion without return evidence');
    $revision=$db->one('SELECT credential_revision FROM integration_import_runs WHERE company_id=12')['credential_revision'];
    $marker=['revision'=>$revision,'completedAt'=>gmdate('c')];
    $db->run("UPDATE records SET payload=? WHERE company_id=12 AND kind='sync_pttavm'",[json_encode(['importCompletion'=>$marker])]);
    StoreSetupRun::check($db,12,$key);
    checkSetup($events(12)===[StoreSetupRun::STARTED,StoreSetupRun::EVENT],'Unsupported PTT payment API must not block completion');
    $profile['setupOptions']['live'][]='inventory';
    $db->run('UPDATE company_profiles SET payload=?,version=2 WHERE company_id=12',[json_encode($profile)]);
    $start->request($actor,12,['profileVersion'=>2,'connections'=>[]],true);
    $db->run("INSERT OR REPLACE INTO inventory_catalog_jobs(company_id,provider,error) VALUES(12,'pttavm','example')");
    StoreSetupRun::check($db,12,$key);
    checkSetup(array_slice($events(12),-2)===[StoreSetupRun::STARTED,StoreSetupRun::ISSUE],'Missing inventory error');
    $direct->saveStore(12,'mediamarkt',['version'=>0,'storeName'=>'Example','action'=>'add'],$actor);
    StoreSetupRun::check($db,12,$key);
    checkSetup(str_contains(implode('',StoreSetupRun::status($db,12)['waiting']),'pazaryerleri değişti'),'Direct selection change was ignored');
    $db->run("INSERT INTO companies VALUES(13,'New Pazarama Store')");
    $profile['setupOptions']['live']=['orders','payments'];
    $db->run('INSERT INTO company_profiles(company_id,payload,version) VALUES(?,?,1)',[13,json_encode($profile)]);
    $channel['name']='Pazarama';
    $db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(13,'channels',?,?)",[json_encode($channel),gmdate('c')]);
    $pazarama=['version'=>0,'marketVersion'=>1,'sellerId'=>'00000000-0000-0000-0000-000000000001','apiKey'=>'fixture','apiSecret'=>'fixture'];
    $result=$start->request($actor,13,['profileVersion'=>1,'connections'=>['pazarama'=>$pazarama]],true);
    checkSetup($result['markets']->pazarama['state']==='scheduled','Pazarama queue was not scheduled');
    $db->run("UPDATE integration_import_runs SET state='complete',finished_at=? WHERE company_id=13",[gmdate('c')]);
    $db->run("UPDATE records SET payload=? WHERE company_id=13 AND kind='sync_pazarama'",
        [json_encode(['salesPublished'=>true,'watermark'=>gmdate('c')])]);
    $service=new Omnigo\MarketplaceServiceHealth($db);
    checkSetup($service->emptyPazaramaPeriod(13),'Confirmed empty period not recognized for a newly onboarded store');
    $db->run("UPDATE records SET version=version+1 WHERE kind='integration_pazarama' AND company_id=13");
    checkSetup(!$service->emptyPazaramaPeriod(13),'Stale import evidence accepted after credential change');
    $db->run("UPDATE records SET version=version-1 WHERE kind='integration_pazarama' AND company_id=13");
    $payout=Omnigo\UpcomingPayoutAdapter::JOBS['pazarama'];
    $db->run("INSERT OR REPLACE INTO jobs(company_id,provider,state,next_run,attempts,error) VALUES(13,?,'pending',?,0,?)",
        [$payout,time()+3600,Omnigo\PazaramaFinanceFailure::NO_CONTENT]);
    StoreSetupRun::check($db,13,$key);
    $status=StoreSetupRun::status($db,13);
    checkSetup($events(13)===[StoreSetupRun::STARTED]&&$status['state']==='waiting'
        &&count($status['waiting'])===1&&str_contains($status['waiting'][0],'Güncel sipariş yok'),
        'A verified empty period should wait without an error or a false completion');
    $db->run("INSERT INTO recent_orders(company_id,provider,external_id,payload,updated) VALUES(13,'pazarama','first','{}',?)",[gmdate('c')]);
    StoreSetupRun::check($db,13,$key);
    checkSetup($events(13)===[StoreSetupRun::STARTED,StoreSetupRun::ISSUE],'First order must restore the Pazarama issue');
    $db->run("DELETE FROM recent_orders WHERE company_id=13 AND provider='pazarama'");
    $idle=Omnigo\PazaramaFinanceFailure::NO_CONTENT;
    foreach([[$idle,time()-600,0],[$idle,time()+3600,1],[Omnigo\PazaramaFinanceFailure::MESSAGE,time()+3600,0]] as $probe){
        $db->run("UPDATE jobs SET error=?,next_run=?,attempts=? WHERE company_id=13 AND provider=?",[...$probe,$payout]);
        StoreSetupRun::check($db,13,$key);
        checkSetup(str_contains(implode(' ',StoreSetupRun::status($db,13)['waiting']),'Bağlantı kontrolünü inceleyin'),
            'An overdue, failed or generic MER-2 probe must stay actionable');
    }
    echo "Setup lifecycle OK\n";
}finally{unlink($key);}

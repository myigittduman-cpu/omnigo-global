<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__).'/bootstrap.php';
$config = \Omnigo\PortalConfiguration::load(getenv('OMNIGO_CONFIG') ?: dirname(__DIR__).'/config.php');
$db = new \Omnigo\Database($config['database']);
\Omnigo\PaymentPolicy::disableAutomaticJobs($db);
$vault = new \Omnigo\IntegrationVault($db,dirname(__DIR__).'/storage/backup.key');
$deliveries = new \Omnigo\DeliveryRepository($db,new \Omnigo\DeliveryCipher(dirname(__DIR__).'/storage/backup.key'));
$hepsiburadaQuestions = \Omnigo\HepsiburadaQuestionClient::JOB;
$trendyolQuestions = \Omnigo\TrendyolQuestionClient::JOB;
$koctasQuestions = \Omnigo\KoctasQuestionAdapter::JOB;
$queue = new \Omnigo\SyncQueue($db,[$koctasQuestions=>new \Omnigo\KoctasQuestionAdapter($db,$vault),'Trendyol'=>new \Omnigo\TrendyolSyncAdapter($db,$vault,$deliveries),'n11 Sorular'=>new \Omnigo\MarketplaceQuestionAdapter($db,$vault,'n11'),'idefix Sorular'=>new \Omnigo\MarketplaceQuestionAdapter($db,$vault,'idefix'),$trendyolQuestions=>new \Omnigo\TrendyolQuestionAdapter($db,$vault),$hepsiburadaQuestions=>new \Omnigo\MarketplaceQuestionAdapter($db,$vault,\Omnigo\HepsiburadaQuestionClient::PROVIDER),'Koçtaş'=>new \Omnigo\KoctasAdapter($db,$vault,deliveries:$deliveries),'Pazarama'=>new \Omnigo\PazaramaSyncAdapter($db,$vault,deliveries:$deliveries),'Pazarama Sorular'=>new \Omnigo\PazaramaQuestionAdapter($db,$vault),'PTT AVM'=>new \Omnigo\PttavmSyncAdapter($db,$vault,$deliveries),'idefix'=>new \Omnigo\IdefixSyncAdapter($db,$vault,$deliveries),'Hepsiburada Satış'=>new \Omnigo\HepsiburadaSalesSync($db,$vault),'Hepsiburada'=>new \Omnigo\HepsiburadaOrderAdapter($db,$vault,$deliveries),'n11'=>new \Omnigo\N11SyncAdapter($db,$vault,deliveries:$deliveries)]);
\Omnigo\MarketplaceQuestionAdapter::schedule($db,$vault);
\Omnigo\TrendyolQuestionAdapter::schedule($db,$vault,$queue);



$end = time()+45;
try {
    \Omnigo\DirectMarketplaceTransfers::scheduleNewReadJobs($db);
    $directJobs=\Omnigo\DirectMarketplaceTransfers::jobNames();
    if($db->one('SELECT id FROM jobs WHERE next_run<=? AND provider IN ('.implode(',',array_fill(0,count($directJobs),'?')).') LIMIT 1',[time(),...$directJobs])){
        try{
            $directStore=new \Omnigo\DirectMarketplaceStore($db);
            $directQueue=new \Omnigo\SyncQueue($db,\Omnigo\DirectMarketplaceTransfers::adapters($db,$directStore));
            $directDeadline=min($end,time()+14);
            $directQueue->runOne(null,$directJobs,$directDeadline);
            $fiesta=(new \Omnigo\UpcomingPayoutStore($db))->fiesta();
            if($fiesta!==null){
                // Keep report polling out of the general backlog without bypassing leases or the shared deadline.
                if(time()+5<$directDeadline){
                    $amazon=\Omnigo\DirectMarketplaceTransfers::serviceJobs('amazontr');
                    $directQueue->runOne(null,[$amazon['requests'],$amazon['amazonReturns'],$amazon['amazonFbaReturns']],
                        $directDeadline,company:$fiesta);
                }
                $stockJobs=array_map(static fn(string $provider):string=>\Omnigo\DirectMarketplaceTransfers::jobs($provider)['stock'],
                    array_keys(\Omnigo\DirectMarketplaceTransfers::LABELS));
                // Keep the existing budget and let Fiesta complete its catalogue passes between order reads.
                for($page=0;$page<2&&time()+5<$directDeadline;$page++){
                    if(!$directQueue->runOne(null,$stockJobs,$directDeadline,company:$fiesta))break;
                }
            }
        }catch(Throwable $error){error_log('Omnigo yeni pazaryeri aktarımı: '.get_class($error));}
    }
    if(is_file(dirname(__DIR__).'/storage/order-reconciliation.enabled')){
        try{
            $path=dirname(__DIR__).'/storage/reconciliation-status.json';$previous=is_file($path)?json_decode(file_get_contents($path),true):[];
            $result=(new \Omnigo\ReconciliationMonitor($db,new \Omnigo\DeliveryCipher(dirname(__DIR__).'/storage/backup.key')))->run(min($end,time()+5),(int)($previous['cursor']??0));
            file_put_contents($path,json_encode($result,JSON_THROW_ON_ERROR),LOCK_EX);
        }catch(\Throwable $error){error_log('Omnigo mutabakat hazırlığı: '.get_class($error));}
    }
    $mail=new \Omnigo\MailQueue($db,$config);
    try{(new \Omnigo\SystemHealthAlerts($db,$mail,dirname(__DIR__).'/storage'))->scan((new \Omnigo\SystemHealth($db,dirname(__DIR__).'/storage'))->inspect());}
    catch(\Throwable $error){error_log('Omnigo bakım bildirimi hazırlanamadı.');}
    try{(new \Omnigo\OperationalMailEvents($db,new \Omnigo\DeliveryCipher(dirname(__DIR__).'/storage/backup.key')))->enqueue($mail);}
    catch(\Throwable $error){error_log('Omnigo operasyon e-posta hazırlığı: '.get_class($error));}
    \Omnigo\KoctasQuestionAdapter::schedule($db,$vault,$queue);
    $inbox=new \Omnigo\InboxWorker($db,$vault);
    $inbox->runOne();
    $push=new \Omnigo\PushWorker($db);$pushEnd=min($end,time()+15);
    while(time()<$pushEnd && $push->runOne()) {}
    while (time()<$end && $mail->runOne()) {}
    $backgroundProviders=is_file(dirname(__DIR__).'/storage/order-workers.enabled')&&\Omnigo\RecentOrderSchema::available($db)?['Trendyol','n11 Sorular','idefix Sorular','Pazarama Sorular',$hepsiburadaQuestions,$trendyolQuestions,$koctasQuestions]:null;
    $financeJobs=[\Omnigo\PazaramaCommissionAdapter::JOB,\Omnigo\TrendyolPaymentOrderSync::JOB,...array_values(\Omnigo\UpcomingPayoutAdapter::JOBS),...array_values(\Omnigo\MarketplaceFinanceRead::JOBS)];
    while (time()<$end && $queue->runOne(null,$backgroundProviders,$end,[...$financeJobs,\Omnigo\TrendyolClaimAdapter::JOB,...$directJobs])) {}
    try {
        $commissionJob=\Omnigo\PazaramaCommissionAdapter::JOB;
        $commissionQueue=new \Omnigo\SyncQueue($db,[$commissionJob=>new \Omnigo\PazaramaCommissionAdapter($db,$vault)]);
        \Omnigo\PazaramaCommissionAdapter::schedule($db,$vault,$commissionQueue);
        $commissionQueue->runOne(null,[$commissionJob],time()+12);
    } catch (\Throwable $error) { error_log('Omnigo komisyon kuyruğu: '.get_class($error)); }
    try { \Omnigo\UpcomingPayoutAdapter::run($db,$vault,time()+12); }
    catch (\Throwable $error) { error_log('Omnigo yaklaşan hakediş kuyruğu: '.get_class($error)); }
    try { \Omnigo\TrendyolPaymentOrderSync::run($db,$vault,time()+12); }
    catch (\Throwable $error) { error_log('Omnigo Trendyol ödeme emri kuyruğu: '.get_class($error)); }
    try { \Omnigo\MarketplaceFinanceRead::run($db,$vault,time()+12); }
    catch (\Throwable $error) { error_log('Omnigo pazaryeri finans okuması: '.get_class($error)); }
    try { \Omnigo\UpcomingPayoutReviewService::run($db); }
    catch (\Throwable $error) { error_log('Omnigo hakediş değişikliği kontrolü: '.get_class($error)); }
    try { (new \Omnigo\InboxHepsiburadaReplyVerification($db))->pollDue($vault,time()+8); }
    catch (\Throwable $error) { error_log('Omnigo Hepsiburada yanıt kuyruğu: '.get_class($error)); }
    file_put_contents(dirname(__DIR__).'/worker-status.json',json_encode(['lastRun'=>gmdate('c'),'mailConfigured'=>$mail->ready(),'imageProcessing'=>function_exists('imagecreatefromstring')]));
}
catch (\Throwable $error) { error_log('Omnigo queue: '.get_class($error)); }
finally {
    try{(new \Omnigo\IntegrationAlertMonitor($db,new \Omnigo\MailQueue($db,$config)))->run();}catch(\Throwable $error){error_log('Omnigo bağlantı uyarıları: '.get_class($error));}
}
try { \Omnigo\TrendyolClaimAdapter::run($db,$vault,time()+12); }
catch (\Throwable $error) { error_log('Omnigo Trendyol iade kuyruğu: '.get_class($error)); }
try {
    $manualRecords=new \Omnigo\NewRecordWorker($db,$vault,$deliveries);
    $manualEnd=time()+18;
    while(time()+9<$manualEnd&&$manualRecords->runOne($manualEnd)) {}
} catch (\Throwable $error) { error_log('Omnigo yeni kayıt kuyruğu: '.get_class($error)); }

try { \Omnigo\StoreSetupRun::check($db); }
catch (\Throwable $error) { error_log('Omnigo mağaza kurulum aktarımı: '.get_class($error)); }

try {
    $historyImporter=new \Omnigo\PazaramaHistoryImporter($db,new \Omnigo\DeliveryCipher(dirname(__DIR__).'/storage/backup.key'));
    (new \Omnigo\PazaramaHistoryWorker($db,$vault,$historyImporter))->runOne(time()+15);
} catch (\Throwable $error) { error_log('Omnigo Pazarama arşiv aktarımı: '.get_class($error)); }

try{
    $checkpoint=dirname(__DIR__).'/storage/connection-health-grace.json';
    $previous=is_file($checkpoint)?json_decode((string)file_get_contents($checkpoint),true):[];
    $cursor=(new \Omnigo\ConnectionHealth($db))->observeGrace(time()+2,(int)($previous['cursor']??0));
    file_put_contents($checkpoint,json_encode(['cursor'=>$cursor],JSON_THROW_ON_ERROR),LOCK_EX);
}catch(\Throwable $error){error_log('Omnigo bağlantı kontrolü kuyruğu: '.get_class($error));}


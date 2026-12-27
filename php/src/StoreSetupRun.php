<?php
declare(strict_types=1);
namespace Omnigo;

/** One durable, revision-bound first transfer per newly configured store. */
final class StoreSetupRun
{
    public const EVENT='store_setup_completed';
    public const STARTED='store_setup_started';
    public const ISSUE='store_setup_issue';
    public const EVENTS=[self::STARTED,self::ISSUE,self::EVENT];
    private const CATALOG=['inventory','fileCenter'];
    private const SERVICES=['inbox'=>'Sorular','returns'=>'İptal ve iade talepleri','payments'=>'Yaklaşan ödemeler'];

    public static function install(Database $db):void
    {
        $text=$db->mysql()?'LONGTEXT':'TEXT';$tail=$db->mysql()?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':'';
        $db->run("CREATE TABLE IF NOT EXISTS store_setup_runs (
            company_id INT PRIMARY KEY, signature CHAR(64) NOT NULL, started_at BIGINT NOT NULL,
            checked_at BIGINT NOT NULL, finished_at BIGINT, plan $text NOT NULL, waiting $text NOT NULL,
            FOREIGN KEY(company_id) REFERENCES companies(id) ON DELETE CASCADE)".$tail);
    }

    public static function available(Database $db):bool
    {return IntegrationImportSchema::tableAvailable($db,'store_setup_runs','company_id');}

    public static function status(Database $db,int $company):?array
    {
        if(!self::available($db))return null;
        $row=$db->one('SELECT started_at,finished_at,waiting FROM store_setup_runs WHERE company_id=?',[$company]);
        if(!$row)return null;
        return ['state'=>$row['finished_at']===null?'waiting':'complete','startedAt'=>gmdate('c',(int)$row['started_at']),
            'finishedAt'=>$row['finished_at']===null?null:gmdate('c',(int)$row['finished_at']),
            'waiting'=>json_decode($row['waiting'],true,32,JSON_THROW_ON_ERROR)];
    }

    public static function begin(Database $db,int $company,int $profileVersion,array $markets,int $started,string $keyPath,
        ?int $actorId=null,bool $inventoryError=false):?array
    {
        if(!self::available($db)||!IntegrationImportSchema::available($db))return null;
        TransactionRetry::run($db,function()use($db,$company,$profileVersion,$markets,$started,$keyPath,$actorId,$inventoryError){
            $db->one('SELECT id FROM companies WHERE id=?'.$db->lock(),[$company]);
            $stored=$db->one('SELECT payload,version FROM company_profiles WHERE company_id=?',[$company]);
            if(!$stored||(int)$stored['version']!==$profileVersion)return;
            $profile=json_decode($stored['payload'],true,64,JSON_THROW_ON_ERROR);
            $live=$profile['setupOptions']['live']??null;
            if(!$live||!$markets)return;
            $previous=$db->one('SELECT signature,started_at,finished_at,plan FROM store_setup_runs WHERE company_id=?'.$db->lock(),[$company]);
            $expected=[];$direct=[];$vault=new IntegrationVault($db,$keyPath);
            $acceptedCount=0;$problems=[];
            if($inventoryError)$problems[]='Stok aktarımı başlatılamadı. Stok ayarlarını kontrol edin.';
            foreach($markets as $provider=>$result){
                $accepted=in_array($result['state'],['scheduled','active'],true);
                if($accepted)++$acceptedCount;
                else $problems[]=(CustomerMarketplaces::PROVIDERS[$provider]??DirectMarketplaceTransfers::LABELS[$provider]).' · API bilgilerini kontrol edin.';
                if(isset(DirectMarketplaceTransfers::LABELS[$provider])){
                    $direct[$provider]=['version'=>$accepted?(int)($result['version']??0):0];
                    continue;
                }
                $snapshot=self::credential($db,$company,$provider);
                $revision=$accepted?($vault->get($company,$provider)['revision']??null):null;
                $expected[$provider]=['id'=>(int)($snapshot['id']??0),'version'=>$accepted?(int)($snapshot['version']??0):0,
                    'revision'=>$revision,
                    'updated'=>$snapshot['updated']??null];
            }
            $plan=['live'=>$live,'providers'=>$expected,'mode'=>$profile['workspacePolicy']['inventory']['mode']??'marketplace'];
            $plan['direct']=$direct;
            if($inventoryError)$plan['inventoryError']=true;
            $signature=hash('sha256',json_encode($plan,JSON_THROW_ON_ERROR));
            if($previous&&hash_equals($previous['signature'],$signature))return;
            $plan['initiatorId']=$actorId;
            $plan['runId']=bin2hex(random_bytes(16));
            $prior=$previous?json_decode($previous['plan'],true,32,JSON_THROW_ON_ERROR):[];
            foreach($direct as $provider=>$item){
                $old=$prior['direct'][$provider]??[];
                $same=$item['version']===($old['version']??null)&&$prior['live']===$live&&$plan['mode']===$prior['mode'];
                $plan['direct'][$provider]['since']=$same?$old['since']:$started;
            }
            foreach($plan['providers'] as $provider=>&$connection){
                $old=$prior['providers'][$provider]??[];
                $sameConnection=$connection['version']>0&&$connection['version']===($old['version']??0)
                    &&$connection['id']===($old['id']??0)&&$connection['revision']===($old['revision']??null);
                // A completed historical order import is immutable for the lifetime of a credential version.
                $created=strtotime($connection['updated']??'')?:$started;
                $connection['ordersSince']=$sameConnection?($old['ordersSince']??(int)$previous['started_at']):min($started,$created);
                $sameCatalog=$sameConnection&&$plan['mode']===$prior['mode']&&array_intersect(self::CATALOG,$prior['live']);
                $connection['catalogSince']=$sameCatalog?($old['catalogSince']??(int)$previous['started_at']):$started;
                if($sameCatalog)$connection+=array_intersect_key($old,['catalogStart'=>true,'catalogComplete'=>true]);
                foreach(array_keys(self::SERVICES) as $scope){
                    $sameService=$sameConnection&&in_array($scope,$prior['live'],true);
                    $connection['serviceSince'][$scope]=$sameService?($old['serviceSince'][$scope]??(int)$previous['started_at']):$started;
                }
            }
            unset($connection);
            $json=json_encode($plan,JSON_THROW_ON_ERROR);
            $initial=json_encode($problems,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
            if($previous)$db->run('UPDATE store_setup_runs SET signature=?,started_at=?,checked_at=0,finished_at=NULL,plan=?,waiting=? WHERE company_id=?',
                [$signature,$started,$json,$initial,$company]);
            else $db->run('INSERT INTO store_setup_runs(company_id,signature,started_at,checked_at,plan,waiting) VALUES(?,?,?,0,?,?)',
                [$company,$signature,$started,$json,$initial]);
            if($acceptedCount)self::notify($db,$company,$started,$plan,self::STARTED);
            if($problems)self::notify($db,$company,$started,$plan,self::ISSUE);
        });
        return self::status($db,$company);
    }

    public static function check(Database $db,?int $company=null,?string $keyPath=null):void
    {
        if(!self::available($db)||!IntegrationImportSchema::available($db))return;
        $rows=$db->all('SELECT company_id FROM store_setup_runs WHERE finished_at IS NULL'.($company===null?'':' AND company_id=?').' ORDER BY checked_at,company_id LIMIT 20',
            $company===null?[]:[$company]);
        foreach($rows as $row){
            try{TransactionRetry::run($db,fn()=>self::observe($db,(int)$row['company_id'],$keyPath));}
            catch(\Throwable $error){
                if($company!==null)throw $error;
                error_log('Omnigo kurulum aktarımı: '.get_class($error));
            }
        }
    }

    private static function observe(Database $db,int $company,?string $keyPath):void
    {
        $db->one('SELECT id FROM companies WHERE id=?'.$db->lock(),[$company]);
        $row=$db->one('SELECT * FROM store_setup_runs WHERE company_id=?'.$db->lock(),[$company]);
        if(!$row||$row['finished_at']!==null)return;
        $plan=json_decode($row['plan'],true,32,JSON_THROW_ON_ERROR);
        $started=(int)$row['started_at'];
        $profile=CustomerSetupSelection::profile($db,$company);
        $selected=array_keys($plan['providers']);
        $waiting=[];$issue=!empty($plan['inventoryError']);
        if($issue)$waiting[]='Stok aktarımı başlatılamadı. Son kontrolden aktarımı yeniden başlatın.';
        $jobs=array_column($db->all('SELECT provider,state,error,next_run,attempts FROM jobs WHERE company_id=?',[$company]),null,'provider');
        $vault=new IntegrationVault($db,$keyPath??dirname(__DIR__).'/storage/backup.key');
        if(isset($plan['direct']))DirectSetupEvidence::inspect($db,$company,$plan,$jobs,$waiting,$issue,$keyPath);
        $catalogRequested=$plan['mode']!=='store'&&array_intersect(self::CATALOG,$plan['live']);
        $catalogErrors=$catalogRequested&&IntegrationImportSchema::tableAvailable($db,'inventory_catalog_jobs','company_id')
            ?array_column($db->all("SELECT provider FROM inventory_catalog_jobs WHERE company_id=? AND error IS NOT NULL AND error<>''",[$company]),'provider'):[];
        if($plan['live']!==($profile['setupOptions']['live']??null)
            ||$plan['mode']!==($profile['workspacePolicy']['inventory']['mode']??'marketplace')
            ||$selected!==(new InventoryActivationRequest($db))->selectedProviders($company)){
            $waiting[]='Mağaza çalışma kapsamı değişti. Son kontrolden aktarımı yeniden başlatın.';
            $issue=true;
        }else foreach($plan['providers'] as $provider=>$expected){
            $label=CustomerMarketplaces::PROVIDERS[$provider];
            $current=self::credential($db,$company,$provider);
            if(!self::matchesCredential($current,$expected)){
                $issue=true;$waiting[]=$label.' · Bağlantının yeniden başlatılması bekleniyor.';continue;
            }
            $emptyPayoutPeriod=false;
            foreach(StoreSetupServiceEvidence::jobs($provider,$plan['live']) as $job){
                $task=$jobs[$job]??null;
                if(!$task){
                    if(time()-$started>=600)$issue=true;
                    $waiting[]=$job.' · Okuma görevi bekleniyor.';
                    continue;
                }
                if(!in_array($task['state'],['failed','blocked'],true)&&empty($task['error']))continue;
                // An idle probe is neither a failed job nor evidence of a successful payment read.
                if($provider==='pazarama'&&$job===UpcomingPayoutAdapter::JOBS['pazarama']
                    &&$task['state']==='pending'&&(int)$task['attempts']===0
                    &&$task['error']===PazaramaFinanceFailure::NO_CONTENT&&(int)$task['next_run']>=time()-120
                    &&(new MarketplaceServiceHealth($db))->emptyPazaramaPeriod($company)){
                    $emptyPayoutPeriod=true;
                    continue;
                }
                $waiting[]=$job.' · Bağlantı kontrolünü inceleyin.';$issue=true;
            }
            $run=$db->one('SELECT state,started_at,finished_at,credential_revision,baseline FROM integration_import_runs
                WHERE company_id=? AND provider=? AND credential_version=?',[$company,$provider,$expected['version']]);
            if(($run['state']??null)==='failed')$issue=true;
            if(!$run||$run['credential_revision']!==$expected['revision']||$run['state']!=='complete'
                ||strtotime((string)$run['finished_at'])<($expected['ordersSince']??$started)){
                $waiting[]=$label.' · İlk tam sipariş aktarımı bekleniyor.';
            }
            if($catalogRequested){
                if(in_array($provider,$catalogErrors,true)){
                    $waiting[]=$label.' · Stok aktarımında sorun oluştu. Bağlantı kontrolünü inceleyin.';
                    $issue=true;
                }elseif(!self::catalogComplete($db,$company,$provider,$run,$expected,$started)){
                    $waiting[]=$label.' · Doğrulanmış tam ürün ve stok taraması bekleniyor.';
                }
            }
            foreach(self::SERVICES as $scope=>$service){
                if(!in_array($scope,$plan['live'],true))continue;
                if($scope==='payments'?!isset(UpcomingPayoutAdapter::JOBS[$provider])&&!isset(MarketplaceFinanceRead::JOBS[$provider])&&$provider!=='trendyol'
                    :!StoreSetupServiceEvidence::supported($provider,$scope))continue;
                $since=$expected['serviceSince'][$scope]??$started;
                if($scope==='payments'&&$emptyPayoutPeriod){
                    $waiting[]=$label.' · Güncel sipariş yok. Hakediş kaydı ilk siparişte veya saatlik kontrolde yeniden sorgulanacak.';
                    continue;
                }
                if($scope==='payments'&&self::payoutComplete($db,$company,$provider,$since))continue;
                if($scope!=='payments'&&StoreSetupServiceEvidence::complete($db,$company,$provider,$scope,$since,$expected['revision'],$vault))continue;
                $waiting[]=$label.' · '.$service.' aktarımı bekleniyor.';
            }
        }
        $now=time();
        $db->run('UPDATE store_setup_runs SET checked_at=?,waiting=?,finished_at=? WHERE company_id=?',
            [$now,json_encode($waiting,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$waiting?null:$now,$company]);
        if(!$waiting)self::notify($db,$company,$now,$plan);
        elseif($issue)self::notify($db,$company,$now,$plan,self::ISSUE);
    }

    private static function catalogComplete(Database $db,int $company,string $provider,?array $run,array $expected,int $started):bool
    {
        if(!$run||$run['credential_revision']!==$expected['revision'])return false;
        if(!empty($expected['catalogComplete']))return true;
        $progress=$db->one('SELECT * FROM inventory_catalog_progress WHERE company_id=? AND provider=?',[$company,$provider]);
        return (int)($progress['started_at']??0)>=($expected['catalogSince']??$started)&&IntegrationImportEvidence::catalog($run,$progress);
    }

    /** Recorded only after a catalogue worker commits the fenced page under the live credential. */
    public static function catalogPage(Database $db,int $company,array $job,string $revision):void
    {
        if($revision===''||!self::available($db))return;
        TransactionRetry::run($db,function()use($db,$company,$job,$revision){
            $db->one('SELECT id FROM companies WHERE id=?'.$db->lock(),[$company]);
            $row=$db->one('SELECT started_at,plan FROM store_setup_runs WHERE company_id=? AND finished_at IS NULL'.$db->lock(),[$company]);
            if(!$row)return;
            $plan=json_decode($row['plan'],true,32,JSON_THROW_ON_ERROR);$provider=$job['provider'];
            $expected=$plan['providers'][$provider]??null;
            if(!$expected||!$expected['version']||!array_intersect(self::CATALOG,$plan['live']))return;
            $current=self::credential($db,$company,$provider);
            $run=$db->one('SELECT credential_revision FROM integration_import_runs WHERE company_id=? AND provider=? AND credential_version=?',
                [$company,$provider,$expected['version']]);
            if(!self::matchesCredential($current,$expected)||$expected['revision']!==$revision||($run['credential_revision']??null)!==$revision)return;
            $progress=$db->one('SELECT started_at,completed_at,state,unknown_quantities FROM inventory_catalog_progress WHERE company_id=? AND provider=?',[$company,$provider]);
            $started=(int)($progress['started_at']??0);
            if($started<($expected['catalogSince']??(int)$row['started_at']))return;
            if((int)$job['page_no']===0&&(int)$job['partition_no']===0)$expected['catalogStart']=$started;
            if(($expected['catalogStart']??0)!==$started)return;
            if($progress['state']==='complete'&&(int)$progress['unknown_quantities']===0)$expected['catalogComplete']=(int)$progress['completed_at'];
            $plan['providers'][$provider]=$expected;
            $db->run('UPDATE store_setup_runs SET plan=? WHERE company_id=?',[json_encode($plan,JSON_THROW_ON_ERROR),$company]);
        });
    }

    private static function credential(Database $db,int $company,string $provider):?array
    {return $db->one('SELECT id,version,updated FROM records WHERE company_id=? AND kind=?',[$company,'integration_'.$provider]);}

    private static function matchesCredential(?array $current,array $expected):bool
    {
        return $current&&$expected['version']>0&&!empty($expected['revision'])
            &&(int)$current['id']===($expected['id']??0)&&(int)$current['version']===$expected['version']
            &&$current['updated']===$expected['updated'];
    }

    private static function payoutComplete(Database $db,int $company,string $provider,int $started):bool
    {
        if(isset(MarketplaceFinanceRead::JOBS[$provider])){
            $at=strtotime(MarketplaceFinanceRead::latest($db,$company,$provider)??'')?:0;
            return $at>=$started&&$at<=time();
        }
        if($provider==='trendyol'){
            $at=TrendyolPaymentOrderSync::latest($db,$company)['checkedAt']??null;
            $at=is_string($at)?strtotime($at):$at;
            return is_int($at)&&$at>=$started&&$at<=time();
        }
        if(!isset(UpcomingPayoutAdapter::JOBS[$provider]))return false;
        $name=UpcomingPayoutAdapter::JOBS[$provider];
        $job=$db->one('SELECT state,next_run,attempts FROM jobs WHERE company_id=? AND provider=?',[$company,$name]);
        $state=(new MarketplaceServiceHealth($db))->payout($company,$provider,[$name=>$job],true,true);
        return $state['status']==='ready'&&strtotime((string)$state['lastSuccessAt'])>=$started;
    }

    public static function isNotice(array $detail):bool
    {return is_array($detail['events']??null)&&(bool)array_intersect(self::EVENTS,$detail['events']);}

    public static function permits(array $detail,array $user,int $company):bool
    {
        $role=$user['role']??null;
        if(($detail['audience']??null)!==$role)return false;
        if(array_key_exists('recipientId',$detail)){
            return $role==='admin'&&is_int($detail['recipientId'])&&$detail['recipientId']>0
                &&$detail['recipientId']===(int)($user['id']??0);
        }
        // Previously delivered completion notices retain their original audience.
        return ($detail['events']??null)===[self::EVENT]&&($role==='admin'
            ||($role==='client'&&(int)($user['company_id']??0)===$company));
    }

    public static function presentation(array $detail=[]):array
    {
        [$title,$body]=match($detail['events'][0]??null){
            self::STARTED=>['Mağaza aktarımı başladı','Seçilen bağlantıların ilk aktarımı başlatıldı.'],
            self::ISSUE=>['Mağaza aktarımında sorun oluştu','Mağaza kurulumundaki aktarım durumunu ve bağlantı bilgilerini kontrol edin.'],
            default=>['Mağaza kurulumu tamamlandı','Kurulumda seçilen canlı veri aktarımları doğrulandı.'],
        };
        return ['title'=>$title,'body'=>$body,'view'=>'overview'];
    }

    private static function notify(Database $db,int $company,int $timestamp,array $plan,string $event=self::EVENT):void
    {
        $recipient=$plan['initiatorId']??null;
        $run=$plan['runId']??null;
        if(!is_int($recipient)||$recipient<1||!is_string($run)||!preg_match('/^[a-f0-9]{32}$/D',$run)
            ||!in_array($event,self::EVENTS,true))return;
        if(!$db->one("SELECT id FROM users WHERE id=? AND role='admin'",[$recipient]))return;
        $key=hash('sha256',$event.':'.$company.':'.$run);
        $insert=$db->mysql()?'INSERT IGNORE':'INSERT OR IGNORE';
        $payload=json_encode(['audience'=>'admin','recipientId'=>$recipient,'events'=>[$event],'section'=>'overview'],JSON_THROW_ON_ERROR);
        $row=$db->run("$insert INTO order_notifications(company_id,provider,order_key,event_type,payload,created) VALUES(?,?,?,?,?,?)",
            [$company,'portal',$key,'operation',$payload,gmdate('c',$timestamp)]);
        if($row->rowCount()===1){
            try{PushRoutes::devices($db)->enqueue($db->insertId());}
            catch(\Throwable $error){error_log('Omnigo kurulum bildirimi: '.get_class($error));}
        }
    }
}

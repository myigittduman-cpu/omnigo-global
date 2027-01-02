<?php
declare(strict_types=1);
namespace Omnigo;

/** The selected store's existing queue and snapshot metadata. */
final class MarketplaceServiceHealth
{
    private const QUESTIONS=[
        'hepsiburada'=>HepsiburadaQuestionClient::JOB,'n11'=>'n11 Sorular','pazarama'=>'Pazarama Sorular',
        'idefix'=>'idefix Sorular','trendyol'=>TrendyolQuestionClient::JOB,'koctas'=>KoctasQuestionAdapter::JOB,
    ];
    public function __construct(private Database $db, private ?array $pttPolicy=null, private ?\Closure $clock=null) {}

    public function channel(int $company,string $provider,array $sync,array $jobs,bool $configured,bool $active):array
    {
        $sources=[];
        if(isset(self::QUESTIONS[$provider])) {
            $key=match($provider){'hepsiburada'=>HepsiburadaQuestionClient::STATE_KEY,'trendyol'=>TrendyolQuestionAdapter::STATE_KEY,default=>null};
            if($provider==='koctas'){
                $row=$this->db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',[KoctasQuestionAdapter::stateKey($company)]);
                $state=json_decode($row['preference_value']??'{}',true,64,JSON_THROW_ON_ERROR);
            }else{
                $state=$key===null?$this->state($company,'sync_'.$provider.'_questions'):$this->financeState($company,$key);
            }
            $job=$jobs[self::QUESTIONS[$provider]]??null;
            $inboxActive=$provider!=='koctas'||CustomerSetupSelection::hasLive($this->db,$company,'inbox');
            $sources['questions']=$this->status($job,$state['lastSuccessAt']??null,$configured,$active&&$inboxActive,1800,
                ($state['phase']??null)==='syncing'||isset($state['scan']));
            $sources['questions']['lastProgressAt']=$state['lastPageAt']??null;
        }
        $panel=$this->panelPayout($company,$provider,$configured,$active);
        if($panel!==null&&($provider!=='idefix'||$panel['readVerified'])){
            $sources['payouts']=$panel;
        }elseif(isset(MarketplaceFinanceRead::JOBS[$provider])&&$configured&&$active){
            $job=$jobs[MarketplaceFinanceRead::JOBS[$provider]]??null;
            $status=$this->status($job,MarketplaceFinanceRead::latest($this->db,$company,$provider),true,true,129600,false);
            if($status['status']==='ready'&&$provider==='idefix')$status=array_replace($status,['status'=>'probe','readVerified'=>true]);
            $sources['payouts']=$panel!==null&&empty($status['readVerified'])?$panel:
                [...$status,'message'=>$status['message']??($provider==='idefix'
                    ?($panel===null?'API sipariş satırı kazancını bildiriyor. Ödeme takvimi satıcı panelinden doğrulanır.'
                        :'Satıcı panelindeki tahmini hakedişler doğrulanamadı. API sipariş kazançları güncel. Gösterilen saat yalnızca sipariş kazançlarına aittir.')
                    :'Koçtaş’ın finans dönemi kayıtları okunur. Banka tahsilatı ayrıca doğrulanır.')];
        }elseif(isset(UpcomingPayoutAdapter::JOBS[$provider])||isset(UpcomingPayoutSource::PANEL_CHANNELS[$provider])){
            $sources['payouts']=$this->payout($company,$provider,$jobs,$configured,$active);
        }elseif($provider==='trendyol'&&$configured&&$active){
            $published=TrendyolPaymentOrderSync::latest($this->db,$company);
            $status=$this->status($jobs[TrendyolPaymentOrderSync::JOB]??null,$published['checkedAt']??null,true,true,7200,false);
            if($status['status']==='ready')$status=array_replace($status,['status'=>'probe','readVerified'=>true]);
            $hasEarnings=TrendyolPaymentOrderSync::currentEarnings($published??[]);
            $historyDays=TrendyolPaymentOrderSync::currentHistory($published??[])?42:14;
            $sources['payouts']=[...$status,'coverage'=>$hasEarnings?'paid_orders_and_sale_earnings':'paid_orders_only',
                'message'=>$status['message']??($hasEarnings
                    ?"Ödenmiş emirler ve son $historyDays günün satış satırı kazançları okunur. En erken vade kesin ödeme tarihi değildir."
                    :'Trendyol’un ödendi durumundaki ödeme emirleri okunur. Satış satırı kazançları henüz doğrulanmadı.')];
        }
        // An earnings API refresh must not advance the independent payout calendar clock.
        if($provider==='idefix'&&isset($panel['lastSuccessAt'],$sources['payouts'])){
            $sources['payouts']['panelLastSuccessAt']=$panel['lastSuccessAt'];
        }
        if(isset(ReturnRequestList::PROVIDERS[$provider])){
            $sources['requests']=$this->requests($company,$provider,$sync,$jobs,$configured,$active);
        }
        if($provider==='hepsiburada'&&$configured&&(new InboxRepository($this->db))->ready()){
            $sources['questions']['verificationCount']=(int)$this->db->one("SELECT COUNT(*) AS n FROM inbox_jobs j JOIN inbox_threads t ON t.id=j.thread_id AND t.company_id=j.company_id
                WHERE j.company_id=? AND t.provider='hepsiburada' AND j.kind='reply' AND j.state IN ('unknown','verifying')",[$company])['n'];
        }
        return $sources;
    }

    /** Source type survives a missed refresh. Freshness is reported separately by panelPayout. */
    public function hasPublishedPanelForecast(int $company,string $provider): bool
    {
        return isset($this->panelPayout($company,$provider,true,true)['lastSuccessAt']);
    }

    private function panelPayout(int $company,string $provider,bool $configured,bool $active): ?array
    {
        if(!$configured||!$active||!in_array($provider,['idefix','pttavm','n11','koctas'],true))return null;
        $store=new UpcomingPayoutStore($this->db);
        $panel=UpcomingPayoutSource::panels($this->db,$company)[$provider]??null;
        if(!$panel)return null;
        $published=$this->financeState($company,UpcomingPayoutSource::stateKey($provider))['published']??[];
        $connection=$store->connection($company,$provider);
        $checked=$published['checkedAt']??null;
        $now=$this->clock ? ($this->clock)() : time();
        if(!$connection)return null;
        $valid=($published['connection']??null)===$connection&&is_int($checked)&&$checked<=$now&&$checked>0;
        $days=$published['days']??[];
        $hasPayouts=is_array($days)&&array_filter($days,static fn($amount):bool=>is_int($amount)&&$amount>0)!==[];
        $carry=$provider==='pttavm'&&is_array($published['carryForward']??null)
            &&array_filter($published['carryForward'],static fn($amount):bool=>is_int($amount)&&$amount<0)!==[];
        $emptyPanel=$valid&&in_array($provider,['n11','koctas'],true)&&is_array($days)&&!$hasPayouts;
        $hasReceipt=$valid&&is_array($days)&&($hasPayouts||$carry||$emptyPanel);
        if($provider==='pttavm'){
            $slug=FiestaPttWorker::scheduledStore($company,$connection,$this->pttPolicy);
            $offset=match([$slug,$panel['shop']]){
                ['fiesta','Fiesta Ankastre']=>0,
                ['vizyona','Vizyona']=>300,
                ['terzioglu','Terzioğlu Shop']=>600,
                default=>null,
            };
            if($offset!==null){
                // A scheduled PTT reader verifies both seller and report even for an explicit empty list.
                $empty=$valid&&($published['days']??null)===[]&&($published['carryForward']??null)===[];
                $result=self::pttTimer($now,$offset,($hasReceipt||$empty)?$published:null,$hasPayouts);
                if($empty&&$result['readVerified']){
                    $result['status']='no_records';
                    $result['message']='PTT AVM raporu doğrulandı. Yaklaşan ödeme kaydı bulunmuyor.';
                }
                return $result;
            }
        }
        if(!$valid)return null;
        $fresh=$hasReceipt&&$now-$checked<=2*UpcomingPayoutAdapter::REFRESH_INTERVAL;
        $message=$fresh?'Satıcı panelindeki tahmini hakediş tarihleri ve tutarları okundu. Banka tahsilatı ayrıca doğrulanır.'
            :'Satıcı panelindeki tahmini hakedişler güncel olarak doğrulanamadı.';
        if($carry)$message.=' Devreden bakiye beklenen ödemeye eklenmez.';
        return ['status'=>$fresh?($emptyPanel?'no_records':'probe'):'stale','readVerified'=>$fresh,'lastSuccessAt'=>$hasReceipt?gmdate(DATE_ATOM,$checked):null,'nextRunAt'=>null,
            'attempts'=>0,'count'=>$hasReceipt?count($days):null,'message'=>$message,
            ...($fresh&&$hasPayouts?['coverage'=>'estimated_payouts']:[])];
    }

    private static function pttTimer(int $now,int $offset,?array $published,bool $hasPayouts):array
    {
        // Each receipt belongs to the last scheduled slot. Allow the second missed run its full timeout.
        $next=static fn(int $at):int=>intdiv($at-$offset,900)*900+$offset+900;
        $checked=$published['checkedAt']??null;
        $stale=$checked!==null&&$now>=$next($checked)+900+240;
        $message='PTT AVM hakedişleri 15 dakikada bir otomatik kontrol edilir. ';
        $message.=match(true){
            $checked===null=>'İlk doğrulanmış okuma bekleniyor.',
            $stale=>'Son iki kontrolde yeni kayıt alınamadı. Sunucu görevini ve satıcı oturumunu kontrol edin.',
            default=>'Satıcı panelindeki tahmini hakediş takvimi okundu. Banka tahsilatı ayrıca doğrulanır.',
        };
        if(!empty($published['carryForward']))$message.=' Devreden bakiye beklenen ödemeye eklenmez.';
        return [
            'status'=>$checked===null?'waiting':($stale?'stale':'probe'),
            'readVerified'=>$checked!==null&&!$stale,
            ...($checked!==null&&!$stale&&$hasPayouts?['coverage'=>'estimated_payouts']:[]),
            'lastSuccessAt'=>$checked===null?null:gmdate(DATE_ATOM,$checked),
            'nextRunAt'=>gmdate(DATE_ATOM,$next($now)),
            'attempts'=>0,'count'=>$checked===null?null:count($published['days']??[]),'message'=>$message,
        ];
    }

    private function requests(int $company,string $provider,array $sync,array $jobs,bool $configured,bool $active):array
    {
        if($provider==='pttavm'){
            $last=$sync['lastSuccessAt']??null;
            $status=$this->status($jobs['PTT AVM']??null,$last,$configured,$active,
                5*SyncFreshness::TARGET_SECONDS,isset($sync['scan']));
            if($status['status']==='ready')$status=array_replace($status,['status'=>'probe','readVerified'=>true]);
            return [...$status,'coverage'=>'order_status_returns','message'=>$status['message']??'Siparişteki iptal ve iade durumları okunur. Açık iade taleplerini satıcı panelinden kontrol edin.'];
        }
        if($provider==='trendyol'){
            $state=$configured?(new TrendyolClaimStore($this->db))->read($company):[];
            return $this->status($jobs[TrendyolClaimAdapter::JOB]??null,$state['returnRequests']['checkedAt']??null,
                $configured,$active,1800,isset($state['scan']));
        }
        $state=$provider==='hepsiburada'?($sync['financial']??[]):$sync;
        $last=$state['returnRequests']['checkedAt']??null;
        $status=!$active?'inactive':(!$configured?'not_configured':(!empty($state['returnRequestError'])?'retry':(!$last?'probe':
            (SyncFreshness::age($last,time())>3600?'stale':'ready'))));
        return ['status'=>$status,'lastSuccessAt'=>$last,'nextRunAt'=>null,'attempts'=>0,'count'=>null];
    }

    public function payout(int $company,string $provider,array $jobs,bool $configured,bool $active): array
    {
        if(!isset(UpcomingPayoutAdapter::JOBS[$provider]))return $this->manual($active);
        $state=$configured?$this->financeState($company,UpcomingPayoutAdapter::stateKey($provider)):[];
        $published=$state['published']??[];
        $current=(new UpcomingPayoutStore($this->db))->connection($company,$provider);
        $valid=$current!==null&&($published['connection']??null)===$current&&is_int($published['checkedAt']??null);
        $last=$valid?gmdate(DATE_ATOM,$published['checkedAt']):null;
        $out=$this->status($jobs[UpcomingPayoutAdapter::JOBS[$provider]]??null,$last,$configured,$active,
            2*UpcomingPayoutAdapter::REFRESH_INTERVAL,isset($state['scan']));
        $out['count']=$valid?count($published['days']??[]):null;
        // An empty sales period can return MER-2. Never infer a successful payout read.
        $job=$jobs[UpcomingPayoutAdapter::JOBS[$provider]]??null;
        if($provider==='pazarama'&&$current!==null&&$configured&&$active
            &&($job['state']??null)==='pending'
            &&in_array($job['error']??null,[PazaramaFinanceFailure::MESSAGE,PazaramaFinanceFailure::NO_CONTENT],true)
            &&$out['nextRunAt']!==null&&strtotime($out['nextRunAt'])>=time()-SyncFreshness::ALERT_SECONDS){
            if($job['error']===PazaramaFinanceFailure::NO_CONTENT && $this->emptyPazaramaPeriod($company)){
                $out['status']='no_records';
                $out['message']=PazaramaFinanceFailure::NO_CONTENT;
                $out['failedScans']=0;
            }else{
                $out['status']='retry';
                $out['message']=PazaramaFinanceFailure::MESSAGE;
                $out['failedScans']=max(1,$out['failedScans']);
            }
        }
        return $out;
    }

    /** Only an explicit onboarding plan with a completed current import qualifies. */
    private function hasPazaramaSetup(int $company):bool
    {
        $live=CustomerSetupSelection::stored(CustomerSetupSelection::profile($this->db,$company))['live']??[];
        if(array_diff(['orders','payments'],$live)||!StoreSetupRun::available($this->db)||!IntegrationImportSchema::available($this->db))return false;
        $row=$this->db->one("SELECT s.plan,r.id,r.version,i.credential_revision FROM store_setup_runs s
            JOIN records r ON r.company_id=s.company_id AND r.kind='integration_pazarama'
            JOIN integration_import_runs i ON i.company_id=s.company_id AND i.provider='pazarama'
                AND i.credential_version=r.version AND i.state='complete' AND i.finished_at IS NOT NULL
            WHERE s.company_id=?",[$company]);
        if(!$row)return false;
        $plan=json_decode($row['plan'],true,32,JSON_THROW_ON_ERROR);
        $expected=$plan['providers']['pazarama']??[];
        return ($plan['live']??null)===$live&&($expected['id']??null)===(int)$row['id']
            &&($expected['version']??null)===(int)$row['version']&&$row['credential_revision']!==''
            &&($expected['revision']??null)===$row['credential_revision']
            &&in_array('pazarama',(new InventoryActivationRequest($this->db))->selectedProviders($company),true);
    }

    public function emptyPazaramaPeriod(int $company): bool
    {
        try{
            if((!InventoryWorkflow::enabled($this->db,$company)&&!$this->hasPazaramaSetup($company))
                ||!PazaramaCommissionStore::available($this->db)||!RecentOrderSchema::available($this->db))return false;
            foreach([UpcomingPayoutAdapter::stateKey('pazarama'),PazaramaCommissionStore::PROVIDER] as $key){
                $state=$this->financeState($company,$key);
                if(!empty($state['published'])||!empty($state['scan']['days'])||!empty($state['scan']['unreconciled']))return false;
            }
            $sales=$this->state($company,'sync_pazarama');
            $last=SyncFreshness::recentOrderSuccess($sales,$sales['watermark']??null);
            if(($sales['salesPublished']??false)!==true||!empty($sales['sampleOnly'])||!empty($sales['failure'])||!empty($sales['financialSnapshotHeld'])
                ||strtotime($last??'')>time()+30
                ||(SyncFreshness::age($last,time())??PHP_INT_MAX)>SyncFreshness::ALERT_SECONDS)return false;
            if($this->db->one("SELECT 1 FROM records WHERE company_id=? AND kind='order_pazarama' LIMIT 1",[$company])
                ||$this->db->one("SELECT 1 FROM recent_orders WHERE company_id=? AND provider='pazarama' LIMIT 1",[$company]))return false;
            if(IntegrationImportSchema::tableAvailable($this->db,'profitability_orders','ordered_at')
                &&$this->db->one("SELECT 1 FROM profitability_orders WHERE company_id=? AND provider='pazarama' LIMIT 1",[$company]))return false;
            $supplement=$this->financeState($company,NewPayoutRecords::stateKey('pazarama'));
            return empty($supplement['fullPublished']['days'])&&empty($supplement['newDates']);
        }catch(\Throwable){
            // Inconclusive evidence must leave the original retry visible.
            return false;
        }
    }

    public function payoutWarnings(int $company,array $channels): array
    {
        $jobs=array_column($this->db->all('SELECT provider,state,attempts,next_run,error FROM jobs WHERE company_id=?',[$company]),null,'provider');
        $store=new UpcomingPayoutStore($this->db);
        $warnings=[];
        foreach(UpcomingPayoutAdapter::JOBS as $provider=>$unused){
            $channel=CustomerMarketplaces::PROVIDERS[$provider];
            if(!in_array($channel,$channels,true)||!$store->connection($company,$provider))continue;
            $status=$this->payout($company,$provider,$jobs,true,true)['status'];
            if(in_array($status,['error','retry','stale','missing_queue','no_records'],true))$warnings[]=['channel'=>$channel,'status'=>$status];
        }
        return $warnings;
    }

    private function state(int $company,string $kind): array
    {
        $row=$this->db->one('SELECT payload FROM records WHERE company_id=? AND kind=?',[$company,$kind]);
        return $row?json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR):[];
    }

    private function financeState(int $company,string $key): array
    {
        if(!PazaramaCommissionStore::available($this->db))return [];
        $row=(new FinanceStore($this->db))->state($company,$key);
        return $row?json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR):[];
    }

    private function manual(bool $active): array
    {
        return ['status'=>$active?'manual':'inactive','lastSuccessAt'=>null,'nextRunAt'=>null,'attempts'=>0,'count'=>null];
    }

    private function status(?array $job,?string $last,bool $configured,bool $active,int $freshFor,bool $scanning): array
    {
        $attempts=(int)($job['attempts']??0);
        $next=isset($job['next_run'])?(int)$job['next_run']:null;
        $state=$job['state']??null;
        $status=match (true) {
            !$active=>'inactive',!$configured=>'not_configured',!$job=>'missing_queue',
            in_array($state,['blocked','failed'],true)=>'error',
            ($state==='running'||$scanning)&&$attempts===0&&$last!==null&&SyncFreshness::age($last,time())<=$freshFor=>'ready',
            $state==='running'=>'running',$attempts>0=>'retry',
            $next!==null&&$next<time()-$freshFor=>'stale',$scanning=>'running',
            $last===null=>'waiting',SyncFreshness::age($last,time())>$freshFor=>'stale',default=>'ready',
        };
        $detail=[];
        if(in_array($status,['error','retry','running'],true)&&$attempts>0){
            if(($job['error']??null)===PazaramaFinanceFailure::MESSAGE)$detail['message']=PazaramaFinanceFailure::MESSAGE;
            elseif($state==='blocked'&&SyncQueue::authorizationDenied($job['error']??null))
                $detail['message']='Pazaryeri mevcut API bilgileriyle erişimi reddediyor. Son alınan veriler korunuyor.';
        }
        return ['status'=>$status,'lastSuccessAt'=>$last,'nextRunAt'=>$state==='pending'&&$next!==null?gmdate(DATE_ATOM,$next):null,
            'attempts'=>$attempts,'failedScans'=>max(0,$attempts-(int)($state==='running')),'count'=>null,...$detail];
    }
}

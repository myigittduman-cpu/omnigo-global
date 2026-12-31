<?php
declare(strict_types=1);
namespace Omnigo;

/** Schedule store-scoped order and catalogue reads. */
final class DirectMarketplaceTransfers
{
    public const LABELS=MarketplaceCatalog::DIRECT_LABELS;

    public function __construct(private Database $db,private DirectMarketplaceStore $store){}

    public static function jobs(string $provider): array
    {
        return ['orders'=>self::LABELS[$provider],'stock'=>self::LABELS[$provider].' Stok'];
    }

    public static function readsCatalog(string $provider): bool
    {
        return $provider !== 'shopify';
    }

    public static function serviceJobs(string $provider):array
    {
        return match($provider){
            'amazontr'=>['requests'=>'Amazon Türkiye İptal Talepleri','amazonReturns'=>'Amazon Türkiye İade Raporu','amazonFbaReturns'=>'Amazon Türkiye Depo İadeleri','amazonPayments'=>'Amazon Türkiye Ödemeleri','finance'=>'Amazon Türkiye Finans Hareketleri','reconciliation'=>'Amazon Türkiye Sipariş Mutabakatı'],
            'ciceksepeti'=>['productQuestions'=>'Çiçeksepeti Ürün Soruları','orderQuestions'=>'Çiçeksepeti Sipariş Soruları','requests'=>'Çiçeksepeti İade Talepleri','reconciliation'=>'Çiçeksepeti Sipariş Mutabakatı'],
            'mediamarkt'=>['requests'=>'MediaMarkt Türkiye İade Talepleri','reconciliation'=>'MediaMarkt Türkiye Sipariş Mutabakatı','finance'=>'MediaMarkt Türkiye Finans Dönemleri'],
            'teknosa'=>[
                'orderQuestions'=>'Teknosa Müşteri Mesajları',
                'requests'=>'Teknosa İade Talepleri',
                'finance'=>'Teknosa Finans Dönemleri',
                'reconciliation'=>'Teknosa Sipariş Mutabakatı',
            ],
            'shopify'=>['workspaceCatalog'=>'Shopify Ürün Okuması','requests'=>'Shopify İptal ve İade Durumları','finance'=>'Shopify Finans Hareketleri','reconciliation'=>'Shopify Sipariş Mutabakatı'],
            default=>[],
        };
    }

    public static function allJobs(string $provider):array
    {
        return self::jobs($provider)+self::serviceJobs($provider);
    }

    public static function scope(string $type):string
    {
        return match($type){'workspaceCatalog'=>'fileCenter','stock'=>'inventory','requests','amazonReturns','amazonFbaReturns'=>'returns','finance','amazonPayments'=>'payments','productQuestions','orderQuestions'=>'inbox',default=>'orders'};
    }

    public static function jobNames(): array
    {
        return array_merge(...array_map(static fn(string $provider)=>array_values(self::allJobs($provider)),array_keys(self::LABELS)));
    }

    /** Share the existing worker deadline without changing channel-specific refresh intervals. */
    public static function runDue(SyncQueue $queue, int $deadline, ?int $fiesta): void
    {
        if (time()+5 >= $deadline) return;
        $requests = [];
        $stock = [];
        foreach (array_keys(self::LABELS) as $provider) {
            $service = self::serviceJobs($provider);
            if (isset($service['requests'])) $requests[] = $service['requests'];
            $stock[] = self::jobs($provider)['stock'];
        }

        // Protect the oldest job first, then give returns a separate turn across all stores.
        $all = self::jobNames();
        if (!$queue->runOne(null, $all, $deadline)) return;
        if (time()+5 < $deadline) $queue->runOne(null, $requests, $deadline);

        if ($fiesta !== null) {
            if (time()+5 < $deadline) {
                $amazon = self::serviceJobs('amazontr');
                $queue->runOne(null, [$amazon['requests'], $amazon['amazonReturns'], $amazon['amazonFbaReturns']],
                    $deadline, company: $fiesta);
            }
            for ($page=0; $page<2 && time()+5 < $deadline; ++$page) {
                if (!$queue->runOne(null, $stock, $deadline, company: $fiesta)) break;
            }
        }
        // Drain bursts in due order. Bound even fast deferrals and keep time for other queues.
        for ($extra=0; $extra<5 && time()+5 < $deadline; ++$extra) {
            if (!$queue->runOne(null, $all, $deadline)) break;
        }
    }

    public static function adapters(Database $db,DirectMarketplaceStore $store): array
    {
        $result=[];
        foreach(self::LABELS as $provider=>$label){
            foreach(self::allJobs($provider) as $type=>$job)$result[$job]=new DirectMarketplaceSyncAdapter($db,$store,$provider,$type);
        }
        return $result;
    }

    public static function scheduleNewReadJobs(Database $db): void
    {
        $queue=new SyncQueue($db);
        $services=['amazontr'=>['requests','amazonReturns','amazonFbaReturns','amazonPayments','finance'],'mediamarkt'=>['finance'],
            'teknosa'=>['orderQuestions','requests','finance'],'shopify'=>['requests','finance','workspaceCatalog']];
        foreach(DirectOrderReconciliation::PROFILES as $provider)$services[$provider][]='reconciliation';
        foreach($services as $provider=>$types){
            foreach($types as $type){
                $job=self::serviceJobs($provider)[$type];
                foreach($db->all('SELECT j.company_id FROM jobs j LEFT JOIN jobs a ON a.company_id=j.company_id AND a.provider=? WHERE j.provider=? AND a.id IS NULL',
                    [$job,self::jobs($provider)['orders']]) as $row){
                    $company=(int)$row['company_id'];
                    if(CustomerSetupSelection::jobEnabled($db,$company,$job))$queue->enqueue($company,$job);
                }
            }
        }
    }

    public function start(int $company,string $provider,int $expected,array $actor): array
    {
        Security::admin($actor);
        return TransactionRetry::run($this->db,function()use($company,$provider,$expected){
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);
            $record=$this->store->read($company,$provider);
            $config=$record['fields']??[];
            if(($record['version']??null)!==$expected||!isset($config[DirectMarketplaceConnections::definition($provider)['fields'][0][0]])){
                Http::fail(409,'Güncel API bilgilerini kaydedip yeniden deneyin.');
            }
            if($reason=$this->unavailable($company,$provider,$config))Http::fail($reason[0],$reason[1]);
            return $this->schedule($company,$provider);
        });
    }

    /** Called inside the connection-save transaction, with the store row locked. */
    public function afterCredentialsSaved(int $company,string $provider,array $config):array
    {
        if($reason=$this->unavailable($company,$provider,$config)){
            return ['message'=>'API bilgileri kaydedildi. '.$reason[1],'transfer'=>$this->status($company,$provider)];
        }
        $result=$this->schedule($company,$provider);
        $result['message']='API bilgileri kaydedildi. '.$result['message'];
        return $result;
    }

    private function unavailable(int $company,string $provider,array $config):?array
    {
        if($provider==='ciceksepeti'&&($config['environment']??null)!=='production'){
            return [409,'Canlı aktarım için Çiçeksepeti API ortamını Canlı olarak kaydedin.'];
        }
        if($provider==='amazontr'&&empty($config['sellerId'])){
            return [409,'Amazon stok aktarımı için Satıcı Kimliği alanını kaydedin.'];
        }
        $catalog=self::readsCatalog($provider)&&!FiestaParasutCards::protectedStock($this->db,$company);
        if(!CustomerSetupSelection::hasLive($this->db,$company,'orders')){
            return [409,'Mağazanın çalışma kapsamında sipariş aktarımı etkin olmalıdır.'];
        }
        // Explicit setup selections can start order reads before the first catalog activation.
        if($catalog&&!isset(CustomerSetupSelection::profile($this->db,$company)['setupOptions'])
            &&!(new InventorySettings($this->db))->marketplaceEnabled($company)){
            return [409,'Mağazanın çalışma kapsamında sipariş ve pazaryeri stok aktarımı etkin olmalıdır.'];
        }
        if(!RecentOrderSchema::available($this->db)||
            ($this->catalogRequested($company,$provider)&&!IntegrationImportSchema::tableAvailable($this->db,'inventory_catalog_jobs','company_id'))){
            return [503,'Sipariş veya stok aktarım tablosu şu anda hazır değil.'];
        }
        return null;
    }

    private function catalogRequested(int $company,string $provider):bool
    {
        if(!self::readsCatalog($provider)||FiestaParasutCards::protectedStock($this->db,$company))return false;
        $profile=CustomerSetupSelection::profile($this->db,$company);
        return ($profile['workspacePolicy']['inventory']['mode']??'marketplace')!=='store'
            &&(!isset($profile['setupOptions'])||in_array('inventory',$profile['setupOptions']['live'],true));
    }

    /** Called under the tenant lock after a complete, revision-checked order read. */
    public function resumeCatalog(int $company,string $provider):void
    {
        if(!self::readsCatalog($provider)||FiestaParasutCards::protectedStock($this->db,$company))return;
        $job=self::jobs($provider)['stock'];
        if($this->db->one('SELECT id FROM jobs WHERE company_id=? AND provider=?',[$company,$job]))return;
        if(!$this->catalogRequested($company,$provider)
            ||!$this->db->one('SELECT company_id FROM inventory_catalog_jobs WHERE company_id=? AND provider=? AND next_run=?',[$company,$provider,PHP_INT_MAX]))return;
        $settings=new InventorySettings($this->db);
        if(!$settings->marketplaceEnabled($company)){
            // Mixed stores keep the standard first-import checks. Direct-only stores have no such job.
            $live=CustomerSetupSelection::profile($this->db,$company)['setupOptions']['live']??[];
            if(!in_array('orders',$live,true)||!in_array('inventory',$live,true)
                ||(new InventoryActivationRequest($this->db))->selectedProviders($company))return;
            $settings->ensureJob($company);
            $this->db->run('INSERT INTO inventory_tracking(company_id,started_at) VALUES(?,?)',[$company,gmdate('c')]);
        }
        if(CustomerSetupSelection::jobEnabled($this->db,$company,$job))(new SyncQueue($this->db))->enqueue($company,$job);
    }

    private function schedule(int $company,string $provider):array
    {
        $queue=new SyncQueue($this->db);
        $catalog=$this->catalogRequested($company,$provider);
        if($catalog){
            $insert=$this->db->mysql()?'INSERT IGNORE':'INSERT OR IGNORE';
            $this->db->run("$insert INTO inventory_catalog_jobs(company_id,provider,next_run) VALUES(?,?,?)",[$company,$provider,PHP_INT_MAX]);
        }
        foreach(self::allJobs($provider) as $type=>$job){
            if(!CustomerSetupSelection::jobEnabled($this->db,$company,$job))continue;
            $queue->enqueue($company,$job);
            // Preserve active jobs and provider retry windows on repeated starts.
            $this->db->run("UPDATE jobs SET state='pending',attempts=0,error=NULL,next_run=? WHERE company_id=? AND provider=? AND state='blocked' AND lease_token IS NULL",[
                time(),$company,$job,
            ]);
        }
        if(FiestaParasutCards::protectedStock($this->db,$company)){
            return ['message'=>'Sipariş ve etkin servisler sıraya alındı. Ürün ve stok kaynağı Paraşüt Ana Depo.',
                'transfer'=>$this->status($company,$provider)];
        }
        if(self::readsCatalog($provider)&&(!$catalog||!(new InventorySettings($this->db))->marketplaceEnabled($company))){
            return ['message'=>'Sipariş ve etkin servislerin okuma görevleri sıraya alındı. '.($catalog
                ?'Stok için ilk başarılı bağlantı kontrolleri bekleniyor.':'Pazaryeri stok aktarımı seçili değil.'),
                'transfer'=>$this->status($company,$provider)];
        }
        return ['message'=>!self::readsCatalog($provider)?'Shopify sipariş ve etkin servis okuma görevleri sıraya alındı.' : (self::serviceJobs($provider)
            ?'Sipariş, stok ve etkin servislerin okuma görevleri sıraya alındı.'
            :'Sipariş ve stok okuma görevleri sıraya alındı.'),
            'transfer'=>$this->status($company,$provider)];
    }

    public function setupNotice(int $company,string $provider):?string
    {
        $record=$this->store->read($company,$provider);
        $config=$record['fields']??[];
        if(!isset($config[DirectMarketplaceConnections::definition($provider)['fields'][0][0]]))return null;
        return $this->unavailable($company,$provider,$config)[1]??null;
    }

    public function status(int $company,string $provider): array
    {
        $result=[];
        $protected=FiestaParasutCards::protectedStock($this->db,$company);
        foreach(self::allJobs($provider) as $type=>$job){
            if(($protected&&in_array($type,['stock','workspaceCatalog'],true))||($type==='stock'&&!self::readsCatalog($provider))){
                $result[$type]=['state'=>'unused','error'=>null,'lastSuccessAt'=>null,'attempts'=>0,
                    'partial'=>false,'pages'=>0,'totalPages'=>null];
                continue;
            }
            $row=$this->db->one('SELECT state,next_run,attempts,error FROM jobs WHERE company_id=? AND provider=?',[$company,$job]);
            $snapshot=$this->db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',[DirectMarketplaceSyncAdapter::stateKey($company,$provider,$type)]);
            $progress=$row&&$snapshot?json_decode($snapshot['preference_value'],true,64,JSON_THROW_ON_ERROR):[];
            if($type==='workspaceCatalog'&&$progress&&($progress['connectionVersion']??null)!==$this->store->version($company,$provider))$progress=[];
            $completed=$progress['lastCompletedAt']??null;
            $result[$type]=['state'=>$row['state']??'idle','error'=>SyncQueue::errorMessage($row['error']??null),'lastSuccessAt'=>$completed,
                'reportStatus'=>$progress['returnReportStatus']??null,'attempts'=>(int)($row['attempts']??0),'partial'=>isset($progress['page']),
                'pages'=>(int)($progress['page']??0),'totalPages'=>$progress['totalPages']??null];
            if(($row['state']??null)==='pending'&&isset($progress['pageRecovery'])
                &&($row['error']??null)!==SyncQueue::FLOWER_CATALOG_RATE_LIMIT){
                $result[$type]['error']=match($progress['pageRecovery']){
                    'catalogLimit'=>'Amazon sorgu sınırına ulaşıldı. İlk 1.000 ilan okundu. Kalan ilanların durumu korunuyor.',
                    'incompleteCatalog'=>'Katalog eksiksiz doğrulanamadı. Son başarılı kayıtlar korunarak ilk sayfadan yeniden okunacak.',
                    'invalidCursor'=>'Sayfa anahtarı geçersiz. Aynı tarih aralığı ilk sayfadan yeniden okunacak.',
                    default=>$result[$type]['error'],
                };
            }
            if($type==='requests'&&$provider==='shopify')$result[$type]['returnDetails']=$progress['requests']['returnDetails']??false;
            if($type==='stock'&&$provider==='ciceksepeti'&&isset($progress['catalogPending'])
                &&($progress['connectionVersion']??null)===$this->store->version($company,$provider))
                $result[$type]['pendingApprovalCount']=count($progress['catalogPending']);
            if($type==='workspaceCatalog'){
                $result[$type]['count']=$progress['catalogCount']??null;
                $result[$type]['locationCheck']=$progress['locationCheck']??null;
            }
            if($type==='amazonPayments')$result[$type]['count']=count($progress['payoutItems']??[]);
            if($type==='reconciliation'){
                $result[$type]['comparison']=$progress['comparison']??null;
                $result[$type]['connectionVersion']=$progress['connectionVersion']??null;
            }
        }
        return $result;
    }
}

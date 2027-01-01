<?php
declare(strict_types=1);
namespace Omnigo;

final class ConnectionHealth
{
    private const PRICE_CANCELLED_BY_USER='Kullanıcı isteğiyle fiyat gönderimi durduruldu.';

    public function __construct(private Database $db,private ?DeliveryCipher $cipher=null,private ?InventoryMarketplaceStatus $inventory=null) {}
    private function latestUpdates(int $company,array &$operations=[],array &$priceTimes=[]): array
    {
        $latest=[];$jobs=[];
        $record=static function(string $provider,string $operation,int $created,string $state) use (&$latest):void {
            $previous=$latest[$provider][$operation]['created']??-1;
            if($created<$previous)return;
            if($created>$previous)$latest[$provider][$operation]=['created'=>$created,'states'=>[]];
            $latest[$provider][$operation]['states'][]=$state;
        };
        if(IntegrationImportSchema::tableAvailable($this->db,'marketplace_price_jobs','receipt')){
            // Exclude unsent cancellations before MAX(created) and from tied rows.
            // HEX keeps the marker byte-exact even with case-insensitive MySQL collations.
            $visible="(state IN ('failed','uncertain','queued','checking') OR (state='succeeded' AND NULLIF(receipt,'') IS NOT NULL))
                AND NOT (state='failed' AND COALESCE(LENGTH(receipt),0)=0 AND HEX(COALESCE(message,''))=HEX(?))";
            $rows=$this->db->all("SELECT q.*,
                CASE WHEN q.provider='amazontr' AND q.state='failed' AND q.message LIKE ? THEN 'closed' ELSE q.state END outcome
                FROM marketplace_price_jobs q
                JOIN (SELECT company_id,provider,MAX(created) AS created FROM marketplace_price_jobs WHERE company_id=? AND $visible GROUP BY company_id,provider) newest
                ON newest.company_id=q.company_id AND newest.provider=q.provider AND newest.created=q.created WHERE $visible",
                [MarketplacePriceWorker::AMAZON_CLOSED.'%',$company,self::PRICE_CANCELLED_BY_USER,self::PRICE_CANCELLED_BY_USER]);
            foreach($rows as $row)$jobs[]=[...$row,'operation'=>'price','at'=>(int)$row['created']];
        }
        if(IntegrationImportSchema::tableAvailable($this->db,'marketplace_stock_requests','receipt_id')){
            $visible="(state IN ('failed','uncertain','queued','sending','accepted') OR (state='succeeded' AND NULLIF(receipt_id,'') IS NOT NULL))";
            $cutoff=FiestaParasutCards::migrationCutoff($this->db,$company);
            if($cutoff!==null)$visible.=$cutoff===0?' AND 1=0':" AND created>='".gmdate('Y-m-d\TH:i:s',$cutoff)."'";
            foreach(MarketplaceStockJob::CHANNELS as $provider=>$label){
                $filter=$provider==='hepsiburada'?"(request_id LIKE ? OR request_id NOT LIKE 'pilot:%')":"request_id LIKE ?";
                $args=[$company,'pilot:'.$provider.':%'];
                $rows=$this->db->all("SELECT * FROM marketplace_stock_requests WHERE company_id=? AND $visible AND $filter
                    AND created=(SELECT MAX(created) FROM marketplace_stock_requests WHERE company_id=? AND $visible AND $filter)",[...$args,...$args]);
                foreach($rows as $row)$jobs[]=[...$row,'provider'=>$provider,'operation'=>'stock','outcome'=>$row['state'],'at'=>strtotime($row['created'])?:0];
            }
        }
        $readbacks=$this->catalogueReadbacks($company,$jobs);
        foreach($jobs as $index=>$row){
            $record($row['provider'],$row['operation'],$row['at'],isset($readbacks[$index])?'succeeded':$row['outcome']);
        }
        $result=[];
        foreach($latest as $provider=>$entry){
            $at=$entry['price']['created']??0;
            if($at>0&&$at<=time()+60)$priceTimes[$provider]=$at;
            $stock=array_values(array_unique($entry['stock']['states']??[]));
            $price=array_values(array_unique($entry['price']['states']??[]));
            foreach(['stock'=>$stock,'price'=>$price] as $operation=>$outcomes){
                $operations[$provider][$operation]=match(true){
                    in_array('failed',$outcomes,true)=>'failed',
                    in_array('uncertain',$outcomes,true)=>'uncertain',
                    (bool)array_intersect($outcomes,['queued','checking','sending','accepted'])=>'updating',
                    in_array('closed',$outcomes,true)=>'closed',
                    $outcomes===['succeeded']=>'succeeded',
                    default=>'unverified',
                };
            }
            $states=[...$stock,...$price];
            $result[$provider]=match(true){
                in_array('failed',$states,true),in_array('uncertain',$states,true)=>'error',
                in_array('updating',$operations[$provider],true)=>'updating',
                in_array('closed',$price,true)=>'price_closed',
                $stock===['succeeded']&&$price===['succeeded']=>'ready',
                $stock===['succeeded']=>'stock_only',
                $price===['succeeded']=>'price_only',
                default=>'unverified',
            };
            // No price job to acknowledge. Verify current prices independently of write receipts.
            if($result[$provider]==='stock_only'&&!$price&&in_array($provider,['mediamarkt','teknosa'],true)
                &&($this->inventory??=new InventoryMarketplaceStatus($this->db))->activePricesMatch($company,$provider)){
                $operations[$provider]['price']='succeeded';
                $operations[$provider]['priceSource']='active_catalog_readback';
                $result[$provider]='ready';
            }
        }
        return $result;
    }

    private function catalogueReadbacks(int $company,array $jobs): array
    {
        $candidates=array_filter($jobs,static fn(array $job):bool=>
            isset($job['listing_key'],$job['product_key'],$job['sku'],$job['remote_id'],$job['connection_version'])
            &&in_array($job['outcome'],['failed','uncertain','closed'],true));
        if(!$candidates||!IntegrationImportSchema::tableAvailable($this->db,'inventory_listings','observed_at'))return [];
        $keys=array_values(array_unique(array_column($candidates,'listing_key')));
        $marks=implode(',',array_fill(0,count($keys),'?'));
        $cutoff=time()-1800;
        $listings=[];
        foreach($this->db->all("SELECT * FROM inventory_listings WHERE company_id=? AND observed_at>=? AND listing_key IN ($marks)",
            [$company,gmdate('Y-m-d\\TH:i:s',$cutoff),...$keys]) as $row)$listings[$row['provider']][$row['listing_key']]=$row;
        $passes=array_column($this->db->all('SELECT provider,last_success,error FROM inventory_catalog_jobs WHERE company_id=?',[$company]),null,'provider');
        $versions=[];$verified=[];
        foreach($candidates as $index=>$job){
            $provider=$job['provider'];
            $listing=$listings[MarketplaceStockJob::CHANNELS[$provider]??''][$job['listing_key']]??null;
            $pass=$passes[$provider]??[];
            if(!$listing||!empty($pass['error'])||$listing['sku']!==$job['sku']||$listing['product_key']!==$job['product_key'])continue;
            $observed=strtotime($listing['observed_at']);
            if($observed<=$job['at']||$observed>(strtotime($pass['last_success']??'')?:0))continue;
            $destination=$provider==='hepsiburada'?HepsiburadaStockIdentity::catalogSku($listing):$listing['remote_id'];
            $version=$versions[$provider]??=MarketplaceStockJob::connectionVersion($this->db,$company,$provider)??0;
            if($destination!==$job['remote_id']||$version!==(int)$job['connection_version'])continue;
            $evidence=json_decode($listing['evidence'],true,32,JSON_THROW_ON_ERROR);
            if($job['operation']==='price'){
                if(($evidence['saleActive']??null)!==1||($evidence['offerPriceCents']??null)!==(int)$job['price'])continue;
            }elseif($listing['source_quantity']===null||(int)$listing['source_quantity']!==(int)$job['quantity'])continue;
            $verified[$index]=true;
        }
        return $verified;
    }

    private function catalogWriteAvailability(int $company,array $item,array $koctasSource):?string
    {
        if(!$item['active']||!$item['updatesEnabled']||!in_array($item['updateResult'],[null,'price_only','price_closed'],true)
            ||!empty($item['writeApprovalPending']))return null;
        if($item['channel']==='Pazarama'&&!empty($item['catalogEmpty'])&&empty($item['catalogRead']['error'])
            &&(SyncFreshness::age($item['catalogRead']['last_success']??null,time())??PHP_INT_MAX)<1800)return 'no_listing';
        $provider=$item['provider']??($item['channel']==='Koçtaş'?'koctas':null);
        if(!in_array($provider,['koctas','amazontr','ciceksepeti','mediamarkt','teknosa','shopify'],true))return null;
        $source=$provider==='koctas'?$koctasSource:MarketplaceStockJob::directCatalog($this->db,$company,$provider,time());
        if(($source['state']??null)!=='verified'){
            return ($item['transfers']['catalog']['status']??null)==='running'?'catalog_running':null;
        }
        $cutoff=gmdate('Y-m-d\TH:i:s',$source['cutoffAt']??max(time()-1800,$source['startedAt']));
        $sale=(new IntegrationImportCatalogSummary($this->db))->saleExpression();
        $counts=$this->db->one("SELECT COUNT(*) total, SUM(CASE WHEN ($sale)=0 THEN 1 ELSE 0 END) closed,
            SUM(CASE WHEN ($sale)=1 THEN 1 ELSE 0 END) active,
            SUM(CASE WHEN l.source_quantity=0 THEN 1 ELSE 0 END) zero_stock
            FROM inventory_listings l WHERE l.company_id=? AND l.provider=? AND l.observed_at>=?
            AND l.remote_id NOT LIKE 'order-sku:%'",[$company,$item['channel'],$cutoff]);
        $total=(int)($counts['total']??0);
        if($total===0)return 'no_listing';
        if($item['updateResult']===null&&(int)$counts['active']>0)return 'send_untested';
        if((int)$counts['closed']!==$total)return null;
        if($provider==='koctas'&&(int)$counts['zero_stock']===$total)return 'zero_stock';
        return 'no_open_listing';
    }

    private function amazonShippingStatus(int $company): ?string
    {
        $version=(new DirectMarketplaceStore($this->db))->version($company,'amazontr');
        if($version===null)return null;
        $row=$this->db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',
            [DirectMarketplaceSyncAdapter::stateKey($company,'amazontr','orders')]);
        $sync=json_decode($row['preference_value']??'{}',true,64);
        if(($sync['connectionVersion']??null)!==$version)return null;
        $status=$sync['shippingReport']['status']??null;
        return in_array($status,['permission_required','retry','requested','unavailable','matched','unmatched'],true)?$status:null;
    }

    public function report(array $user,int $page=0,?int $selectedCompany=null): array
    {
        Security::admin($user);
        $priceTimes=[];
        $report=$this->collect($user,$page,$selectedCompany,false,false,$priceTimes);
        if($selectedCompany===1&&(new UpcomingPayoutStore($this->db))->pilot()===$selectedCompany){
            $health=(new VizyonaWebSync($this->db,dirname(__DIR__).'/storage'))->health();
            $report['vizyonaWeb']=array_intersect_key($health,array_flip(['configured','sourceState','attemptedAt']));
        }
        if($selectedCompany!==null&&empty($user['websiteOnly'])&&FiestaWebOrders::matches($selectedCompany,FiestaWebOrders::PROJECT)){
            $web=(new FiestaWebHealth($this->db))->report($selectedCompany);
            if($web!==null)$report['fiestaWeb']=$web;
            $warehouse=(new FiestaWarehouseHealth($this->db))->report($selectedCompany,array_column($report['items'],'channel'),$web['stock']??null);
            if($warehouse!==null){
                $report['mainWarehouse']=$warehouse;
                $providers=array_flip(MarketplaceStockJob::CHANNELS);
                foreach($report['items'] as &$item){
                    if(isset($providers[$item['channel']]))$item['provider']??=$providers[$item['channel']];
                    $item['priceOperationAt']=$priceTimes[$item['provider']??'']??null;
                }
                unset($item);
            }
        }
        return $report;
    }

    public function storeReport(array $user,int $company):array
    {
        if(!CustomerPermissions::storeOverview($this->db,$user,$company))Http::fail(403,'Bu ekrana erişemezsiniz.');
        // Skip shipment, sales and catalog details. Never return provider error payloads.
        $report=$this->collect($user,0,$company,true,true);
        $fields=array_flip(['companyId','companyName','channel','storeName','active','status','lastSuccessAt',
            'coverageFrom','nextRunAt','queueState','attempts','catalogEmpty','updateOperations','writeApprovalPending',
            'updateResult','updatesEnabled','provider','direct','marketplaceReadAt','externalStockOwner','writeAvailability','healthGrace']);
        $serviceFields=array_flip(['coverage','status','lastSuccessAt','nextRunAt','lastProgressAt','failedScans','readVerified','attempts']);
        $transferFields=array_flip(['status','pages','totalPages']);
        $items=[];
        foreach($report['items'] as $item){
            if((int)$item['companyId']!==$company||$item['channel']==='Shopify')continue;
            $card=array_intersect_key($item,$fields);
            $card['services']=$card['transfers']=[];
            foreach(['catalog','questions','requests','payouts'] as $key){
                if(isset($item['services'][$key]))$card['services'][$key]=array_intersect_key($item['services'][$key],$serviceFields);
            }
            foreach(['orders','catalog'] as $key){
                if(isset($item['transfers'][$key]))$card['transfers'][$key]=array_intersect_key($item['transfers'][$key],$transferFields);
            }
            $catalog=$item['catalogRead']??[];
            $card['catalogRead']=array_intersect_key($catalog,array_flip(['last_success','attempts']));
            if(!empty($catalog['error']))$card['catalogRead']['error']='Katalog okuması doğrulanamadı.';
            $card['reconciliation']=array_intersect_key($item['reconciliation']??[],array_flip(['state','total','directCheck','checkedAt']));
            $items[]=$card;
        }
        return ['company'=>$report['company'],'checkedAt'=>$report['checkedAt'],'items'=>$items,'readOnly'=>true];
    }

    public function observeGrace(int $deadline,int $afterCompany=0):int
    {
        $companies=$this->db->all('SELECT DISTINCT company_id FROM jobs WHERE company_id>? AND '.PortalCompanies::related($this->db,'company_id').' ORDER BY company_id LIMIT 10',[$afterCompany]);
        $cursor=$afterCompany;
        foreach($companies as $company){
            if(time()>=$deadline)return $cursor;
            $cursor=(int)$company['company_id'];
            try{$this->collect(['role'=>'system'],0,$cursor,true);}
            catch(\Throwable $error){error_log('Omnigo bağlantı kontrolü: '.get_class($error));}
        }
        return count($companies)===10?$cursor:0;
    }

    private function collect(array $user,int $page,?int $selectedCompany,bool $observeOnly,bool $readOnly=false,array &$priceTimes=[]):array
    {
        if($page<0||$page>10000)Http::fail(400,'Sayfa numarası geçersiz.');
        $companies=$selectedCompany===null
            ?PortalCompanies::all($this->db,limit:21,offset:$page*20)
            :PortalCompanies::selected($this->db,$selectedCompany);
        if($selectedCompany!==null&&!$companies)Http::fail(404,'Firma bulunamadı.');
        if($selectedCompany!==null)$page=0;
        $hasMore=count($companies)>20;$companies=array_slice($companies,0,20);$items=[];
        foreach($companies as $company) {
            $id=(int)$company['id'];$state=[];$configured=[];
            // Encrypted integration payloads, API keys and lease tokens are never selected.
            foreach($this->db->all("SELECT kind FROM records WHERE company_id=? AND kind IN ('integration_koctas','integration_pazarama','integration_n11','integration_hepsiburada','integration_pttavm','integration_idefix','integration_trendyol')",[$id]) as $r)$configured[$r['kind']]=true;
            foreach($this->db->all("SELECT kind,payload FROM records WHERE company_id=? AND kind IN ('sync_koctas','sync_pazarama','sync_n11','sync_hepsiburada','sync_pttavm','sync_idefix','sync_trendyol')",[$id]) as $r)$state[$r['kind']]=json_decode($r['payload'],true,32,JSON_THROW_ON_ERROR);
            $jobs=[];foreach($this->db->all('SELECT provider,state,next_run,attempts,error,lease_until FROM jobs WHERE company_id=?',[$id]) as $r)$jobs[$r['provider']]=$r;
            $markets=(new Repository($this->db))->records($id,'channels',$user);
            $catalogJobs=IntegrationImportSchema::tableAvailable($this->db,'inventory_catalog_jobs','company_id')
                ?array_column($this->db->all('SELECT provider,last_success,error,attempts FROM inventory_catalog_jobs WHERE company_id=?',[$id]),null,'provider'):[];
            $catalogProgress=IntegrationImportSchema::tableAvailable($this->db,'inventory_catalog_progress','company_id')
                ?array_column($this->db->all('SELECT provider,state,pages_done,total_pages,items_done FROM inventory_catalog_progress WHERE company_id=?',[$id]),null,'provider'):[];
            foreach($this->db->all("SELECT kind,payload FROM records WHERE company_id=? AND kind LIKE 'catalog_fault_%'",[$id]) as $fault){
                $provider=substr($fault['kind'],strlen('catalog_fault_'));
                if(!isset($catalogJobs[$provider]))continue;
                $catalogJobs[$provider]['error']=json_decode($fault['payload'],true)['error'];
                $catalogJobs[$provider]['attempts']=max(1,(int)$catalogJobs[$provider]['attempts']);
            }
            $pilot=MarketplaceStockPilot::load();
            $updatesEnabled=MarketplaceStockJob::allowed($this->db,$pilot,$id);
            $operations=$priceTimes=[];
            $latestUpdates=$updatesEnabled?$this->latestUpdates($id,$operations,$priceTimes):[];
            $incidentRow=$this->db->one("SELECT payload FROM records WHERE company_id=? AND kind='integration_health'",[$id]);
            $incidents=json_decode($incidentRow['payload']??'{}',true)??[];
            $serviceHealth=new MarketplaceServiceHealth($this->db);
            $clock=new \DateTimeImmutable('now',new \DateTimeZone('Europe/Istanbul'));
            $sales=$selectedCompany===null||$observeOnly?[]:array_column((new MarketplaceSalesSummary($this->db))->dashboard($id,$markets,$clock->format('Y-m'),$clock)['channels'],null,'channel');
            foreach($markets as $market) {
                if(!MarketplaceVisibility::visible($market['name'])||!empty($market['hidden'])||($market['name']==='Trendyol'&&empty($market['selected'])))continue;
                if((!$observeOnly||$readOnly)&&!CustomerMarketplaces::active($market))continue;
                $key=match($market['name']){'Koçtaş'=>'koctas','Pazarama'=>'pazarama','n11'=>'n11','Hepsiburada'=>'hepsiburada','PTT AVM'=>'pttavm','idefix'=>'idefix','Trendyol'=>'trendyol',default=>''};
                $s=$state['sync_'.$key]??[];$j=$jobs[$market['name']]??null;$connected=isset($configured['integration_'.$key]);
                $last=in_array($key,['koctas','n11','pazarama','idefix','hepsiburada','pttavm','trendyol'],true)?($s['lastSuccessAt']??$s['watermark']??$s['checkedAt']??null):($s['checkedAt']??null);
                if(in_array($key,['n11','pazarama','idefix'],true))$last=SyncFreshness::recentOrderSuccess($s,$last);
                $status=!$connected?'not_configured':match($j['state']??'missing'){'failed','blocked'=>'error','running'=>'running',default=>!$j?'missing_queue':(!$last?'waiting':((in_array($key,['pttavm','hepsiburada','idefix','trendyol'],true)&&empty($s['ordersPublished']))||(in_array($key,['n11','pazarama'],true)&&empty($s['salesPublished']))?'probe':(time()-strtotime($last)>(SyncFreshness::fast($key)?SyncFreshness::TARGET_SECONDS:3600)?'stale':'ready')))};
                if((($key==='koctas'&&isset($s['scanEnd']))||($key==='trendyol'&&($s['phase']??'')==='syncing')||(in_array($key,['n11','pazarama','idefix'],true)&&isset($s['scan'])))&&!in_array($status,['error','missing_queue'],true))$status='running';
                if($connected&&($j['state']??null)==='pending'&&(int)$j['attempts']>0)$status='retry';
                if($key==='hepsiburada'&&($s['phase']??'')==='syncing'&&!in_array($status,['error','missing_queue','retry'],true))$status='running';
                $orderTransfer=['status'=>$status];
                $message=match($status){'not_configured'=>'Otomatik bağlantı kurulmadı.','error'=>'Aktarım durdu. Bağlantı bilgilerini ve erişim yetkisini kontrol edin.','missing_queue'=>'Bağlantı kayıtlı ancak zamanlanmış aktarım işi bulunamadı.','waiting'=>'İlk başarılı kontrol bekleniyor.','running'=>'İlk doğrulanmış aktarım tamamlanıyor.','stale'=>SyncFreshness::fast($key)?'Son başarılı aktarım iki dakikadan eski; güncel veri bekleniyor.':'Son başarılı aktarım bir saatten eski.','probe'=>'Okuma kontrolü mevcut. Satış aktarımı henüz yayımlanmıyor.',default=>'Son sipariş aktarımı başarılı.'};
                if($key==='hepsiburada'&&$status==='ready'){
                    $message=!empty($s['salesPublished'])?'Son sipariş, satış, iptal ve gerçekleşmiş iade aktarımı başarılı.':'Son sipariş aktarımı başarılı. İade ve aylık satış mutabakatı henüz doğrulanmadı.';
                    if(!empty($s['financial']['error'])||(!empty($s['financial']['lastSuccessAt'])&&time()-strtotime($s['financial']['lastSuccessAt'])>180))$message='Son sipariş aktarımı başarılı. Satış/iade özeti için yeni doğrulama bekleniyor; son başarılı tutarlar korunuyor.';
                }
                if(in_array($key,['idefix','pttavm','trendyol'],true)&&$status==='ready')$message='Son sipariş aktarımı başarılı. Satış özeti son doğrulanmış siparişlerden hesaplandı.';
                if($status==='retry')$message='Son deneme tamamlanamadı. Kuyruk gecikmeli olarak yeniden deneyecek.';
                if($status==='error'&&($j['state']??null)==='blocked'&&SyncQueue::authorizationDenied($j['error']??null))
                    $message='Pazaryeri mevcut API bilgileriyle erişimi reddediyor. Bağlantı yetkilendirmesinin kontrolü gerekiyor; son alınan veriler korunuyor.';
                $isolated=(new OrderImportQueue($this->db))->count($id,$key);
                if($connected && $key==='pttavm' && !empty($s['recentOrders']['historyBackoff'])
                    && !in_array($status,['error','missing_queue'],true)){
                    $status='retry';
                    $message='Geçmiş sipariş taraması tamamlanamadı. Güncel siparişler ayrı kontrol ediliyor.';
                }
                if($connected&&($isolated||!empty($s['financialSnapshotHeld']))&&!in_array($status,['error','missing_queue'],true)){
                    $status='retry';$message=$isolated.' siparişin kaynak kontrolü bekleniyor. Diğer siparişler aktarılıyor; çelişkili tutarlar yerine son doğrulanmış satış özeti korunuyor.';
                }
                // idefix summaries use the completed order snapshot, not a separate sales record.
                $salesPublished=in_array($key,['koctas','n11','pazarama'],true)&&!empty($s['watermark']);
                if(in_array($key,['idefix','pttavm','trendyol'],true))$salesPublished=!empty($s['ordersPublished'])&&!empty($s['watermark'])&&!empty($s['startDate']);
                if($key==='hepsiburada')$salesPublished=!empty($s['salesPublished'])&&!empty($s['financial']['lastSuccessAt']);
                $active=$market['status']==='active';
                $incident=$incidents[$key]??[];
                $waiting=!empty($incident['open'])?($incident['waitingFor']??[]):[];
                $services=$serviceHealth->channel($id,$key,$s,$jobs,$connected,$active);
                if($key==='pttavm'){
                    $record=PazaramaCommissionStore::available($this->db)?(new FinanceStore($this->db))->state($id,PttavmQuestionClient::STATE_KEY):null;
                    $questions=json_decode($record['payload']??'{}',true);$qJob=$jobs[PttavmQuestionClient::JOB]??null;
                    $qState=match(true){!$connected=>'not_configured',!$active=>'inactive',!$qJob=>'missing_queue',
                        !empty($questions['failure'])||in_array($qJob['state'],['failed','blocked'],true)=>'error',
                        (int)$qJob['attempts']>0=>'retry',empty($questions['lastSuccessAt'])=>($qJob['state']==='running'?'running':'waiting'),
                        SyncFreshness::age($questions['lastSuccessAt'],time())>1800=>'stale',default=>'ready'};
                    $attempts=(int)($qJob['attempts']??0);
                    $services['questions']=['status'=>$qState,'lastSuccessAt'=>$questions['lastSuccessAt']??null,'lastProgressAt'=>$questions['lastPageAt']??null,
                        'nextRunAt'=>isset($qJob['next_run'])?gmdate(DATE_ATOM,(int)$qJob['next_run']):null,'attempts'=>$attempts,
                        'failedScans'=>max(0,$attempts-(int)(($qJob['state']??null)==='running')),'count'=>null];
                }
                if($connected&&$active){
                    foreach(['questions'=>($key==='hepsiburada'?HepsiburadaQuestionClient::JOB:($key==='trendyol'?TrendyolQuestionClient::JOB:$market['name'].' Sorular')),
                             'requests'=>($key==='trendyol'?TrendyolClaimAdapter::JOB:null),
                             'payouts'=>UpcomingPayoutAdapter::JOBS[$key]??null] as $scope=>$job){
                        if($job===null||!array_key_exists($job,$waiting)||!isset($services[$scope]))continue;
                        // A committed page proves progress, but only a completed scan confirms recovery.
                        if($scope==='questions'&&($services[$scope]['status']==='running'
                            ||($services[$scope]['status']==='ready'
                                &&!IntegrationHealthSnapshot::successAfterIncident($job,$services[$scope]['lastSuccessAt'],$incident)))){
                            $progress=$services[$scope]['lastProgressAt']??null;
                            $jobRow=$jobs[$job]??[];
                            $activeRead=($jobRow['state']??null)==='running'&&(int)($jobRow['attempts']??0)===1
                                &&(int)($jobRow['lease_until']??0)>time();
                            $betweenPages=($jobRow['state']??null)==='pending'&&(int)($jobRow['attempts']??0)===0;
                            if(($activeRead||$betweenPages)&&empty($jobRow['error'])&&is_string($progress)
                                &&strtotime($progress)<=time()&&strtotime($progress)>=time()-300
                                &&IntegrationHealthSnapshot::successAfterIncident($job,$progress,$incident)){
                                $services[$scope]['status']='running';
                                continue;
                            }
                        }
                        if($services[$scope]['status']!=='ready'||!IntegrationHealthSnapshot::successAfterIncident($job,$services[$scope]['lastSuccessAt'],$incident)){
                            $services[$scope]['status']='error';
                        }
                    }
                    // Order, question and finance workers can recover independently. Reconciliation
                    // and the overall incident keep their separate evidence and notification rules.
                    $orderJob=$market['name'];
                    $orderSuccess=$last;
                    // Claiming a lease increments attempts before the first request is sent.
                    $publishedOrders = match($key) {
                        'pazarama','n11'=>!empty($s['salesPublished']),
                        'idefix','trendyol','pttavm'=>!empty($s['ordersPublished']),
                        default=>false,
                    };
                    $firstPoll = $publishedOrders && ($j['state']??null)==='running'
                        && (int)$j['attempts']===1 && empty($j['error']) && (int)$j['lease_until']>time()
                        && (!in_array($key,['n11','pttavm'],true) || (empty($s['recentOrders']['historyBackoff'])
                            && !in_array($s['phase']??null,['error','retry'],true)))
                        && empty($s['failure']) && empty($s['financialSnapshotHeld'])
                        && strtotime($last??'')<=time()+30;
                    if($status==='running'&&$last&&$salesPublished&&((int)($j['attempts']??0)===0||$firstPoll)
                        &&(SyncFreshness::age($last,time())??PHP_INT_MAX)<=(SyncFreshness::fast($key)?SyncFreshness::TARGET_SECONDS:3600)){
                        $status='ready';
                        $message='Son sipariş aktarımı başarılı.';
                    }
                    // An older verified recovery can remain in progress, but never mark it fresh.
                    $inProgress=$firstPoll&&$salesPublished&&$status==='running'&&in_array($key,['idefix','trendyol'],true)
                        &&(SyncFreshness::age($last,time())??PHP_INT_MAX)<900;
                    if(array_key_exists($orderJob,$waiting)&&(($status!=='ready'&&!$inProgress)||!IntegrationHealthSnapshot::successAfterIncident($orderJob,$orderSuccess,$incident))){
                        if($status!=='error')$message='Son aktarım sorununun düzeldiği henüz doğrulanmadı.';
                        $status='error';
                    }
                }
                $period=$sales[$market['name']]['periods']['month']??null;
                $catalog=$catalogProgress[$key]??null;
                $transfers=$active&&$connected?['orders'=>$orderTransfer]:[];
                if($transfers&&$catalog){
                    $transfers['catalog']=[
                        'status'=>match($catalog['state']){'queued'=>'waiting','complete'=>'ready','incomplete'=>'error',default=>$catalog['state']},
                        'pages'=>(int)$catalog['pages_done'],
                        'totalPages'=>isset($catalog['total_pages'])?(int)$catalog['total_pages']:null,
                    ];
                }
                $reconciliation=ReconciliationPresentation::summary($s);
                if(!$observeOnly&&$active&&$key==='hepsiburada'&&($reconciliation['counts']['missing']??0)>0){
                    $cipher=$this->cipher??new DeliveryCipher(dirname(__DIR__).'/storage/backup.key');
                    $shipments=(new ReconciliationShipmentDetails($this->db,$cipher))->read($id,$s);
                    $reconciliation['shipmentDetails']=$shipments;
                    $phoneBlocked=0;
                    foreach($shipments as $shipment)if($shipment['reasons']===['missingPhone'])$phoneBlocked+=$shipment['count'];
                    if($phoneBlocked>0&&$phoneBlocked===$reconciliation['total']){
                        $reconciliation['sourceAction']='missingPhone';
                    }
                }
                $items[]=['companyId'=>$id,'companyName'=>$company['name'],'channel'=>$market['name'],'storeName'=>$market['storeName']??'','active'=>$active,'status'=>$status,'message'=>$message,'lastSuccessAt'=>$last,'coverageFrom'=>in_array($key,['koctas','n11','pazarama','idefix','hepsiburada','pttavm','trendyol'],true)?($s['startDate']??null):null,'nextRunAt'=>($j['state']??null)==='pending'?gmdate(DATE_ATOM,(int)$j['next_run']):null,'queueState'=>$j['state']??null,'attempts'=>(int)($j['attempts']??0),'salesPublished'=>$salesPublished,'reconciliation'=>$reconciliation,
                    'catalogEmpty'=>in_array($key,['koctas','pazarama'],true)
                        && ($catalog['state']??null)==='complete' && (int)$catalog['items_done']===0,
                    'catalogRead'=>array_intersect_key($catalogJobs[$key]??[],array_flip(['last_success','error','attempts'])),
                    'transfers'=>$transfers,
                    'updateOperations'=>$operations[$key]??[],
                    'writeApprovalPending'=>$active&&$connected&&$key==='idefix'&&!MarketplaceProviderWrites::idefixApproved($this->db,$id),
                    'updateResult'=>$latestUpdates[$key]??null,'updatesEnabled'=>$updatesEnabled&&($key!=='pazarama'||MarketplaceStockJob::pazaramaEnabled($this->db,$pilot,$id)),'services'=>$services,'salesTurnoverCents'=>!empty($period['available'])?$period['salesTurnoverCents']:null];
            }
            array_push($items,...(new DirectMarketplaceHealth($this->db))->cards($id,$company['name'],$updatesEnabled,$latestUpdates,$operations));
        }
        if($selectedCompany!==null&&IntegrationImportSchema::tableAvailable($this->db,'inventory_listings','observed_at')){
            $koctas=(new IntegrationImportCatalogSummary($this->db))->sources($selectedCompany,['koctas'],time())['koctas']??[];
            $externalOwner=null;
            foreach($items as &$item){
                $item['writeAvailability']=$this->catalogWriteAvailability($selectedCompany,$item,$koctas);
                $catalog=$item['catalogRead']??[];
                if(!empty($item['direct'])){
                    $service=$item['services']['catalog']??[];
                    $catalog=['last_success'=>$service['lastSuccessAt']??null,
                        'error'=>($service['status']??null)==='ready'?null:($service['status']??'unverified')];
                }
                if($item['active']&&$item['channel']!=='Shopify'&&empty($catalog['error'])
                    &&(SyncFreshness::age($catalog['last_success']??null,time())??PHP_INT_MAX)<1800)
                    $item['marketplaceReadAt']=$catalog['last_success'];
                if(!$item['updatesEnabled']&&($externalOwner??=CustomerPermissions::usesEntegra($this->db,$selectedCompany,$item['companyName'])))
                    $item['externalStockOwner']='Entegra';
            }
            unset($item);
        }
        if(!$readOnly&&$selectedCompany!==null&&IntegrationImportSchema::tableAvailable($this->db,'application_preferences','preference_key')){
            $items=(new ConnectionHealthGrace($this->db))->observe($selectedCompany,$items,time());
        }
        $pendingListings=null;
        if(!$observeOnly&&$selectedCompany!==null){
            foreach($items as &$item){
                if(($item['provider']??null)==='amazontr'&&!empty($item['configured']))
                    $item['shippingReportStatus']=$this->amazonShippingStatus($selectedCompany);
            }
            unset($item);
        }
        if (!$observeOnly&&$selectedCompany!==null&&IntegrationImportSchema::tableAvailable($this->db,'inventory_change_events','event_key')) {
            if((new UpcomingPayoutStore($this->db))->fiesta()===$selectedCompany
                &&!FiestaParasutCards::protectedStock($this->db,$selectedCompany)){
                $count=$this->db->one("SELECT COUNT(*) AS total FROM inventory_change_events WHERE company_id=? AND state='listing_stock'",[$selectedCompany]);
                $pendingListings=(int)$count['total'];
            }
            $changes=new MarketplaceCatalogChanges($this->db);
            foreach ($items as &$item) $item['catalogChanges']=$changes->feed((int)$item['companyId'],$item['channel']);
            unset($item);
        }
        return ['items'=>$items,'page'=>$page,'hasMore'=>$hasMore,'checkedAt'=>gmdate(DATE_ATOM),...($selectedCompany===null?[]:['company'=>['id'=>$selectedCompany,'name'=>$companies[0]['name'],'pendingListings'=>$pendingListings]])];
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

/** Fetch one page outside the DB transaction and commit it with its checkpoint. */
final class DirectMarketplaceSyncAdapter implements ScheduledReadAdapter
{
    private const WEEK=604800;
    private const RECONCILIATION_CHECKPOINT_LIMIT=4*1024*1024;
    private int $delay=900;

    public function __construct(
        private Database $db,private DirectMarketplaceStore $store,private string $provider,
        private string $type,private ?DirectMarketplaceReadClient $client=null
    ){}

    public static function stateKey(int $company,string $provider,string $type): string
    {
        return 'direct_sync:'.$company.':'.$provider.':'.$type;
    }

    public function nextDelay(): int{return $this->delay;}

    public function syncReadOnly(int $companyId,int $deadline): void
    {
        $this->delay=900;
        if(in_array($this->type,['stock','workspaceCatalog'],true)&&FiestaParasutCards::protectedStock($this->db,$companyId))return;
        if($this->type==='stock'&&!DirectMarketplaceTransfers::readsCatalog($this->provider))return;
        $record=$this->store->read($companyId,$this->provider);
        $config=$record['fields']??[];
        if(!isset($config[DirectMarketplaceConnections::definition($this->provider)['fields'][0][0]])
            ||($this->provider==='ciceksepeti'&&($config['environment']??null)!=='production'))throw new SyncFailure(403);
        if(in_array($this->type,['orders','reconciliation'],true)&&!RecentOrderSchema::available($this->db))throw new SyncFailure(503);
        $key=self::stateKey($companyId,$this->provider,$this->type);
        $before=$this->db->one('SELECT preference_value,version FROM application_preferences WHERE preference_key=?',[$key]);
        $state=$before?json_decode($before['preference_value'],true,64,JSON_THROW_ON_ERROR):[];
        if(($state['connectionVersion']??null)!==$record['version'])$state=['connectionVersion'=>$record['version']];
        if($this->type==='reconciliation'&&isset($state['referenceStartedAt'])
            &&time()-$state['referenceStartedAt']>DirectOrderReconciliation::INTERVAL){
            unset($state['rechecking'],$state['referenceStartedAt'],$state['referenceDraft'],$state['from'],$state['through'],
                $state['page'],$state['cursor'],$state['fingerprint']);
        }
        if($this->type==='finance'&&isset($state['financeStartedAt'])&&time()-$state['financeStartedAt']>21600){
            unset($state['financeStartedAt'],$state['draft'],$state['from'],$state['through'],$state['page'],$state['cursor'],$state['fingerprint']);
        }
        $client=$this->client??new DirectMarketplaceReadClient();
        if($this->type==='workspaceCatalog'){
            if($this->provider!=='shopify'||!empty($config['hidden'])||!empty($config['removed'])
                ||!CustomerSetupSelection::hasLive($this->db,$companyId,'fileCenter'))return;
            if(isset($state['catalogStartedAt'])&&time()-$state['catalogStartedAt']>86400){
                unset($state['cursor'],$state['page'],$state['catalogStartedAt'],$state['catalogDraftKeys']);
            }
            try{
                $state=$client->shopify($config,$deadline)->scanProducts($state);
            }catch(SyncFailure $failure){
                if(!in_array($failure->httpStatus,[400,409,410,422],true))throw $failure;
                $this->restartPage($companyId,$key,$before,$state,$failure->retryAfter);
            }
            $this->delay=isset($state['page'])?60:900;
            $this->commit($companyId,$key,$before,$state,[]);
            return;
        }
        if(in_array($this->type,['amazonReturns','amazonFbaReturns'],true)){
            $fba=$this->type==='amazonFbaReturns';
            $state=(new AmazonReturnReport($client))->step($config,$state,$deadline,$fba);
            $fiesta=(new UpcomingPayoutStore($this->db))->fiesta()===$companyId;
            $this->delay=match(true){
                isset($state['returnScan'])=>$fiesta?60:90,
                ($state['returnReportStatus']??null)==='fatal'=>3600,
                $fba&&$fiesta&&($state['returnReportStatus']??null)==='cancelled'=>21600,
                $fba=>86400,
                default=>$fiesta?900:3600,
            };
            $this->commit($companyId,$key,$before,$state,[]);
            return;
        }
        if($this->type==='amazonPayments'){
            $state=(new AmazonPayoutRead($client))->step($config,$state,$deadline);
            $this->delay=isset($state['payoutScan'])?60:21600;
            $this->commit($companyId,$key,$before,$state,[]);
            return;
        }
        if($this->provider==='shopify' && $this->type==='orders' && !isset($state['salesFrom'])){
            $date=$this->db->mysql()?"JSON_UNQUOTE(JSON_EXTRACT(payload,'$.createdAt'))":"JSON_EXTRACT(payload,'$.createdAt')";
            $oldest=$this->db->one("SELECT MIN($date) AS first_date FROM recent_orders WHERE company_id=? AND provider='shopify'",[$companyId]);
            $from=min(time()-180-self::WEEK,strtotime($oldest['first_date']??'')?:time());
            $state=['connectionVersion'=>$record['version'],'salesFrom'=>$from,'lastThrough'=>$from+300];
        }
        try{
            $this->syncPage($companyId,$deadline,$client,$config,$key,$before,$state);
        }catch(SyncFailure $failure){
            // Preserve the exact time range. A timeout, throttling or an access denial must
            // never invalidate a usable continuation or bypass the normal retry policy.
            if($this->provider!=='amazontr'||!isset($state['cursor'])||($state['page']??0)<1
                ||!in_array($failure->httpStatus,[400,410],true))throw $failure;
            $this->restartPage($companyId,$key,$before,$state,$failure->retryAfter);
        }
    }

    private function syncPage(int $companyId,int $deadline,DirectMarketplaceReadClient $client,array $config,
        string $key,?array $before,array $state):void
    {
        unset($state['pageRecovery']);
        $page=(int)($state['page']??0);
        $cursor=$state['cursor']??null;
        if($this->type==='orders'){
            $through=time()-180;
            $from=$through-self::WEEK;
            if(isset($state['lastThrough'])){
                $last=(int)$state['lastThrough']-300;
                // Replay late updates within the reconciliation window without skipping a backlog.
                $from=in_array($this->provider,['ciceksepeti','teknosa','mediamarkt','shopify'],true)?min($from,$last):$last;
            }
            $start=(int)($state['from']??$from);$end=(int)($state['through']??min($through,$start+self::WEEK));
            $amazonDelivery=$this->provider==='amazontr'&&AmazonOrderDelivery::enabled($this->db,$companyId);
            $requestContact=$amazonDelivery&&($page===0||($state['amazonDeliveryContact']??false));
            try{
                $raw=$client->orders($this->provider,$config,$start,$end,$page,$cursor,$deadline,amazonDelivery:$requestContact);
            }catch(SyncFailure $failure){
                if(!$requestContact||$page!==0||!in_array($failure->httpStatus,[401,403],true))throw $failure;
                $raw=$client->orders($this->provider,$config,$start,$end,$page,$cursor,$deadline);
                $requestContact=false;
            }
            if($amazonDelivery)$state['amazonDeliveryContact']=$requestContact;
            $batch=DirectMarketplacePages::orders($this->provider,$raw,$page,$amazonDelivery);
            if($requestContact){
                $contacts=$batch['deliveries']??[];
                if($page===0){
                    $job=$state['shippingReport']??[];
                    if(isset($job['cursor'])&&($job['started']??0)>time()-3600)$state['amazonDeliveryCursor']=(int)$job['cursor'];
                    $state['amazonDeliveryCursor']??=0;
                    $contacts+=AmazonOrderDelivery::retryCandidates($this->db,$companyId,$contacts,$state['amazonDeliveryCursor']);
                    if(!$contacts&&$deadline>time()+5&&($state['labelCheckAfter']??0)<=time()){
                        $state['labelCursor']??=0;
                        try{
                            $labels=new AmazonOrderDelivery($this->db,new DeliveryCipher(dirname(__DIR__).'/storage/backup.key'));
                            $contacts=$labels->labelCandidate($companyId,[],$state['labelCursor']);
                        }catch(\Throwable){
                            error_log('Amazon shipment label review deferred.');
                        }
                        $state['labelCheckAfter']=time()+900;
                    }
                }
                $state['amazonDeliveryCursor']??=0;
                $batch['deliveries']=AmazonOrderDelivery::completePage($contacts,$client,$config,$deadline,$state['amazonDeliveryCursor']);
                if($page===0){
                    (new AmazonShippingReport($client))->fill($batch['deliveries'],$config,$state,$deadline);
                }
            }
            $next=$batch['next'];
            $state['from']=$start;$state['through']=$end;
        }elseif($this->type==='reconciliation'){
            // Alternate outstanding ranges with the current window so neither blocks the other.
            if(!isset($state['referenceStartedAt'])&&!empty($state['retryRange'])&&!empty($state['openRanges'])){
                $issue=reset($state['openRanges']);
                $state['from']=strtotime($issue['from']);
                $state['through']=strtotime($issue['through']);
                $state['rechecking']=true;
            }
            $state['referenceStartedAt']??=time();
            $state['through']??=time()-900;
            $state['from']??=$state['through']-DirectOrderReconciliation::WINDOW;
            $raw=$client->orders($this->provider,$config,$state['from'],$state['through'],$page,$cursor,$deadline,byCreation:true);
            $batch=DirectMarketplacePages::orders($this->provider,$raw,$page);
            $next=$batch['next'];
            $state['referenceDraft']??=[];
            $covered=array_filter($batch['items'],static function(array $order)use($state):bool{
                $created=strtotime($order['createdAt']);
                return $created>=$state['from']&&$created<=$state['through'];
            });
            DirectOrderReconciliation::append($state['referenceDraft'],$covered);
            if($next===null){
                $state['referenceRange']=[$state['from'],$state['through']];
                // Align the first complete creation scan to the Istanbul day boundary.
                $clock=new \DateTimeImmutable('now',new \DateTimeZone('Europe/Istanbul'));
                $nextDay=$clock->setTime(0,16);
                if($nextDay<=$clock)$nextDay=$nextDay->modify('+1 day');
                $this->delay=min(DirectOrderReconciliation::INTERVAL,max(60,$nextDay->getTimestamp()-time()));
            }
        }elseif($this->type==='stock'){
            $state['catalogStartedAt']??=time();
            $catalog=$client->catalog($this->provider,$config,$page,$cursor,$deadline);
            try{
                $batch=DirectMarketplacePages::catalog($this->provider,$catalog,$page);
            }catch(SyncFailure $failure){
                if($failure->httpStatus!==422)throw $failure;
                $this->restartPage($companyId,$key,$before,$state);
            }
            if(!$this->catalogPageValid($state,$batch,$page))$this->restartPage($companyId,$key,$before,$state);
            if($this->provider==='amazontr'&&$batch['reportedOfferCount']>DirectMarketplacePages::AMAZON_LISTINGS_LIMIT
                &&count($state['catalogDraftKeys'])===DirectMarketplacePages::AMAZON_LISTINGS_LIMIT){
                // Keep the final accessible page, but do not request beyond Amazon's query limit.
                $this->restartPage($companyId,$key,$before,$state,limitedItems:$batch['items']);
            }
            if(in_array($this->provider,['mediamarkt','teknosa'],true)){
                MiraklActiveOffers::recordPage($state,$catalog,$batch,$page,trim((string)$config['shopId']));
            }
            if($this->provider==='amazontr'&&(new UpcomingPayoutStore($this->db))->fiesta()===$companyId){
                // Only a complete pass from page zero can prove that every SKU is merchant fulfilled.
                if($page===0)$state['merchantDraft']=$batch['expectedOfferCount']>0;
                foreach($batch['items'] as $offer){
                    if(($offer['stockWriteEligible']??false)!==true)$state['merchantDraft']=false;
                }
                if(empty($state['merchantDraft']))unset($state['merchantOnlyAt']);
                if(!$batch['next']){
                    unset($state['merchantOnlyAt']);
                    if(!empty($state['merchantDraft'])&&$client->amazonWarehouseEmpty($config,$deadline))
                        $state['merchantOnlyAt']=time();
                    unset($state['merchantDraft']);
                }
            }
            $state['totalPages']=$batch['totalPages'];
            $next=$batch['next']?($batch['cursor']??($page+1)):null;
            foreach($batch['pending']??[] as $pending)$state['catalogPendingDraft'][]=$pending;
            if($next===null){
                $state['catalogPassStartedAt']=$state['catalogStartedAt'];
                // A complete feed is necessary but is not always proof of absence.
                $state['catalogFullCoverage']=$batch['expectedOfferCount']!==null;
                if($state['catalogFullCoverage']){
                    $state['catalogLastVerifiedStart']=$state['catalogStartedAt'];
                    if($this->provider==='ciceksepeti')$state['catalogPending']=$state['catalogPendingDraft']??[];
                }
                unset($state['catalogStartedAt'],$state['catalogExpectedOffers'],$state['catalogDraftKeys'],$state['catalogPendingDraft']);
            }
        }else{
            $state['through']??=$this->provider==='amazontr'?time()-180:time();
            $state['from']??=$state['through']-($this->type==='finance'?90:28)*86400;
            $raw=$client->service($this->provider,$this->type,$config,$state['from'],$state['through'],$page,$cursor,$deadline);
            $batch=$this->type==='finance'?DirectMarketplaceFinance::page($this->provider,$raw,$config)
                :DirectMarketplaceServicePage::parse($this->provider,$this->type,$raw,$page);
            $next=$batch['next'];
            if($this->type==='requests'){
                if($this->provider==='shopify'){
                    $state['draftDetails']=($page===0||($state['draftDetails']??false))&&($raw['returnDetails']??false);
                }
                $state['draft']=array_replace($state['draft']??[],array_column($batch['items'],null,'id'));
                if(count($state['draft'])>10000)throw new SyncFailure(422);
                if($next===null){
                    $state['requests']=['items'=>array_values($state['draft']),'from'=>gmdate('c',$state['from']),'through'=>gmdate('c',$state['through'])];
                    if($this->provider==='shopify'){
                        $state['requests']['returnDetails']=$state['draftDetails'];
                        unset($state['draftDetails']);
                    }
                    unset($state['draft']);
                    if($this->provider==='amazontr'){
                        $this->delay=(new UpcomingPayoutStore($this->db))->fiesta()===$companyId?600:3600;
                    }
                }
            }
            if($this->type==='finance'){
                if($this->provider==='amazontr'){
                    try{
                        AmazonRefundLedger::capture($state,$raw,$page,$next===null);
                    }catch(\Throwable $error){
                        unset($state['refundDraft']);
                        $state['refundUnverified']=true;
                        error_log('Amazon refund page could not be verified');
                    }
                }
                $state['financeStartedAt']??=time();
                $entries=array_column($batch['items'],null,'key');
                if(array_intersect_key($state['draft']??[],$entries))throw new SyncFailure(422);
                $state['draft']=($state['draft']??[])+$entries;
                if(count($state['draft'])>10000)throw new SyncFailure(422);
                if($next===null){
                    $state['finance']=['items'=>array_values($state['draft'])];
                    unset($state['draft'],$state['financeStartedAt']);
                    $this->delay=3600;
                }
            }
        }
        if($next!==null){
            $fingerprint=hash('sha256',json_encode($batch['pageKeys']??array_map(static fn($item)=>$item['id']??[
                $item['externalId'],array_column($item['products'],'lineId'),
            ],$batch['items']),JSON_THROW_ON_ERROR));
            if($page>=10000||($cursor!==null&&$cursor===$next)||($page>0&&hash_equals($state['fingerprint']??'',$fingerprint))){
                if($this->provider==='amazontr'||$this->type==='stock')$this->restartPage($companyId,$key,$before,$state);
                throw new SyncFailure(422);
            }
            $state['fingerprint']=$fingerprint;
            $state['page']=$page+1;$state['cursor']=is_string($next)?$next:null;
            $this->delay=match($this->provider.':'.$this->type){
                'amazontr:orders','amazontr:requests'=>185,
                'mediamarkt:requests'=>300,
                default=>60,
            };
        }else{
            if(isset($state['through']))$state['lastThrough']=$state['through'];
            unset($state['page'],$state['totalPages'],$state['cursor'],$state['from'],$state['through'],$state['fingerprint'],$state['amazonDeliveryContact']);
            $state['lastCompletedAt']=gmdate('c');
            $state['watermark']=$state['lastCompletedAt'];
        }
        $this->commit($companyId,$key,$before,$state,$batch['items'],$batch['deliveries']??[]);
    }

    /** Count distinct seller records across all pages, including pending submissions. */
    private function catalogPageValid(array &$state,array $batch,int $page):bool
    {
        $total=$batch['reportedOfferCount'];
        if($total===null)return $this->provider==='shopify';
        if($page===0){
            $state['catalogExpectedOffers']=$total;
            $state['catalogDraftKeys']=[];
            unset($state['catalogPendingDraft'],$state['catalogSeenOffers']);
        }
        // Old checkpoints counted rows without recording distinct identities.
        if(($state['catalogExpectedOffers']??null)!==$total||!isset($state['catalogDraftKeys']))return false;
        $keys=$batch['pageKeys']??array_column($batch['items'],'id');
        foreach($keys as $identity){
            $hash=hash('sha256',json_encode($identity,JSON_THROW_ON_ERROR));
            if(isset($state['catalogDraftKeys'][$hash]))return false;
            $state['catalogDraftKeys'][$hash]=true;
        }
        $seen=count($state['catalogDraftKeys']);
        if($this->provider==='amazontr'&&$total>DirectMarketplacePages::AMAZON_LISTINGS_LIMIT){
            if($seen>=DirectMarketplacePages::AMAZON_LISTINGS_LIMIT)return $seen===DirectMarketplacePages::AMAZON_LISTINGS_LIMIT;
        }
        return $batch['next']?($keys!==[]&&$seen<$total):$seen===$total;
    }

    /** Commit a fenced retry checkpoint without publishing a result or advancing the watermark. */
    private function restartPage(int $company,string $key,?array $before,array $state,int $retryAfter=0,array $limitedItems=[]):never
    {
        $state['page']=0;
        $state['pageRecovery']=$this->type==='stock'?'incompleteCatalog':'invalidCursor';
        if($this->provider==='amazontr'&&($state['catalogExpectedOffers']??0)>DirectMarketplacePages::AMAZON_LISTINGS_LIMIT){
            // A larger feed cannot be fixed by increasing the polling frequency.
            $retryAfter=max(900,$retryAfter);
            if($limitedItems)$state['pageRecovery']='catalogLimit';
        }
        unset($state['cursor'],$state['fingerprint'],$state['totalPages'],$state['amazonDeliveryContact'],
            $state['draft'],$state['referenceDraft'],$state['referenceStartedAt'],$state['referenceRange'],
            $state['financeStartedAt'],$state['catalogStartedAt'],$state['catalogExpectedOffers'],
            $state['catalogSeenOffers'],$state['catalogDraftKeys'],$state['catalogPendingDraft'],$state['catalogActiveDraft']);
        if($this->type==='stock'){
            $state['catalogFullCoverage']=false;
            unset($state['catalogActiveCoverage'],$state['merchantOnlyAt'],$state['merchantDraft']);
        }
        $this->commit($company,$key,$before,$state,$limitedItems);
        $delay=$this->provider==='amazontr'&&in_array($this->type,['orders','requests'],true)?185:60;
        throw new SyncFailure(502,max($delay,$retryAfter));
    }

    private function commit(int $company,string $key,?array $before,array $state,array $items,array $deliveries=[]): void
    {
        TransactionRetry::run($this->db,function()use($company,$key,$before,$state,$items,$deliveries){
            if(!$this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]))throw new SyncFailure(404);
            $actual=$this->store->read($company,$this->provider);
            $checkpoint=$this->db->one('SELECT version FROM application_preferences WHERE preference_key=?',[$key]);
            if(($actual['version']??null)!==$state['connectionVersion']||($checkpoint['version']??null)!==($before['version']??null))throw new SyncFailure(409);
            if(!CustomerSetupSelection::jobEnabled($this->db,$company,DirectMarketplaceTransfers::allJobs($this->provider)[$this->type]))throw new SyncFailure(403);
            if($this->type==='stock'){
                $catalog=new InventoryCatalog($this->db);
                $label=DirectMarketplaceTransfers::LABELS[$this->provider];
                foreach($items as $item){
                    // MediaMarkt product publication is independent from the seller's active offer.
                    // A known offer stays linked after closing so stock can still be reconciled.
                    if(in_array($this->provider,['teknosa','mediamarkt'],true)&&($item['saleActive']??null)!==true
                        &&!$this->db->one('SELECT 1 FROM inventory_listings WHERE company_id=? AND provider=? AND listing_key=?',
                            [$company,$label,hash('sha256',$item['id'])]))continue;
                    $catalog->observe($company,$label,$item);
                }
                (new MarketplaceCatalogChanges($this->db))->directPass($company,$label,$before,$state);
                if(!isset($state['page']))$this->db->run('UPDATE inventory_catalog_jobs SET last_success=?,error=NULL WHERE company_id=? AND provider=?',[
                    $state['lastCompletedAt'],$company,$this->provider,
                ]);
            }elseif($this->type==='orders'){
                $deliveryStore=$deliveries?new AmazonOrderDelivery($this->db,new DeliveryCipher(dirname(__DIR__).'/storage/backup.key')):null;
                foreach($items as $order){
                    $this->saveOrder($company,$order,$state['connectionVersion']);
                    if(isset($deliveries[$order['externalId']]))$deliveryStore->store($company,$order,$deliveries[$order['externalId']]);
                }
                foreach($deliveries as $source)if(isset($source['retryId']))$deliveryStore->recover($company,$source);
                if(!isset($state['page'])&&isset($state['lastCompletedAt'])){
                    (new DirectMarketplaceTransfers($this->db,$this->store))->resumeCatalog($company,$this->provider);
                }
                if(!isset($state['page'])&&in_array($this->provider,DirectOrderReconciliation::PROFILES,true)){
                    (new SyncQueue($this->db))->enqueue($company,DirectMarketplaceTransfers::serviceJobs($this->provider)['reconciliation']);
                }
            }elseif($this->type==='reconciliation'&&isset($state['referenceRange'])){
                [$from,$through]=$state['referenceRange'];
                $check=DirectOrderReconciliation::compare(
                    $this->db,$company,$this->provider,$state['referenceDraft'],$from,$through);
                DirectOrderReconciliation::record($state,$check);
                if($state['comparison']['total']>0){
                    $runs=min(3,1+(int)($state['comparisonRetryCount']??0));
                    $state['comparisonRetryCount']=$runs;
                    $this->delay=min(1800,300*(2**($runs-1)));
                }else{
                    unset($state['comparisonRetryCount']);
                }
                unset($state['referenceDraft'],$state['referenceRange'],$state['referenceStartedAt']);
            }elseif(in_array($this->type,['productQuestions','orderQuestions'],true)){
                $inbox=new InboxRepository($this->db);
                foreach($items as $thread)$inbox->save($company,$thread,$this->provider);
            }elseif(in_array($this->type,['requests','amazonReturns'],true)&&!isset($state['page'])&&!isset($state['returnScan'])
                &&isset($state['requests']['items'])){
                $oldState=$before?json_decode($before['preference_value'],true,64,JSON_THROW_ON_ERROR):[];
                if(($oldState['requests']['through']??null)!==($state['requests']['through']??null))
                    (new DirectMarketplaceOrderStock($this->db))->received($company,$this->provider,$state['requests']['items']);
            }
            $payload=json_encode($state,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
            if($this->type==='reconciliation'&&strlen($payload)>self::RECONCILIATION_CHECKPOINT_LIMIT)throw new SyncFailure(422);
            if($checkpoint)$this->db->run('UPDATE application_preferences SET preference_value=?,updated=?,version=version+1 WHERE preference_key=?',[$payload,time(),$key]);
            else $this->db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,?)',[$key,$payload,time()]);
        });
    }

    private function saveOrder(int $company,array $order,int $version): void
    {
        $row=$this->db->one('SELECT id,payload FROM recent_orders WHERE company_id=? AND provider=? AND external_id=?'.$this->db->lock(),[
            $company,$this->provider,$order['externalId'],
        ]);
        $previous=$row?json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR):[];
        if($this->provider==='amazontr'&&!isset($order['grossCents'])&&isset($previous['grossCents'])){
            $quantities=static function(array $lines):array{
                $byId=array_column($lines,'quantity','lineId');
                ksort($byId);
                return $byId;
            };
            if(isset($order['amazonRemainingCents'])||$quantities($order['products'])===$quantities($previous['products']??[]))
                $order['grossCents']=$previous['grossCents'];
        }
        if($this->provider==='ciceksepeti'){
            $estimates=($previous['flowerVersion']??null)===$version?($previous['flowerEstimates']??[]):[];
            foreach($order['products'] as $line)unset($estimates[$line['lineId']]);
            $order['flowerVersion']=$version;
            $order['flowerEstimates']=array_replace($estimates,$order['flowerEstimates']??[]);
            $lines=array_column($previous['products']??[],null,'lineId');
            foreach($order['products'] as $line){
                $id=$line['lineId'];
                $prior=$lines[$id]??[];
                if(!isset($line['flowerTotalCents'])&&isset($prior['flowerTotalCents'])
                    &&$prior['quantity']===$line['quantity']&&$prior['sku']===$line['sku']){
                    $line['flowerTotalCents']=$prior['flowerTotalCents'];
                }
                $lines[$id]=$line;
            }
            if(count($lines)>1000)throw new SyncFailure(422);
            $order['products']=array_values($lines);
            $order['grossCents']=DirectMarketplacePages::flowerTotal($order['products']);
            $order['directLineStates']=array_replace($previous['directLineStates']??[],$order['directLineStates']);
            $states=array_unique($order['directLineStates']);
            $order['state']=count($states)===1?reset($states):'MIXED';
        }
        $order=(new DirectMarketplaceOrderStock($this->db))->apply($company,$this->provider,$order,$previous);
        $payload=json_encode($order,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        if(($row['payload']??null)===$payload)return;
        if($row)$this->db->run('UPDATE recent_orders SET payload=?,updated=? WHERE id=?',[$payload,gmdate('c'),$row['id']]);
        else $this->db->run('INSERT INTO recent_orders(company_id,provider,external_id,payload,updated) VALUES(?,?,?,?,?)',[
            $company,$this->provider,$order['externalId'],$payload,gmdate('c'),
        ]);
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

/** Leased queue: recent orders first, bounded historical pages within the worker budget. GET only. */
final class PttavmSyncAdapter implements ScheduledReadAdapter,TransientRetryReadAdapter
{
    private const MAX_HISTORY_PAGES=8;
    private const HISTORY_INTERVAL=120;
    private const MIN_RECENT_SECONDS=9;
    private const MIN_HISTORY_SECONDS=15;
    private const NEXT_STORE_SECONDS=12;
    private const HISTORY_VALIDATION_DELAY=300;
    public function __construct(private Database $db,private IntegrationVault $vault,private DeliveryRepository $deliveries,private ?MarketplaceReadClient $reader=null,private ?\Closure $pause=null){}
    public function nextDelay(): int{return 60;}
    public function transientRetryDelay(): int{return 60;}
    public function syncReadOnly(int $companyId,int $deadline): void
    {
        $config=$this->vault->get($companyId,'pttavm');if(!$config||empty($config['enabled']))throw new SyncFailure(403);
        $store=new PttavmOrderStore($this->db,$this->vault,$this->deliveries);
        $row=$store->state($companyId);$state=$row?json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR):[];
        if (($state['nextRequestAt'] ?? 0) > time()) throw new ProviderRequestDeferred((int)$state['nextRequestAt']);
        $zone=new \DateTimeZone('Europe/Istanbul');$now=new \DateTimeImmutable('now',$zone);
        $recentFrom=$now->modify('-7 days');$reader=$this->reader??new MarketplaceReadClient();
        $inventory=new InventoryOrderIdentity($this->db);
        $catalogCode=fn(string $id)=>$inventory->catalogCode($companyId,$id);
        // Leave room for the eight-second connection timeout before attempting the first GET.
        if($deadline-time()<self::MIN_RECENT_SECONDS)throw new ProviderRequestDeferred(time()+1);
        $readingHistory=false;
        try{
            $data=$reader->orders('pttavm',$config,$recentFrom->format('Y-m-d H:i:s'),$now->format('Y-m-d H:i:s'),1,$deadline);
            $mapped=PttavmOrderMapper::batch($data['items'],$config['storeName']??null,$catalogCode);
            $state['recentOrders']=[...($state['recentOrders']??[]),'lastSuccessAt'=>gmdate('c'),'lastPageAt'=>gmdate('c'),'intervalSeconds'=>60];
            OrderReadCoverage::remember($state['recentOrders'],$recentFrom->getTimestamp(),$now->getTimestamp());
            $state['nextRequestAt']=time()+60;$state['checkedAt']=gmdate('c');$state['lastSuccessAt']=gmdate('c');
            $state['ordersPublished']=true;$state['sampleOnly']=false;$state['salesPublished']=false;
            // A recent window cannot clear an earlier failed history page, even the first one.
            if(isset($state['historyFailure'])){
                $state['phase']='error';$state['code']=$state['historyFailure']['code'];
            }else{
                $state['phase']=empty($state['startDate'])?'syncing':'ready';unset($state['code']);
            }
            $store->commit($companyId,$config,$row,$state,$mapped);
            if($deadline-time()<self::MIN_HISTORY_SECONDS)return;
            // One worker serves all PTT stores. Reserve time for their due order reads before optional work.
            $pending=$this->db->one("SELECT COUNT(*) AS n FROM jobs WHERE state='pending' AND next_run<=?
                AND provider='PTT AVM' AND company_id<>?",[$deadline-self::NEXT_STORE_SECONDS,$companyId]);
            $deadline-=self::NEXT_STORE_SECONDS*(int)$pending['n'];
            if($deadline-time()<self::MIN_HISTORY_SECONDS)return;
            // Detail failures must not delay live orders/cancellations or fail their successful sync.
            if($deadline-time()>18){
                try{(new PttavmPricingWorker($this->db,$this->vault,$reader))->run($companyId,$config,min(time()+12,$deadline-self::MIN_HISTORY_SECONDS));}
                catch(\Throwable $error){error_log('PTT tutar dökümü: '.get_class($error));}
            }
            if(($state['historyFailure']['revision']??null)===$config['revision']
                &&($state['recentOrders']['historyNextAt']??0)>time())return;
            if(self::historyStillCurrent($state,$config,$mapped))return;
            for($page=0;$page<self::MAX_HISTORY_PAGES;$page++){
                if($deadline-time()<self::MIN_HISTORY_SECONDS)return;
                if($page>0){if($this->pause)($this->pause)(1);else sleep(1);}
                if($deadline-time()<self::MIN_HISTORY_SECONDS)return;
                $readingHistory=true;
                if($this->historyPage($companyId,$config,$now,$reader,$store,$deadline,$catalogCode))return;
                $readingHistory=false;
            }
        }catch(\Throwable $error){
            // Preserve the last successful orders and cursor. The lease queue handles Retry-After.
            $row=$store->state($companyId);$state=$row?json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR):[];
            $state['phase']='error';$state['code']=$error instanceof SyncFailure?$error->httpStatus:0;$state['checkedAt']=gmdate('c');
            if($readingHistory){
                $state['historyFailure']=['code'=>$state['code'],'checkedAt'=>$state['checkedAt'],'revision'=>$config['revision']];
                $state['recentOrders']['historyBackoff']=true;
                unset($state['recentOrders']['historyNextAt']);
                // Retry malformed history separately. Authentication and provider limits stay with the queue.
                if($error instanceof SyncFailure&&$error->httpStatus===422){
                    $state['recentOrders']['historyNextAt']=time()+max(self::HISTORY_VALIDATION_DELAY,$error->retryAfter);
                }
            }
            $store->commit($companyId,$config,$row,$state,[]);throw $error;
        }
    }
    private static function historyStillCurrent(array $state,array $config,array $mapped): bool
    {
        if(isset($state['historyFailure'])||isset($state['scan'])||isset($state['reconciliationDraft'])||empty($config['revision'])
            ||($state['importCompletion']['revision']??null)!==$config['revision'])return false;
        $reference=$state['reconciliationReference']??[];
        $now=time();
        foreach([$state['historyLastSuccessAt']??null,$reference['capturedAt']??null] as $timestamp){
            $at=is_string($timestamp)?strtotime($timestamp):false;
            if($at===false||$at>$now||$now-$at>=self::HISTORY_INTERVAL)return false;
        }
        // A changed order or cancellation needs fresh reconciliation evidence immediately.
        $recent=[];
        ReconciliationReference::incremental($recent,array_column($mapped,'order'),array_column($mapped,'delivery'),true,true,true,'','');
        foreach(['orders','deliveries','shipments'] as $group){
            if(!is_array($reference[$group]??null))return false;
            foreach($recent['reconciliationReference'][$group] as $key=>$value){
                if(($reference[$group][$key]??null)!==$value)return false;
            }
        }
        return true;
    }
    private function historyPage(int $companyId,array $config,\DateTimeImmutable $now,MarketplaceReadClient $reader,PttavmOrderStore $store,int $deadline,callable $catalogCode): bool
    {
            $zone=$now->getTimezone();
            $row=$store->state($companyId);$state=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
            $scan=$state['scan']??null;
            if(!$scan||($scan['revision']??'')!==$config['revision'])$scan=['revision'=>$config['revision'],'from'=>$config['startDate']??$now->modify('first day of last month')->setTime(0,0)->format(DATE_ATOM),'end'=>$now->format(DATE_ATOM)];
            if(isset($scan['cursor'])&&!isset($state['reconciliationDraft']))unset($scan['cursor']);
            $cursor=new \DateTimeImmutable($scan['cursor']??$scan['from']);$end=min($cursor->modify('+30 days'),new \DateTimeImmutable($scan['end']));
            if($cursor>$end)throw new SyncFailure(422);
            $data=$reader->orders('pttavm',$config,$cursor->setTimezone($zone)->format('Y-m-d H:i:s'),$end->setTimezone($zone)->format('Y-m-d H:i:s'),1,$deadline);
            $mapped=PttavmOrderMapper::batch($data['items'],$config['storeName']??null,$catalogCode);
            ReconciliationReference::incremental($state,array_column($mapped,'order'),array_column($mapped,'delivery'),
                true,!isset($scan['cursor']),$end->getTimestamp()===strtotime($scan['end']),$scan['from'],$scan['end']);
            if($end->getTimestamp()===strtotime($scan['end'])){
                $state['startDate']=$scan['from'];$state['watermark']=$scan['end'];$state['phase']='ready';$state['historyLastSuccessAt']=gmdate('c');unset($state['scan']);
                unset($state['historyFailure'],$state['code'],$state['recentOrders']['historyBackoff'],$state['recentOrders']['historyNextAt']);
                IntegrationImportEvidence::completed($state,$config,true);
            }else{$scan['cursor']=$end->format(DATE_ATOM);$state['scan']=$scan;}
            $state['checkedAt']=gmdate('c');$store->commit($companyId,$config,$row,$state,$mapped);
            return !isset($state['scan']);
    }
}

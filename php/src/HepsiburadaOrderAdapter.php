<?php
declare(strict_types=1);
namespace Omnigo;

final class HepsiburadaOrderAdapter implements FixedCadenceReadAdapter
{
    public function __construct(private Database $db,private IntegrationVault $vault,private DeliveryRepository $deliveries,private ?HepsiburadaReadClient $reader=null){}
    public function nextDelay():int{return 60;}
    public function syncReadOnly(int $companyId,int $deadline):void
    {
        $config=$this->vault->get($companyId,'hepsiburada');
        if(!$config||empty($config['enabled']))throw new SyncFailure(403);
        if(empty($config['ordersEnabled'])){(new HepsiburadaProbeAdapter($this->db,$this->vault,$this->reader))->syncReadOnly($companyId,$deadline);return;}
        if(!RecentOrderSchema::available($this->db))throw new SyncFailure(503);
        $before=$this->db->one("SELECT id,payload,version FROM records WHERE company_id=? AND kind='sync_hepsiburada'",[$companyId]);
        $state=$before?json_decode($before['payload'],true,64,JSON_THROW_ON_ERROR):[];
        if(($state['nextRequestAt']??0)>time())throw new ProviderRequestDeferred((int)$state['nextRequestAt']);
        $reader=$this->reader??new HepsiburadaReadClient();$credentials=HepsiburadaCredentials::fromArray($config);$orders=[];$started=time();
        $labels=$this->deliveries->hepsiburadaShippingLabels($companyId,$credentials->merchantId,$state);
        // Persistent per-feed cursors: an interrupted initial import resumes instead of restarting.
        $feeds=HepsiburadaOrderDiscovery::FEEDS;$position=(int)($state['feedPosition']??0);$completed=[];$requests=0;
        $vizyona=CustomerPermissions::isVizyonaName((string)($this->db->one('SELECT name FROM companies WHERE id=?',[$companyId])['name']??''));
        $fromStart=empty(array_filter($state['offsets']??[]));
        $cancelled=[];$other=[];
        while(count($completed)<count($feeds)&&$requests<20){
            if(time()>=$deadline-12)break;
            $feed=$feeds[$position];
            $position=($position+1)%count($feeds);$state['feedPosition']=$position;
            if(isset($completed[$feed]))continue;
            $offset=(int)($state['offsets'][$feed]??0);
            $listStarted=time();
            $page=$reader->page($credentials,$feed,$offset,$deadline);
            $state=HepsiburadaOrderDiscovery::remember($state,$feed,$offset,$page,$credentials->merchantId);
            if($vizyona){
                foreach(HepsiburadaOrderDiscovery::numbers($page['items'],$credentials->merchantId) as $id){
                    if($feed==='cancelled')$cancelled[$id]=true;
                    else $other[$id]=true;
                }
            }
            if(in_array($feed,['packages','shipped'],true))$labels->rememberFeed($page['items'],$feed==='packages');
            HepsiburadaReconciliationSource::discover($state,$feed,$offset,$page,$credentials->merchantId);
            if($offset===0)$state['orderReadFeedStarted'][$feed]=$listStarted;
            if(!$page['hasMore']&&isset($state['orderReadFeedStarted'][$feed])){
                $state['orderReadFeedCoverage'][$feed]=$state['orderReadFeedStarted'][$feed];
            }
            $requests++;if(!$page['hasMore'])$completed[$feed]=true;
        }
        // A worker with insufficient time for its first GET must leave the read cursor and cadence intact.
        if($requests===0)throw new ProviderRequestDeferred(time()+1);
        // New discoveries go first; at most five isolated IDs share this worker budget.
        $retries=0;
        $isolated=(new OrderImportQueue($this->db))->pending($companyId,'hepsiburada');
        foreach($isolated as $retry){
            if($retries>=5)break;
            if($retry['nextAttemptAt']<=time()){$state['pendingOrders'][$retry['externalId']]=true;$retries++;}
        }
        HepsiburadaPackageShipping::schedule($this->db,$companyId,$state);
        $this->scheduleMissingShipmentChecks($state);
        $eligible=[];
        if($vizyona&&($cancelled||!empty($state['cancelledDetailRetries']))){
            // A cancellation feed is only a hint. Never infer a sale, a refund or a shipment from it.
            foreach($isolated as $retry)$other[$retry['externalId']]=true;
            foreach($state['reconciliationCheck']['items']??[] as $item)$other[$item['reference']??'']=true;
            foreach([$state['fulfillmentClaims']??[],$state['financial']['refunds']??[]] as $claims){
                foreach($claims as $claim)$other[$claim['orderNumber']??'']=true;
            }
            $other+=$state['financial']['scan']['orders']??[];
            $full=$fromStart&&count($completed)===count($feeds);
            if($full)$eligible=array_diff_key($cancelled,$other);
            foreach($state['cancelledDetailRetries']??[] as $id=>$retryAt){
                if(isset($other[$id])||isset($state['reconciliationSource']['orders'][ReconciliationReference::key((string)$id)])){
                    $state['pendingOrders'][$id]=true;
                    unset($state['cancelledDetailRetries'][$id]);
                    continue;
                }
                // Repeated discovery also enqueues reconciliation. Only one queue owns a deferred detail.
                unset($state['reconciliationSource']['pending'][$id]);
                if($full&&$retryAt<=time()){
                    $eligible[$id]=true;
                    $state['pendingOrders'][$id]=true;
                }else unset($state['pendingOrders'][$id]);
            }
        }
        $attempts=0;$pauseUntil=0;
        foreach(array_keys($state['pendingOrders']??[]) as $number){
            if($attempts>=20||time()>=$deadline-8)break;
            $attempts++;
            $number=(string)$number;
            try{
                $detail=$reader->order($credentials,$number,$deadline);
            }catch(SyncFailure $failure){
                if($failure->httpStatus!==404||!isset($eligible[$number])
                    ||$this->hasOrderEvidence($companyId,$number,$state))throw $failure;
                $state['cancelledDetailRetries'][$number]=time()+max(3600,$failure->retryAfter);
                unset($state['pendingOrders'][$number],$state['reconciliationSource']['pending'][$number]);
                if($failure->retryAfter>0){
                    // Respect a reset header even on 404 without losing already verified orders.
                    $pauseUntil=time()+$failure->retryAfter;
                    break;
                }
                continue;
            }
            if($vizyona&&(string)($detail['orderNumber']??'')!==$number)throw new SyncFailure(422);
            $mapped=HepsiburadaClaimProjection::apply(HepsiburadaPackageShipping::map($detail,$reader,$credentials,$deadline,$state,$labels),$state['fulfillmentClaims']??[]);
            $orders[]=$mapped;HepsiburadaReconciliationSource::capture($state,$mapped);
            unset($state['pendingOrders'][$number],$state['cancelledDetailRetries'][$number]);
        }
        // Existing IDs only seed discovery. Expected amounts always come from a fresh API detail.
        if(empty($state['reconciliationSource']['seeded'])){
            foreach($this->db->all("SELECT external_id FROM recent_orders WHERE company_id=? AND provider='hepsiburada'",[$companyId]) as $row){
                if(!isset($state['reconciliationSource']['orders'][ReconciliationReference::key($row['external_id'])]))$state['reconciliationSource']['pending'][$row['external_id']]=true;
            }
            $state['reconciliationSource']['seeded']=true;
        }
        if(!$pauseUntil)HepsiburadaReconciliationSource::backfill($state,$reader,$credentials,$deadline,max(0,20-$attempts));
        $labels->save($state);
        unset($state['failure'],$state['preview']);
        $complete=count($state['feedCompletedAt']??[])===count(HepsiburadaOrderDiscovery::FEEDS)&&empty($state['pendingOrders']);
        $state['phase']=$complete?'live':'syncing';$state['ordersPublished']=true;$state['sampleOnly']=false;
        $state['salesPublished']??=false;$state['refundsVerified']??=false;
        $state['checkedAt']=gmdate('c');$state['nextRequestAt']=max($started+60,$pauseUntil);
        if($orders)$state['deliveryLastPageAt']=gmdate('c');
        if($complete){$state['lastSuccessAt']=min($state['feedCompletedAt']);$state['watermark']=$state['lastSuccessAt'];}
        $state['recentOrders']=['lastSuccessAt'=>$state['lastSuccessAt']??null,...($complete?[]:['scan'=>true])];
        if($complete&&count($state['orderReadFeedCoverage']??[])===count($feeds)){
            $through=min($state['orderReadFeedCoverage']);
            $from=max($state['orderReadFeedCoverage'])-3600;
            OrderReadCoverage::remember($state,$from,$through);
        }
        IntegrationImportEvidence::completed($state,$config,$complete);
        (new HepsiburadaOrderStore($this->db,$this->vault,$this->deliveries))->commit($companyId,$config,$before,$state,$orders);
    }

    private function hasOrderEvidence(int $company,string $number,array $state):bool
    {
        if(isset($state['reconciliationSource']['orders'][ReconciliationReference::key($number)]))return true;
        if($this->db->one("SELECT 1 FROM recent_orders WHERE company_id=? AND provider IN ('hepsiburada','hepsiburada_sales') AND external_id=? LIMIT 1",[$company,$number]))return true;
        if($this->db->one("SELECT 1 FROM delivery_orders WHERE company_id=? AND provider='Hepsiburada' AND (external_id=? OR external_id LIKE ?) LIMIT 1",[$company,$number,$number.':%']))return true;
        $id=$this->db->mysql()?"JSON_UNQUOTE(JSON_EXTRACT(payload,'$.externalId'))":"json_extract(payload,'$.externalId')";
        return $this->db->one("SELECT 1 FROM records WHERE company_id=? AND kind='order_hepsiburada' AND $id=? LIMIT 1",[$company,$number])!==null;
    }

    private function scheduleMissingShipmentChecks(array &$state):void
    {
        $need=[];
        foreach($state['reconciliationCheck']['items']??[] as $item){
            $order=(string)($item['reference']??'');
            if(($item['type']??null)==='missing'&&($item['area']??null)==='shipments'&&preg_match('/^\d{1,30}$/D',$order))
                $need[$order]=true;
        }
        $last=array_intersect_key($state['shipmentRecheckAt']??[],$need);
        $queued=0;$now=time();
        foreach($need as $order=>$_){
            if($queued>=2||count($state['pendingOrders']??[])>=20)break;
            if(isset($state['pendingOrders'][$order])||$now-($last[$order]??0)<300)continue;
            $state['pendingOrders'][$order]=true;
            $last[$order]=$now;
            $queued++;
        }
        $state['shipmentRecheckAt']=$last;
    }
}

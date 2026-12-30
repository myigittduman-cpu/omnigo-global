<?php
declare(strict_types=1);
namespace Omnigo;

/** Use the existing outboxes, advancing a card only after the current marketplace settles. */
final class MarketplaceListingTransferWorker
{
    private const TERMINAL=['succeeded','failed','cancelled','uncertain'];
    private const RECEIPT_WINDOW=7*86400;

    public function __construct(private Database $db,private MarketplaceStockPilot $pilot){}

    public function tick(): bool
    {
        if(!(new MarketplaceListingTransfers($this->db))->installed())return false;
        $row=$this->db->one('SELECT t.* FROM marketplace_listing_transfers t WHERE t.done=0 AND t.due<=?
            AND NOT EXISTS (SELECT 1 FROM marketplace_listing_transfers p
                WHERE p.company_id=t.company_id AND p.card_key=t.card_key AND p.done=0
                AND (p.created<t.created OR (p.created=t.created AND p.request_id<t.request_id)))
            ORDER BY t.due,t.created,t.request_id LIMIT 1',[time()]);
        if(!$row)return $this->reconcile();
        $plan=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
        if(isset($plan['sale']))(new MarketplaceListingSale($this->db,$this->pilot))->advance($row,$plan);
        else foreach($plan['lines'] as &$line){
            if(!in_array($line['state'],['waiting','sending'],true))continue;
            $provider=$line['provider'];
            $values=$plan['changes'][$provider]??['quantity'=>$row['quantity'],'priceCents'=>$row['price']];
            $this->advance([...$row,'quantity'=>$values['quantity'],'price'=>$values['priceCents'],
                'stockToken'=>$plan['stockToken']??null,'pazaramaZeroKey'=>$plan['pazaramaZeroKey']??null],$line,$plan['targets'][$provider]);
            if(!isset($plan['changes']))break;
        }
        unset($line);
        $waiting=(bool)array_filter($plan['lines'],static fn($line)=>$line['state']==='waiting');
        $sending=(bool)array_filter($plan['lines'],static fn($line)=>$line['state']==='sending');
        $done=!($waiting||$sending);
        $due=$sending||($waiting&&isset($plan['sale']))?time()+5:0;
        if($done&&$this->needsReadback($plan))$due=time();
        $this->db->run('UPDATE marketplace_listing_transfers SET payload=?,done=?,due=? WHERE company_id=? AND request_id=? AND done=0',
            [json_encode($plan,JSON_THROW_ON_ERROR),(int)$done,$due,$row['company_id'],$row['request_id']]);
        if($done)$this->confirmStock($row,$plan);
        return true;
    }

    private function confirmStock(array $row,array $plan):void
    {
        if(!preg_match('/^(?:edit|sync)-([a-f0-9]{24})$/D',$plan['stockToken']??'',$token)
            ||isset($plan['sale'])||empty($plan['changes']))return;
        $states=array_column($plan['lines'],'state');
        if(!in_array('succeeded',$states,true)||array_diff($states,['succeeded','skipped']))return;
        $counts=array_values(array_unique(array_column($plan['changes'],'quantity')));
        if(count($counts)!==1||!is_int($counts[0]))return;
        $company=(int)$row['company_id'];
        $card=$row['card_key'];
        $this->db->transaction(function()use($company,$card,$counts,$token,$row){
            $common=new InventoryCommonStock($this->db);
            $common->pending($company,$card,true);
            $latest=$this->db->one('SELECT request_id FROM marketplace_listing_transfers WHERE company_id=? AND card_key=? ORDER BY created DESC, request_id DESC LIMIT 1',[$company,$card]);
            if(($latest['request_id']??null)===$row['request_id'])$common->confirmReference($company,$card,$counts[0],$token[1]);
        });
    }

    private function needsReadback(array $plan): bool
    {
        if(isset($plan['sale']))return false;
        foreach($plan['lines'] as $line){
            if($line['state']!=='failed')continue;
            foreach($line['details']??[] as $detail){
                if($detail['state']==='uncertain'&&in_array($detail['kind'],['stock','price'],true))return true;
            }
        }
        return false;
    }

    private function reconcile(): bool
    {
        $now=time();
        $companies=$this->db->all('SELECT company_id,MIN(due) AS first_due FROM marketplace_listing_transfers
            WHERE done=1 AND due>0 AND due<=? GROUP BY company_id ORDER BY first_due',[$now]);
        foreach($companies as $entry){
            $company=(int)$entry['company_id'];
            if(!MarketplaceStockJob::allowed($this->db,$this->pilot,$company))continue;
            $row=$this->db->one('SELECT * FROM marketplace_listing_transfers WHERE company_id=? AND done=1 AND due=? LIMIT 1',
                [$company,$entry['first_due']]);
            if($row)return $this->applyReceipts($row);
        }
        return false;
    }

    // Allow an exact readback for transfers completed before receipt polling was installed.
    public function reconcileCompleted(int $company,string $request): bool
    {
        if(!MarketplaceStockJob::allowed($this->db,$this->pilot,$company))return false;
        $row=$this->db->one('SELECT * FROM marketplace_listing_transfers WHERE company_id=? AND request_id=? AND done=1',
            [$company,$request]);
        return $row&&$this->applyReceipts($row);
    }

    // Completed transfers never re-enter the sending queue. Only read the original outbox receipts.
    private function applyReceipts(array $row): bool
    {
        $plan=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
        $due=0;
        if($this->needsReadback($plan)){
            foreach($plan['lines'] as &$line){
                if($line['state']!=='failed'||empty($line['details']))continue;
                $provider=$line['provider'];
                $channel=array_search($provider,MarketplaceStockJob::CHANNELS,true);
                if($channel===false)continue;
                foreach($line['details'] as &$detail){
                    if($detail['state']!=='uncertain'||!in_array($detail['kind'],['stock','price'],true))continue;
                    $targets=array_values(array_filter($plan['targets'][$provider]??[],static fn($t)=>$t['sku']===$detail['sku']));
                    if(count($targets)!==1)continue;
                    $job=$this->receipt($row,$plan,$targets[0],$channel,$detail['kind']);
                    if(!$job)continue;
                    if(in_array($job['state'],['succeeded','failed','cancelled'],true)){
                        $detail['state']=$job['state'];
                        $detail['message']=$job['message'];
                    }elseif($job['created']>=time()-self::RECEIPT_WINDOW){
                        $due=time()+60;
                    }
                }
                unset($detail);
                if(!array_diff(array_column($line['details'],'state'),['succeeded']))$line['state']='succeeded';
            }
            unset($line);
        }
        // A concurrent manual verification may already have reopened this parent.
        $payload=json_encode($plan,JSON_THROW_ON_ERROR);
        if($payload===$row['payload']&&$due===(int)$row['due'])return false;
        $changed=$this->db->run('UPDATE marketplace_listing_transfers SET payload=?,due=? WHERE company_id=? AND request_id=? AND done=1 AND due=? AND payload=?',
            [$payload,$due,$row['company_id'],$row['request_id'],$row['due'],$row['payload']])->rowCount()===1;
        if($changed)$this->confirmStock($row,$plan);
        return $changed;
    }

    private function receipt(array $row,array $plan,array $target,string $channel,string $kind): ?array
    {
        $company=(int)$row['company_id'];
        $provider=MarketplaceStockJob::CHANNELS[$channel];
        $values=$plan['changes'][$provider]??['quantity'=>$row['quantity'],'priceCents'=>$row['price']];
        $id=MarketplaceStockJob::transferRequestId($row['request_id'],$kind,$channel,$target['key'],$plan['stockToken']??null);
        if($kind==='stock'){
            $destination=isset($target['identityToken'])?$target['catalogSku']:$target['remoteId'];
            $job=$this->db->one('SELECT state,error message,created FROM marketplace_stock_requests
                WHERE company_id=? AND request_id=? AND listing_key=? AND product_key=? AND sku=? AND remote_id=? AND connection_version=? AND quantity=?',
                [$company,'pilot:'.$channel.':'.$id,$target['key'],$target['productKey'],$target['sku'],$destination,$target['connectionVersion']??null,$values['quantity']]);
            if($job)$job['created']=strtotime($job['created']);
            return $job;
        }
        return $this->db->one('SELECT state,message,created FROM marketplace_price_jobs
            WHERE company_id=? AND request_id=? AND provider=? AND listing_key=? AND product_key=? AND sku=? AND remote_id=? AND connection_version=? AND price=?',
            [$company,$id,$channel,$target['key'],$target['productKey'],$target['sku'],$target['catalogSku']??$target['remoteId'],$target['connectionVersion']??null,$values['priceCents']]);
    }

    private function currentSync(array $row): bool
    {
        if($row['price']!==null||$row['quantity']===null||!preg_match('/^sync-([a-f0-9]{24})$/D',$row['stockToken']??'',$token))return false;
        $common=new InventoryCommonStock($this->db);
        $company=(int)$row['company_id'];
        if(!$common->enabled($company))return false;
        $movement=$common->pending($company,$row['card_key']);
        return $movement&&$movement['revision']===$token[1]&&$common->sourceQuantity($company,$movement)===(int)$row['quantity'];
    }

    private function advance(array $row,array &$line,array $approved): void
    {
        $company=(int)$row['company_id'];$id=(int)$row['actor_id'];
        $actor=MarketplaceStockPolicy::activeOperator($this->db,$company,$id)??[];
        $blocked=match(true){
            !$actor
                =>'Aktarımı başlatan hesabın yetkisi artık geçerli değil.',
            !MarketplaceStockJob::allowed($this->db,$this->pilot,$company)
                =>'Bu mağazada pazaryerine gönderim kapalı.',
            time()-(int)($row['created']/1000000)>=5400&&!$this->currentSync($row)
                =>'Aktarımın onay süresi doldu. Güncel stok veya fiyatı kontrol edip yeniden gönderin.',
            default=>null,
        };
        $current=[];
        $automaticStock=$row['price']===null&&str_starts_with($row['stockToken']??'','sync-');
        $confirmedZero=$row['pazaramaZeroKey']!==null&&$line['provider']==='Pazarama'&&$row['quantity']===0
            &&$row['price']===null&&count($approved)===1&&$approved[0]['key']===$row['pazaramaZeroKey'];
        foreach((new ActiveMarketplaceListings($this->db,$automaticStock,$confirmedZero))->writableCardTargets($company,$row['card_key']) as $candidate){
            $current[$candidate['provider']][$candidate['key']]=$candidate;
        }
        $previous=[];
        foreach($line['details'] as $detail)$previous[$detail['sku']][$detail['kind']]=$detail;
        $line['details']=[];
        foreach($approved as $target){
            $candidate=$current[$target['provider']][$target['key']]??null;
            $prior=$previous[$target['sku']]??[];
            if($row['quantity']!==null&&in_array('stock',$target['retryKinds']??['stock'],true))$line['details'][]=$this->operation($row,$target,$candidate,$actor,$blocked,'stock',$prior['stock']??null);
            if($row['price']!==null&&in_array('price',$target['retryKinds']??['price'],true))$line['details'][]=$this->operation($row,$target,$candidate,$actor,$blocked,'price',$prior['price']??null);
        }
        $states=array_column($line['details'],'state');
        if(array_diff($states,self::TERMINAL))$line['state']='sending';
        elseif(array_diff($states,['succeeded']))$line['state']='failed';
        else $line['state']='succeeded';
    }

    private function operation(array $row,array $target,?array $current,array $actor,?string $blocked,string $kind,?array $prior): array
    {
        $company=(int)$row['company_id'];$channel=array_search($target['provider'],MarketplaceStockJob::CHANNELS,true);
        $id=MarketplaceStockJob::transferRequestId($row['request_id'],$kind,$channel,$target['key'],$row['stockToken']);
        $detail=['kind'=>$kind,'sku'=>$target['sku']];
        $existing=$kind==='stock'
            ?$this->db->one('SELECT state,error message FROM marketplace_stock_requests WHERE company_id=? AND request_id=?',[$company,'pilot:'.$channel.':'.$id])
            :(IntegrationImportSchema::tableAvailable($this->db,'marketplace_price_jobs','state')?(new MarketplacePriceQueue($this->db))->results($company,$id)[0]??null:null);
        if($existing)return [...$detail,'state'=>$existing['state'],'message'=>$existing['message']??null];
        // Persist a declined operation while its companion is in flight. It must not retry after an identity or permission change.
        if(($prior['state']??null)==='failed')return $prior;
        $version=MarketplaceStockJob::connectionVersion($this->db,$company,$channel);
        if($blocked===null&&!isset($target['connectionVersion']))$blocked='Aktarım onayında bağlantı sürümü kaydedilmemiş. Güncel ilanı yeniden onaylayın.';
        if($blocked===null&&$version!==$target['connectionVersion'])$blocked='Pazaryeri bağlantısı onaydan sonra değişti. Güncel bağlantıyı doğrulayın.';
        if($blocked===null&&$current===null)$blocked='İlan güncel satışa açık katalogda doğrulanamadı.';
        foreach(['provider','sku','productKey','remoteId','catalogSku'] as $field){
            if($blocked===null&&($current[$field]??null)!==($target[$field]??null))
                $blocked='İlanın stok kodu veya pazaryeri kimliği onaydan sonra değişti.';
        }
        if($blocked!==null)return [...$detail,'state'=>'failed','message'=>$blocked];
        $input=['productKey'=>$target['productKey'],'requestId'=>$id,'confirmed'=>true];
        try{
            if($kind==='stock'){
                if(isset($target['afterStock'])){
                    $priorId=MarketplaceStockJob::transferRequestId($target['afterStock'],'stock',$channel,$target['key'],$target['afterStockToken']??null);
                    $confirmed=$this->db->one("SELECT quantity FROM marketplace_stock_requests
                        WHERE company_id=? AND request_id=? AND listing_key=? AND state='succeeded'",
                        [$company,'pilot:'.$channel.':'.$priorId,$target['key']]);
                    if(!$confirmed||(int)$confirmed['quantity']!==$target['quantity'])
                        throw new \DomainException('Önceki stok doğrulanamadı. Güncel adedi kontrol edin.');
                }
                $stock=new MarketplaceStockQueue($this->db,new MarketplaceStockPolicy($this->db),$this->pilot);
                $sourceQuantity=$current['quantity'];
                if($sourceQuantity!==$target['quantity']&&$sourceQuantity!==(int)$row['quantity'])
                    throw new \DomainException('Pazaryeri stoğu değişti. Güncel adedi kontrol edin.');
                $job=$stock->submit($company,[...$input,'listingKey'=>$target['key'],'provider'=>$target['provider'],'sourceQuantity'=>$sourceQuantity,
                    'identityToken'=>$target['identityToken']??null,'quantity'=>(int)$row['quantity']],$actor);
                return [...$detail,'state'=>$job['state'],'message'=>$job['error']??null];
            }
            $job=(new MarketplacePriceQueue($this->db))->add($company,[...$input,'priceCents'=>(int)$row['price']],$actor,$target)[0];
            return [...$detail,'state'=>$job['state'],'message'=>$job['message']??null];
        }catch(\InvalidArgumentException|\DomainException|\OutOfBoundsException $error){
            return [...$detail,'state'=>'failed','message'=>$error->getMessage()];
        }
    }

}

<?php
declare(strict_types=1);
namespace Omnigo;

/** Use the existing outboxes, advancing a card only after the current marketplace settles. */
final class MarketplaceListingTransferWorker
{
    private const TERMINAL=['succeeded','failed','uncertain'];

    public function __construct(private Database $db,private MarketplaceStockPilot $pilot){}

    public function tick(): bool
    {
        if(!(new MarketplaceListingTransfers($this->db))->installed())return false;
        $row=$this->db->one('SELECT t.* FROM marketplace_listing_transfers t WHERE t.done=0 AND t.due<=?
            AND NOT EXISTS (SELECT 1 FROM marketplace_listing_transfers p
                WHERE p.company_id=t.company_id AND p.card_key=t.card_key AND p.done=0
                AND (p.created<t.created OR (p.created=t.created AND p.request_id<t.request_id)))
            ORDER BY t.due,t.created,t.request_id LIMIT 1',[time()]);
        if(!$row)return false;
        $plan=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
        if(isset($plan['sale']))(new MarketplaceListingSale($this->db,$this->pilot))->advance($row,$plan);
        else foreach($plan['lines'] as &$line){
            if(!in_array($line['state'],['waiting','sending'],true))continue;
            $provider=$line['provider'];
            $values=$plan['changes'][$provider]??['quantity'=>$row['quantity'],'priceCents'=>$row['price']];
            $this->advance([...$row,'quantity'=>$values['quantity'],'price'=>$values['priceCents'],'stockToken'=>$plan['stockToken']??null],$line,$plan['targets'][$provider]);
            if(!isset($plan['changes']))break;
        }
        unset($line);
        $waiting=(bool)array_filter($plan['lines'],static fn($line)=>$line['state']==='waiting');
        $sending=(bool)array_filter($plan['lines'],static fn($line)=>$line['state']==='sending');
        $this->db->run('UPDATE marketplace_listing_transfers SET payload=?,done=?,due=? WHERE company_id=? AND request_id=?',
            [json_encode($plan,JSON_THROW_ON_ERROR),(int)!($waiting||$sending),$sending||$waiting&&isset($plan['sale'])?time()+5:0,$row['company_id'],$row['request_id']]);
        return true;
    }

    private function advance(array $row,array &$line,array $approved): void
    {
        $company=(int)$row['company_id'];$id=(int)$row['actor_id'];
        $actor=$this->db->one('SELECT id,role FROM users WHERE id=?',[$id])??[];
        $blocked=match(true){
            ($actor['role']??null)!=='admin'||!(new Security($this->db,[]))->active($id)
                =>'Aktarımı başlatan yönetici artık etkin değil.',
            !MarketplaceStockJob::allowed($this->db,$this->pilot,$company)
                =>'Bu mağazada pazaryerine gönderim kapalı.',
            time()-(int)($row['created']/1000000)>=5400
                =>'Aktarımın onay süresi doldu. Güncel stok veya fiyatı kontrol edip yeniden gönderin.',
            default=>null,
        };
        $current=[];
        foreach((new ActiveMarketplaceListings($this->db))->writableCardTargets($company,$row['card_key']) as $candidate){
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

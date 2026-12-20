<?php
declare(strict_types=1);
namespace Omnigo;

/** Runs inside the existing single-worker lock. Mark as checking before any external write. */
final class MarketplacePriceWorker
{
    public const AMAZON_CLOSED='Amazon ilanı satışa kapalı. Fiyat yayında doğrulanamadı.';
    public const PTT_PRICE_DIFFERENT='PTT AVM işlemi tamamladı ancak yayındaki fiyat gönderilen tutarla eşleşmedi.';
    private const READBACK_RETRY=1800;
    private const READBACK_RETENTION=7*86400;
    private const TRENDYOL_RECEIPT_WINDOW=4*3600;

    public function __construct(private Database $db,private MarketplaceStockPilot $pilot,private \Closure $configuration,private ?\Closure $gateways=null){}
    public function tick(int $deadline):bool
    {
        if(!IntegrationImportSchema::tableAvailable($this->db,'marketplace_price_jobs','state'))return false;
        $now=time();
        $j=$this->db->one("SELECT q.* FROM marketplace_price_jobs q WHERE q.due<=?
            AND (q.state IN ('queued','checking') OR
                (q.state='uncertain' AND q.created>=?
                AND NOT EXISTS (SELECT 1 FROM marketplace_price_jobs newer WHERE newer.company_id=q.company_id
                    AND newer.provider=q.provider AND newer.listing_key=q.listing_key
                    AND newer.request_id<>q.request_id AND newer.created>=q.created)))
            ORDER BY CASE WHEN q.state='uncertain' THEN 1 ELSE 0 END,q.due,q.created LIMIT 1",
            [$now,$now-self::READBACK_RETENTION]);
        if(!$j)return false;
        $c=(int)$j['company_id'];$checking=$j['state']!=='queued';$attempt=(int)$j['attempts']+1;
        $state=$j['state'];$msg=null;$receipt=$j['receipt'];$delay=min(180,10*2**min($attempt,4));
        $readStarted=null;
        $explicitRejections=false;
        $waiting=match($j['provider']){
            'pazarama'=>time()-(int)$j['created']<14400,
            'ciceksepeti'=>time()-(int)$j['created']<16200,
            default=>$attempt<10,
        };
        if(isset(MarketplaceStockJob::DIRECT_WRITES[$j['provider']]))$delay=max(60,$delay);
        try{
            $user=$this->db->one('SELECT role FROM users WHERE id=?',[$j['actor_id']]);
            $version=MarketplaceStockJob::connectionVersion($this->db,$c,$j['provider']);
            if(!MarketplaceStockJob::allowed($this->db,$this->pilot,$c)||($j['provider']==='pazarama'&&!MarketplaceStockJob::pazaramaEnabled($this->db,$this->pilot,$c))||($user['role']??null)!=='admin'||!(new Security($this->db,[]))->active((int)$j['actor_id'])||$version!==(int)$j['connection_version'])throw new \DomainException('Yetki veya mağaza bağlantısı değişti.');
            if(!$checking){
                $target=(new ActiveMarketplaceListings($this->db))->writableTarget($c,$j['product_key'],$j['listing_key'],MarketplaceStockJob::CHANNELS[$j['provider']]);
                if(($target['sku']??null)!==$j['sku']||($target['catalogSku']??$target['remoteId']??null)!==$j['remote_id']||time()-(int)$j['created']>900)throw new \DomainException('İlan veya gönderim süresi yeniden doğrulanmalı.');
            }
            $config=($this->configuration)($c,$j['provider']);$gateway=$this->gateways?($this->gateways)($j['provider']):MarketplaceStockJob::gateway($j['provider'],$this->db,$c);
            if($config===null)throw new \DomainException('Pazaryeri bağlantısı bulunamadı.');
            $pttReadback=$checking&&$j['provider']==='pttavm'&&$receipt!==null;
            $price=(int)$j['price'];
            $status='done';
            if($checking&&$receipt!==null){
                // Always follow a successful receipt with a fresh, seller-scoped catalogue read.
                $status=match(true){
                    $gateway instanceof N11StockGateway=>$gateway->priceReceipt($config,$receipt,$j['sku'],$price,$deadline),
                    $gateway instanceof TrendyolStockGateway&&$now-(int)$j['created']<self::TRENDYOL_RECEIPT_WINDOW
                        =>$gateway->priceReceipt($config,$receipt,$j['remote_id'],$price,$deadline),
                    ($j['state']==='checking'||$pttReadback)&&($gateway instanceof PazaramaStockGateway||$gateway instanceof MarketplaceAsyncPriceGateway)
                        =>$gateway->priceStatus($config,$receipt,$price,$deadline),
                    default=>'done',
                };
            }
            if($status==='failed'){
                $this->db->run("UPDATE marketplace_price_jobs SET state='failed',attempts=?,message=? WHERE company_id=? AND request_id=? AND listing_key=?",[$attempt,'Pazaryeri fiyat güncellemesini reddetti.',$c,$j['request_id'],$j['listing_key']]);
                return true;
            }
            $readStarted=time();
            $listing=$status==='pending'?null:MarketplaceStockJob::read($gateway,$config,$j['sku'],$j['remote_id'],$deadline);
            $matches=$listing!==null&&($j['provider']==='hepsiburada'?HepsiburadaStockIdentity::matchesRead($j,$listing):in_array($j['remote_id'],$listing['remoteIds'],true));
            if($j['provider']==='amazontr'&&$checking&&$receipt!==null&&$matches&&$listing['merchantSku']===$j['sku']
                &&$listing['saleActive']===false&&$listing['quantity']===0&&time()-(int)$j['created']>=3600){
                $this->db->run("UPDATE marketplace_price_jobs SET state='failed',attempts=?,message=? WHERE company_id=? AND request_id=? AND listing_key=?",
                    [$attempt,self::AMAZON_CLOSED,$c,$j['request_id'],$j['listing_key']]);
                return true;
            }
            if($listing!==null&&(!$matches||$listing['merchantSku']!==$j['sku']||($listing['saleActive']!==true&&!($j['provider']==='koctas'&&($listing['writeEligible']??false)===true))||!is_int($listing['salePriceCents']??null)))throw new \DomainException('İlanın gönderim uygunluğu ve satış fiyatı doğrulanamadı.');
            $published=($listing['salePriceCents']??null)===$price;
            // Amazon can store the submitted offer price before publishing it to customers.
            $configured=$j['provider']!=='amazontr'||($listing['configuredPriceCents']??null)===$price;
            if($checking&&$receipt!==null&&$configured&&$gateway instanceof AmazonTurkeyStockGateway){
                $published=$gateway->publishedPrice($config,$j['sku'],$deadline)===$price;
            }
            if($status==='done'&&$published&&$configured)$state='succeeded';
            elseif(!$checking){
                $this->db->run("UPDATE marketplace_price_jobs SET state='checking' WHERE company_id=? AND request_id=? AND listing_key=?",[$c,$j['request_id'],$j['listing_key']]);
                $checking=true;$state='checking';
                // Only these gateways distinguish validation and definite rejection from an ambiguous write.
                $explicitRejections=$gateway instanceof N11StockGateway||$gateway instanceof TrendyolStockGateway||$gateway instanceof PazaramaStockGateway;
                $receipt=$gateway->submitPrice($config,$listing,$price,$deadline);
                if($j['provider']==='ciceksepeti')$delay=600;
            }else{
                if(!$waiting)$state='uncertain';
                if($pttReadback&&$status==='done'&&$listing!==null&&time()-(int)$j['created']>=self::READBACK_RETRY){
                    $state='failed';
                    $msg=self::PTT_PRICE_DIFFERENT;
                }elseif($j['provider']==='amazontr'&&$configured&&!$published){
                    // Amazon may publish an accepted offer well after the first ten checks.
                    // Continue read-only verification without releasing the next card operation.
                    if($receipt!==null&&time()-(int)$j['created']<3600)$state='checking';
                    $msg='Amazon fiyatı kaydetti. Yayınlanan satış fiyatı henüz eşleşmiyor.';
                }elseif($j['provider']==='amazontr' && $receipt!==null && time()-(int)$j['created']>=86400
                    && is_int($listing['salePriceCents']??null) && $listing['salePriceCents']===($listing['configuredPriceCents']??null) && !$published){
                    $state='failed';
                    $msg='Amazon’da kayıtlı ve yayındaki fiyat eşleşiyor. Gönderilen fiyat doğrulanamadı.';
                }elseif(!$waiting)$msg='Fiyat pazaryerinden doğrulanamadı.';
            }
        }catch(MarketplaceStockFailure $e){
            if($e->retryable)$delay=max($delay,$e->retryAfter);
            $msg='Pazaryeri yanıtı doğrulanamadı.';
            if($explicitRejections&&!$e->uncertain&&in_array($e->httpStatus,[400,401,403,422],true)){
                $state='failed';
                $msg=in_array($e->httpStatus,[401,403],true)?'Pazaryeri fiyat güncelleme yetkisini doğrulamadı.':'Pazaryeri fiyat güncellemesini reddetti.';
            }elseif($e->retryable&&!$e->uncertain&&$j['state']==='queued'&&$attempt<5){$state='queued';}
            else $state=$checking?($waiting?'checking':'uncertain'):'failed';
        }catch(\Throwable $e){
            $state=!$checking||($explicitRejections&&$e instanceof \DomainException)?'failed':'uncertain';
            $msg=$e instanceof \DomainException?$e->getMessage():'Fiyat işlemi tamamlanamadı.';
        }
        if($state==='uncertain')$delay=max($delay,self::READBACK_RETRY);
        $save=function()use($j,$state,$delay,$attempt,$receipt,$msg,$c):void {
            $this->db->run('UPDATE marketplace_price_jobs SET state=?,due=?,attempts=?,receipt=?,message=? WHERE company_id=? AND request_id=? AND listing_key=?',[$state,time()+$delay,$attempt,$receipt,$msg,$c,$j['request_id'],$j['listing_key']]);
        };
        if($state==='succeeded'&&$readStarted!==null){
            TransactionRetry::run($this->db,function()use($save,$j,$readStarted){
                $save();
                $this->saveVerifiedPrice($j,$readStarted);
            });
        }else $save();
        return true;
    }

    private function saveVerifiedPrice(array $job,int $readStarted):void
    {
        $args=[(int)$job['company_id'],MarketplaceStockJob::CHANNELS[$job['provider']],$job['product_key'],$job['listing_key'],$job['sku']];
        $scope='company_id=? AND provider=? AND product_key=? AND listing_key=? AND sku=?';
        $row=$this->db->one('SELECT listing_key,remote_id,sku,evidence,observed_at FROM inventory_listings WHERE '.$scope.$this->db->lock(),$args);
        if(!$row||strtotime($row['observed_at'])>=$readStarted)return;
        $destination=$job['provider']==='hepsiburada'?HepsiburadaStockIdentity::catalogSku($row):$row['remote_id'];
        if($destination!==$job['remote_id'])return;
        $evidence=json_decode($row['evidence'],true);
        if(!is_array($evidence))return;
        // Keep the other offer fields and catalogue freshness as originally observed.
        $evidence['offerPriceCents']=(int)$job['price'];
        $this->db->run('UPDATE inventory_listings SET evidence=? WHERE '.$scope,[json_encode($evidence,JSON_THROW_ON_ERROR),...$args]);
    }
}

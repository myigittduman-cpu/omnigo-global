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
    // Older PTT receipts may be reconciled by status and catalogue reads only.
    private const PTT_RECEIPT_RETENTION=30*86400;
    private const TRENDYOL_RECEIPT_WINDOW=4*3600;

    public function __construct(private Database $db,private MarketplaceStockPilot $pilot,private \Closure $configuration,private ?\Closure $gateways=null){}
    public function tick(int $deadline):bool
    {
        if(!IntegrationImportSchema::tableAvailable($this->db,'marketplace_price_jobs','state'))return false;
        $now=time();
        $j=$this->db->one("SELECT q.* FROM marketplace_price_jobs q WHERE (q.due<=? OR
            (q.provider='pttavm' AND q.state='uncertain' AND q.receipt IS NOT NULL AND q.receipt<>''
             AND q.created<? AND q.message='Yetki veya mağaza bağlantısı değişti.'))
            AND (q.state IN ('queued','checking') OR
                (q.state='uncertain' AND (q.created>=? OR (q.provider='pttavm' AND q.receipt IS NOT NULL AND q.receipt<>'' AND q.created>=?))
                AND NOT EXISTS (SELECT 1 FROM marketplace_price_jobs newer WHERE newer.company_id=q.company_id
                    AND newer.provider=q.provider AND newer.listing_key=q.listing_key
                    AND newer.request_id<>q.request_id AND newer.created>=q.created)))
            ORDER BY CASE WHEN q.state='uncertain' THEN 1 ELSE 0 END,q.due,q.created LIMIT 1",
            [$now,$now-self::READBACK_RETENTION,$now-self::READBACK_RETENTION,$now-self::PTT_RECEIPT_RETENTION]);
        if(!$j)return false;
        if($j['state']==='uncertain' && $j['provider']==='pttavm' && !empty($j['receipt'])
            && (int)$j['created']<$now-self::READBACK_RETENTION){
            $this->reconcileArchivedReceipt($j,$deadline);
            return true;
        }
        $c=(int)$j['company_id'];$checking=$j['state']!=='queued';$attempt=(int)$j['attempts']+1;
        $state=$j['state'];$msg=null;$receipt=$j['receipt'];$delay=min(180,10*2**min($attempt,4));
        $readStarted=null;$stockKey=null;$stockWarning=null;
        $explicitRejections=false;
        $waiting=match($j['provider']){
            'pazarama'=>time()-(int)$j['created']<14400,
            'ciceksepeti'=>time()-(int)$j['created']<16200,
            default=>$attempt<10,
        };
        if(isset(MarketplaceStockJob::DIRECT_WRITES[$j['provider']]))$delay=max(60,$delay);
        try{
            $user=MarketplaceStockPolicy::activeOperator($this->db,$c,(int)$j['actor_id']);
            $version=MarketplaceStockJob::connectionVersion($this->db,$c,$j['provider']);
            if(!MarketplaceStockJob::allowed($this->db,$this->pilot,$c)||($j['provider']==='pazarama'&&!MarketplaceStockJob::pazaramaEnabled($this->db,$this->pilot,$c))||!$user||$version!==(int)$j['connection_version'])throw new \DomainException('Yetki veya mağaza bağlantısı değişti.');
            if(!$checking){
                $target=(new ActiveMarketplaceListings($this->db))->writableTarget($c,$j['product_key'],$j['listing_key'],MarketplaceStockJob::CHANNELS[$j['provider']]);
                if(($target['sku']??null)!==$j['sku']||($target['catalogSku']??$target['remoteId']??null)!==$j['remote_id']||time()-(int)$j['created']>900)throw new \DomainException('İlan veya gönderim süresi yeniden doğrulanmalı.');
            }
            $config=($this->configuration)($c,$j['provider']);$gateway=$this->gateways?($this->gateways)($j['provider']):MarketplaceStockJob::gateway($j['provider'],$this->db,$c);
            if($config===null)throw new \DomainException('Pazaryeri bağlantısı bulunamadı.');
            if((new UpcomingPayoutStore($this->db))->fiesta()===$c){
                $stockKey=hash('sha256',implode("\0",['price-stock-v1',$c,$j['provider'],$j['connection_version'],
                    $j['request_id'],$j['listing_key'],$j['sku'],$j['remote_id']]));
            }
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
                $checking=false;
                throw new \DomainException('Pazaryeri fiyat güncellemesini reddetti.');
            }
            $readStarted=time();
            $listing=$status==='pending'?null:MarketplaceStockJob::read($gateway,$config,$j['sku'],$j['remote_id'],$deadline);
            $matches=$listing!==null&&($j['provider']==='hepsiburada'?HepsiburadaStockIdentity::matchesRead($j,$listing):in_array($j['remote_id'],$listing['remoteIds'],true));
            if($checking&&$stockKey!==null&&$matches&&$listing['merchantSku']===$j['sku']){
                $stockWarning=$this->compareStock($stockKey,$listing['quantity']??null);
            }
            if($j['provider']==='amazontr'&&$checking&&$receipt!==null&&$matches&&$listing['merchantSku']===$j['sku']
                &&$listing['saleActive']===false&&$listing['quantity']===0&&time()-(int)$j['created']>=3600){
                $checking=false;
                throw new \DomainException(self::AMAZON_CLOSED);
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
                // A local schedule rejection is definitive and must precede the write claim.
                if($gateway instanceof MediaMarktStockGateway&&($listing['simplePricing']??null)!==true)
                    throw new \DomainException('Teklifin fiyat planı korunmalı. Fiyat gönderilmedi.');
                if($gateway instanceof AmazonTurkeyStockGateway&&!is_array($listing['priceAttribute']??null))
                    throw new \DomainException('Amazon fiyat planı korunmalı. Fiyat gönderilmedi.');
                if(!$this->beginWrite($j,$stockKey,$listing))return true;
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
        if($stockWarning!==null)$msg=trim(($msg??'').' '.$stockWarning);
        $clearStock=$stockKey!==null&&($j['state']!=='queued'||$checking)&&in_array($state,['queued','failed','succeeded'],true);
        $save=function()use($j,$state,$delay,$attempt,$receipt,$msg,$c,$clearStock,$stockKey):void {
            $this->db->run('UPDATE marketplace_price_jobs SET state=?,due=?,attempts=?,receipt=?,message=? WHERE company_id=? AND request_id=? AND listing_key=?',[$state,time()+$delay,$attempt,$receipt,$msg,$c,$j['request_id'],$j['listing_key']]);
            if($clearStock)$this->db->run('DELETE FROM application_preferences WHERE preference_key=?',[$stockKey]);
        };
        if($state==='succeeded'&&$readStarted!==null){
            TransactionRetry::run($this->db,function()use($save,$j,$readStarted){
                $save();
                $this->saveVerifiedPrice($j,$readStarted);
            });
        }elseif($clearStock)TransactionRetry::run($this->db,$save);
        else $save();
        return true;
    }

    /** Historical status only. Never enter the price submission or inventory persistence paths. */
    private function reconcileArchivedReceipt(array $job,int $deadline):void
    {
        $company=(int)$job['company_id'];
        $state='uncertain';
        $message='Eski PTT AVM işleminin sonucu henüz doğrulanamadı.';
        try{
            $version=MarketplaceStockJob::connectionVersion($this->db,$company,'pttavm');
            if(!$version||$version!==(int)$job['connection_version']
                ||!MarketplaceStockPolicy::activeOperator($this->db,$company,(int)$job['actor_id'])){
                throw new \DomainException();
            }
            $config=($this->configuration)($company,'pttavm');
            if(empty($config['enabled']))throw new \DomainException();
            $gateway=$this->gateways?($this->gateways)('pttavm'):MarketplaceStockJob::gateway('pttavm',$this->db,$company);
            $price=(int)$job['price'];
            $status=$gateway->priceStatus($config,$job['receipt'],$price,$deadline);
            if($status==='done'){
                $row=MarketplaceStockJob::read($gateway,$config,$job['sku'],$job['remote_id'],$deadline);
                if(($row['merchantSku']??null)!==$job['sku']||($row['remoteIds']??[])!==[$job['remote_id']]
                    ||($row['saleActive']??null)!==true||!is_int($row['salePriceCents']??null)||$row['salePriceCents']<=0){
                    throw new \DomainException();
                }
                $state=$row['salePriceCents']===$price?'succeeded':'failed';
                $message=$state==='failed'?self::PTT_PRICE_DIFFERENT:null;
            }elseif($status==='failed'){
                $state='failed';
                $message='PTT AVM işlemi reddetti.';
            }
        }catch(\Throwable){
            // Missing evidence leaves the original receipt available for the next daily read.
        }
        $this->db->run("UPDATE marketplace_price_jobs SET state=?,message=?,due=?,attempts=attempts+1
            WHERE company_id=? AND provider='pttavm' AND request_id=? AND listing_key=?
              AND state='uncertain' AND receipt=? AND connection_version=? AND attempts=?",
            [$state,$message,time()+86400,$company,$job['request_id'],$job['listing_key'],
                $job['receipt'],$job['connection_version'],$job['attempts']]);
    }

    /** Persist the exact live quantity with the claim, before making any external call. */
    private function beginWrite(array $job,?string $stockKey,array $listing):bool
    {
        $params=[$job['company_id'],$job['request_id'],$job['listing_key']];
        $claim=fn()=>$this->db->run("UPDATE marketplace_price_jobs SET state='checking' WHERE company_id=? AND request_id=? AND listing_key=? AND state='queued'",$params)->rowCount()===1;
        if($stockKey===null)return $claim();
        $quantity=StockGatewayReceipt::quantity($listing['quantity']??null);
        return TransactionRetry::run($this->db,function()use($claim,$stockKey,$quantity){
            if(!$claim())return false;
            $this->db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,?)',
                [$stockKey,(string)$quantity,time()]);
            return true;
        });
    }

    /** A sale or another stock update may have occurred. A price job must never restore stock. */
    private function compareStock(string $key,mixed $after):?string
    {
        $row=$this->db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',[$key]);
        $before=filter_var($row['preference_value']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>100000000]]);
        if($before===false||!is_int($after)||$after<0||$after>100000000)
            return 'Stok karşılaştırılamadı. Pazaryerindeki güncel adedi kontrol edin.';
        if($before===$after)return null;
        return "Fiyat işlemi sırasında stok $before adetten $after adede değişti. Eski stok geri yazılmadı. Son satışları ve stok hareketlerini kontrol edin.";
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

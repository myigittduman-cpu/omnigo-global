<?php
declare(strict_types=1);
namespace Omnigo;

/** Use the existing listing queue and connection. Never change price or quantity. */
final class MarketplaceListingSale
{
    private const PROVIDERS=['hepsiburada','pttavm','n11','pazarama','amazontr'];
    private const HIDDEN_PROVIDER='trendyol';
    private const VERIFY_SECONDS=600;
    private const MAX_CHANGES=100;

    public function __construct(private Database $db,private MarketplaceStockPilot $pilot,private ?IntegrationVault $vault=null,private ?\Closure $gateway=null){}

    public function enabled(int $company): bool
    {
        return InventoryWorkflow::enabled($this->db,$company)&&MarketplaceStockJob::allowed($this->db,$this->pilot,$company);
    }

    public function offers(int $company,string $card,?string $request=null):array
    {
        $this->requireCard($company,$card);
        $result=$this->readCards($company,[$card],$request===null?[]:[$request])[$card];
        $status=$request===null?null:($result['statuses'][$request]??throw new \OutOfBoundsException('Satış durumu işlemi bulunamadı.'));
        return ['offers'=>$result['offers'],'pending'=>$result['pending'],'status'=>$status];
    }

    public function page(int $company,array $cards,array $requests):array
    {
        if(!$this->enabled($company))throw new \OutOfBoundsException('Bu mağazada satış durumu işlemleri etkin değil.');
        if(!$cards||count($cards)>10||count($requests)>self::MAX_CHANGES
            ||array_filter($cards,static fn(string $key):bool=>!preg_match('/^[a-f0-9]{64}$/D',$key))
            ||array_filter($requests,static fn(string $id):bool=>!preg_match('/^[a-zA-Z0-9-]{16,40}$/D',$id)))
            throw new \InvalidArgumentException('Stok kartı veya işlem numarası geçersiz.');
        $keys=implode(',',array_fill(0,count($cards),'?'));
        $cards=array_column($this->db->all("SELECT p.product_key FROM inventory_products p
            WHERE p.company_id=? AND p.product_key IN ($keys) AND ".InventoryStockCard::primaryProductSql($this->db)."
            AND NOT EXISTS (SELECT 1 FROM inventory_removed_products r WHERE r.company_id=p.company_id AND r.product_key=p.product_key)",
            [$company,...$cards]),'product_key');
        return ['cards'=>$cards?$this->readCards($company,$cards,$requests):[],
            'excludedProviders'=>[MarketplaceStockJob::CHANNELS[self::HIDDEN_PROVIDER]]];
    }

    private function readCards(int $company,array $cards,array $requests):array
    {
        $result=array_fill_keys($cards,['offers'=>[],'pending'=>false,'statuses'=>[]]);
        $keys=implode(',',array_fill(0,count($cards),'?'));
        if((new MarketplaceListingTransfers($this->db))->installed()){
            $requested=$requests?' OR request_id IN ('.implode(',',array_fill(0,count($requests),'?')).')':'';
            $rows=$this->db->all("SELECT card_key,request_id,payload,done FROM marketplace_listing_transfers
                WHERE company_id=? AND card_key IN ($keys) AND (done=0$requested)",[$company,...$cards,...$requests]);
            foreach($rows as $row){
                $done=(bool)$row['done'];
                $entry=&$result[$row['card_key']];
                if(!$done)$entry['pending']=true;
                if(!in_array($row['request_id'],$requests,true))continue;
                $plan=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
                if(isset($plan['sale']))$entry['statuses'][$row['request_id']]=['done'=>$done,'listingKey'=>self::offerKey($plan['sale']['provider'],$plan['sale']['key']),
                    'active'=>$plan['sale']['active'],'state'=>$plan['lines'][0]['state'],'message'=>$plan['lines'][0]['message']??''];
            }
            unset($entry);
        }
        $key=InventoryStockCard::productKeySql($this->db,'l');
        $offers=InventorySourceStock::excludeCatalogOnlySql($this->db);
        $listings=$this->db->all("SELECT $key AS card_key,l.product_key,l.listing_key,l.provider,l.sku,l.evidence,l.observed_at,l.source_quantity FROM inventory_listings l
            WHERE l.company_id=? AND $key IN ($keys) AND l.provider<>? AND l.remote_id NOT LIKE 'order-sku:%' AND $offers
            ORDER BY l.provider,l.sku,l.listing_key",[$company,...$cards,MarketplaceStockJob::CHANNELS[self::HIDDEN_PROVIDER]]);
        $labelToProvider=array_flip(MarketplaceStockJob::CHANNELS);
        $pazarama=array_filter($listings,static fn(array $l):bool=>$l['provider']==='Pazarama');
        $sources=$pazarama?(new InventorySourceStock($this->db))->forKeys($company,
            array_values(array_unique(array_column($pazarama,'product_key'))),includeVerifiedPazaramaSale:true,preserveListingKeys:true):[];
        // Keep historical catalogue references out of the current seller offer picker.
        $idefixStart=in_array('idefix',array_column($listings,'provider'),true)
            ?InventoryMarketplaceFilter::verifiedPassStart($this->db,$company,'idefix'):null;
        $connections=[];
        $now=time();
        foreach($listings as $listing){
            $provider=$labelToProvider[$listing['provider']]??'';
            $evidence=json_decode($listing['evidence'],true)?:[];
            if($provider==='idefix'&&(
                ($listing['source_quantity']===null&&isset($evidence['idefixPoolStatus']))||
                ($idefixStart!==null&&strtotime($listing['observed_at'])<$idefixStart)
            ))continue;
            $pending=$result[$listing['card_key']]['pending'];
            $supported=in_array($provider,self::PROVIDERS,true);
            $connected=$supported&&($connections[$provider]??=$this->connected($company,$provider));
            $variant=$provider==='pttavm'&&(!empty($evidence['stockHasVariants'])||empty($evidence['stockBarcode']));
            $sale=$evidence['saleActive']??null;
            if($provider==='pazarama'&&$sale===null)
                $sale=$sources[$listing['product_key']]['Pazarama:'.$listing['listing_key']]['saleActive']??null;
            $observed=strtotime($listing['observed_at']);
            $result[$listing['card_key']]['offers'][]=['key'=>self::offerKey($provider,$listing['listing_key']),'provider'=>$listing['provider'],'sku'=>$listing['sku'],
                'active'=>$sale===1||$sale===true?true:($sale===0||$sale===false?false:null),
                'outOfStock'=>$observed>=$now-1800&&$observed<=$now+300&&
                    (ActiveMarketplaceListings::quantity($listing)===0||($evidence['saleState']??null)==='depleted'),
                'writable'=>$connected&&!$variant&&!$pending,
                'reason'=>$pending?'Bu ürünün önceki aktarımı sürüyor.':(!$supported?'Satıcı panelinden yönetilir.':
                    ($variant?'PttAVM varyantlı ilanı veya barkodu doğrulanamadı.':(!$connected?'Bağlantı etkin değil.':'')))];
        }
        return $result;
    }

    /** The remote ID can be the same barcode on several channels of the same card. */
    public static function offerKey(string $provider,string $listing):string
    {
        return hash('sha256',$provider.':'.$listing);
    }

    public function enqueue(int $company,string $card,array $input,array $user):array
    {
        if(($input['confirmed']??false)!==true)throw new \InvalidArgumentException('İlanı ve işlem onayını kontrol edin.');
        return $this->queueChanges($company,$card,[$input],$user)[0];
    }

    public function enqueueBatch(int $company,string $card,array $input,array $user):array
    {
        $changes=$input['changes']??null;
        if(($input['confirmed']??false)!==true||!is_array($changes)||!array_is_list($changes)||!$changes||count($changes)>self::MAX_CHANGES)
            throw new \InvalidArgumentException('İlanları ve işlem onayını kontrol edin.');
        foreach($changes as $change){
            if(!is_array($change)||array_key_exists('retryOf',$change))
                throw new \InvalidArgumentException('İlan bilgisi geçersiz.');
        }
        return ['requests'=>$this->queueChanges($company,$card,$changes,$user)];
    }

    private function queueChanges(int $company,string $card,array $changes,array $user):array
    {
        MarketplaceStockPolicy::requireOperator($this->db,$company,$user);
        $this->requireCard($company,$card);
        $ids=[];$targets=[];
        foreach($changes as $change){
            $id=$change['requestId']??null;$target=$change['listingKey']??null;
            if(!is_bool($change['active']??null)||!is_string($id)||!preg_match('/^[a-zA-Z0-9-]{16,40}$/D',$id)
                ||!is_string($target)||!preg_match('/^[a-f0-9]{64}$/D',$target)||isset($ids[$id])||isset($targets[$target]))
                throw new \InvalidArgumentException('İlanı ve işlem onayını kontrol edin.');
            $ids[$id]=true;$targets[$target]=true;
        }
        $transfers=new MarketplaceListingTransfers($this->db);
        if(!$transfers->installed())MarketplaceListingTransfers::install($this->db);
        return TransactionRetry::run($this->db,function()use($company,$card,$changes,$user,$ids){
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);
            $keys=implode(',',array_fill(0,count($ids),'?'));
            $previous=array_column($this->db->all("SELECT request_id,card_key,actor_id,payload,done FROM marketplace_listing_transfers
                WHERE company_id=? AND request_id IN ($keys)",[$company,...array_keys($ids)]),null,'request_id');
            if($previous){
                if(count($previous)!==count($changes))throw new \DomainException('İşlem numaraları farklı bir gönderimde kullanılmış.');
                $results=[];
                foreach($changes as $change){
                    $prior=$previous[$change['requestId']];
                    $sale=json_decode($prior['payload'],true,64,JSON_THROW_ON_ERROR)['sale']??[];
                    if($prior['card_key']!==$card||(int)$prior['actor_id']!==(int)$user['id']
                        ||($sale['requestKey']??$sale['key']??null)!==$change['listingKey']||($sale['active']??null)!==$change['active'])
                        throw new \DomainException('İşlem numarası farklı bir gönderimde kullanılmış.');
                    $results[]=['requestId'=>$change['requestId'],'done'=>(bool)$prior['done']];
                }
                return $results;
            }
            if($this->pending($company,$card))throw new \DomainException('Bu ürünün önceki aktarımı sürüyor.');
            $listings=[];$legacy=[];
            foreach($this->listings($company,$card) as $listing){
                $raw=$listing['listing_key'];
                $provider=array_search($listing['provider'],MarketplaceStockJob::CHANNELS,true);
                if(is_string($provider))$listings[self::offerKey($provider,$raw)]=$listing;
                // A legacy request without a channel is safe only when its key is unique.
                $legacy[$raw]=array_key_exists($raw,$legacy)?null:$listing;
            }
            $created=(int)(microtime(true)*1000000);
            $results=[];$seen=[];
            foreach($changes as $change){
                $key=$change['listingKey'];
                $target=$listings[$key]??$legacy[$key]??null;
                if(!$target)throw new \OutOfBoundsException('İlan ve pazaryeri eşleşmedi. Listeyi yenileyin.');
                $identity=$target['provider'].':'.$target['listing_key'];
                if(isset($seen[$identity]))throw new \InvalidArgumentException('Aynı ilan iki kez seçildi.');
                $seen[$identity]=true;
                $this->queueChange($company,$card,$change,$user,$target,$created++);
                $results[]=['requestId'=>$change['requestId'],'done'=>false];
            }
            return $results;
        });
    }

    private function queueChange(int $company,string $card,array $change,array $user,array $listing,int $created):void
    {
        $id=$change['requestId'];$target=$listing['listing_key'];$active=$change['active'];
        $provider=array_search($listing['provider'],MarketplaceStockJob::CHANNELS,true);
        $retryOf=is_string($change['retryOf']??null)?$change['retryOf']:null;
        if($retryOf!==null){
            $original=$this->db->one('SELECT created,payload,done FROM marketplace_listing_transfers WHERE company_id=? AND card_key=? AND request_id=?',
                [$company,$card,$retryOf]);
            $old=$original?json_decode($original['payload'],true,64,JSON_THROW_ON_ERROR):[];
            if(!$original||!$original['done']||($old['sale']['key']??null)!==$target||($old['sale']['provider']??null)!==$provider||($old['sale']['active']??null)!==$active
                ||($old['lines'][0]['state']??null)!=='failed')throw new \DomainException('Yeniden gönderilecek satış işlemi doğrulanamadı.');
            foreach($this->db->all('SELECT payload FROM marketplace_listing_transfers WHERE company_id=? AND card_key=? AND created>?',
                [$company,$card,$original['created']]) as $next){
                $newer=json_decode($next['payload'],true,64,JSON_THROW_ON_ERROR)['sale']??[];
                if(($newer['key']??null)===$target&&($newer['provider']??null)===$provider)
                    throw new \DomainException('Bu ilan için daha yeni bir satış işlemi var.');
            }
        }
        if(!in_array($provider,self::PROVIDERS,true)||!$this->connected($company,$provider))
            throw new \DomainException('Bu pazaryerinde satış durumu mevcut bağlantıyla değiştirilemiyor.');
        $evidence=json_decode($listing['evidence'],true)?:[];
        if($provider==='pttavm'&&(!empty($evidence['stockHasVariants'])||empty($evidence['stockBarcode'])))
            throw new \DomainException('PttAVM varyantlı ilanı veya barkodu doğrulanamadı.');
        $version=MarketplaceStockJob::connectionVersion($this->db,$company,$provider);
        if($version===null)throw new \DomainException('Pazaryeri bağlantısı doğrulanamadı.');
        $sale=['key'=>$target,'requestKey'=>$change['listingKey'],'provider'=>$provider,'active'=>$active,'sku'=>$listing['sku'],'remoteId'=>$listing['remote_id'],'connectionVersion'=>$version];
        $plan=['sale'=>$sale,'targets'=>[],'lines'=>[['provider'=>$listing['provider'],'state'=>'waiting','hasListing'=>true,'details'=>[]]]];
        $this->db->run('INSERT INTO marketplace_listing_transfers(company_id,request_id,card_key,actor_id,payload,done,due,created)
            VALUES(?,?,?,?,?,0,0,?)',[$company,$id,$card,$user['id'],json_encode($plan,JSON_THROW_ON_ERROR),$created]);
    }

    /** Persist the read-back phase before making a write so connection failures cannot replay it. */
    public function advance(array $row,array &$plan):void
    {
        $company=(int)$row['company_id'];$sale=&$plan['sale'];$line=&$plan['lines'][0];
        $requested=(bool)$sale['active'];$provider=$sale['provider'];
        $amazonReadback=$provider==='amazontr'&&$line['state']==='sending';
        $result=static function(string $state,string $message)use(&$line,$sale):void{
            $line['state']=$state;
            $line['message']=$message;
            $line['details']=[['kind'=>'sale','sku'=>$sale['sku'],'state'=>$state,'message'=>$message]];
        };
        // An archive write resets the offer's stock and price. Only read back previously sent requests.
        if($provider===self::HIDDEN_PROVIDER&&$line['state']!=='sending'){
            $result('failed','Trendyol satış durumu bu ekrandan değiştirilemiyor.');return;
        }
        $age=time()-(int)($row['created']/1000000);
        if($line['state']==='sending'&&time()>($sale['verifyUntil']??0)){
            $result('uncertain','Pazaryeri son durumu doğrulanamadı.');return;
        }
        $actor=MarketplaceStockPolicy::activeOperator($this->db,$company,(int)$row['actor_id']);
        if(!$this->enabled($company)||($provider==='pazarama'&&!MarketplaceStockJob::pazaramaEnabled($this->db,$this->pilot,$company))
            ||!$actor
            ||$age>5400||MarketplaceStockJob::connectionVersion($this->db,$company,$provider)!==$sale['connectionVersion']){
            $result($line['state']==='waiting'?'failed':'uncertain','Mağaza, bağlantı veya gönderim yetkisi değişti.');return;
        }
        try{
            $rowNow=$this->listings($company,$row['card_key'],$sale['key'],MarketplaceStockJob::CHANNELS[$provider])[0]??null;
            if(!$rowNow||$rowNow['remote_id']!==$sale['remoteId']||$rowNow['sku']!==$sale['sku'])
                throw new \DomainException('İlanın stok kartı eşleşmesi değişti.');
            $vault=$this->vault??new IntegrationVault($this->db,dirname(__DIR__).'/storage/backup.key');
            $config=MarketplaceStockJob::configuration($this->db,$vault,$company,$provider);
            if(!$config||empty($config['enabled']))throw new \DomainException('Pazaryeri bağlantısı etkin değil.');
            $gateway=$this->gateway?($this->gateway)($provider):MarketplaceStockJob::gateway($provider,$this->db,$company);
            $deadline=time()+12;
            if(isset($sale['receipt'])&&$gateway instanceof TrendyolStockGateway){
                $batch=$gateway->saleReceipt($config,$sale['receipt'],$sale['remoteId'],$requested,$deadline);
                if($batch==='pending')return;
                if($batch==='failed'){$result('failed','Trendyol satış durumu değişikliğini reddetti.');return;}
            }
            if(isset($sale['receipt'])&&$gateway instanceof N11StockGateway){
                $batch=$gateway->saleReceipt($config,$sale['receipt'],$deadline);
                if($batch==='pending')return;
                if($batch==='failed'){$result('failed','n11 satış durumu değişikliğini reddetti.');return;}
            }
            $remote=match(true){
                $gateway instanceof AmazonTurkeyStockGateway=>$gateway->readSale($config,$sale['sku'],$deadline),
                $gateway instanceof PazaramaStockGateway=>$gateway->read($config,$sale['sku'],$deadline,$sale['remoteId'],includeClosed:true),
                default=>MarketplaceStockJob::read($gateway,$config,$sale['sku'],$sale['remoteId'],$deadline),
            };
            if(($remote['merchantSku']??null)!==$sale['sku']||!in_array($sale['remoteId'],$remote['remoteIds']??[],true))
                throw new \DomainException('Pazaryerindeki ilan kimliği doğrulanamadı.');
            $verified=$gateway instanceof N11StockGateway&&!$requested
                ?($remote['listingStatus']??null)==='Suspended'
                :($remote['saleActive']??null)===$requested;
            if($gateway instanceof PazaramaStockGateway)
                $verified=$verified&&($remote['productStatus']??null)===($requested?1:10);
            $closure=null;
            if($gateway instanceof AmazonTurkeyStockGateway){
                $snapshot=AmazonTurkeyStockGateway::saleSnapshot($remote);
                $end=$remote['offerEndDate']??null;
                if($amazonReadback){
                    if(($sale['amazonBefore']??null)!==$snapshot){
                        $result('uncertain','Amazon Türkiye ilanı, stok veya fiyatı işlem sırasında değişti. Güncel ilanı kontrol edin.');return;
                    }
                    if(!$requested&&$end!==null&&$end!==($sale['amazonEndDate']??null)){
                        $result('uncertain','Amazon Türkiye teklif bitiş tarihi gönderilen tarihle uyuşmuyor.');return;
                    }
                }
                $verified=$verified&&($requested?$end===null:($end!==null&&$end<gmdate('Y-m-d')));
                if($verified&&$amazonReadback&&!isset($sale['receipt'])){
                    $result('uncertain','Amazon Türkiye satış durumu değişti ancak gönderim belgesi doğrulanamadı.');return;
                }
                if(!$verified&&!$amazonReadback){
                    $sale['amazonBefore']=$snapshot;
                    if($requested)$closure=$this->amazonClosure($row,$sale);
                    else $sale['amazonEndDate']=AmazonTurkeyStockGateway::closeDate();
                }
            }
            if($verified){
                if(isset($sale['before'])&&$sale['before']!==self::terms($remote)){
                    $result('uncertain','Satış durumu değişti ancak stok veya fiyat farklı. Güncel ilanı kontrol edin.');return;
                }
                $evidence=json_decode($rowNow['evidence'],true);
                if(is_array($evidence)&&(($evidence['saleActive']??null)!==(int)$requested||$provider==='pazarama')){
                    $before=$evidence;
                    $evidence['saleActive']=(int)$requested;
                    if($requested&&($before['saleActive']??null)===0&&(new UpcomingPayoutStore($this->db))->fiesta()===$company){
                        // Wait for a fresh catalogue quantity after the seller confirms reopening.
                        $evidence['openingCheckUntil']=time()+7200;
                    }
                    $observed=$rowNow['observed_at'];
                    if($provider==='pazarama'){
                        unset($evidence['pazaramaSaleCheckedAt']);
                        // Only refresh the observation if the approved read also confirmed this exact stock snapshot.
                        if($requested&&$rowNow['source_quantity']!==null&&(int)$rowNow['source_quantity']===$remote['quantity']){
                            $observed=gmdate('Y-m-d\TH:i:s\Z');
                            $evidence['pazaramaSaleCheckedAt']=$observed;
                        }
                    }
                    $updated=$this->db->run('UPDATE inventory_listings SET evidence=?,observed_at=? WHERE company_id=? AND provider=? AND listing_key=? AND evidence=? AND observed_at=?',
                        [json_encode($evidence,JSON_THROW_ON_ERROR),$observed,$company,MarketplaceStockJob::CHANNELS[$provider],$sale['key'],$rowNow['evidence'],$rowNow['observed_at']]);
                    if($updated->rowCount()===1&&$rowNow['provider']===MarketplaceStockJob::CHANNELS[$provider]){
                        $sent=($sale['operatorSent']??false)===true||isset($sale['receipt']);
                        (new MarketplaceCatalogChanges($this->db))->sale($company,$rowNow,$before,$requested,$sent,$sent?$actor['name']:null);
                    }
                }
                $result('succeeded',$requested?'Satışa açık olduğu doğrulandı.':'Satışa kapalı olduğu doğrulandı.');return;
            }
            if($line['state']==='sending')return;
            if($requested&&(($remote['quantity']??0)<1||($remote['salePriceCents']??0)<1))
                throw new \DomainException('Satışa açmak için pazaryerinde stok ve fiyat bulunmalı.');
            if($gateway instanceof PazaramaStockGateway||$gateway instanceof N11StockGateway){
                if(($remote['saleActive']??null)!==!$requested||($remote['salePriceCents']??0)<1||!is_int($remote['quantity']??null))
                    throw new \DomainException('Satış durumu, fiyat veya stok doğrulanamadı.');
                $sale['before']=self::terms($remote);
            }
            if($gateway instanceof HepsiburadaStockGateway){
                $catalog=HepsiburadaStockIdentity::catalogSku($rowNow);
                if(!$catalog||($remote['hepsiburadaSku']??null)!==$catalog)throw new \DomainException('Hepsiburada katalog kodu doğrulanamadı.');
                $code=$this->db->mysql()?"JSON_UNQUOTE(JSON_EXTRACT(evidence,'$.sourceCatalogId'))":"JSON_EXTRACT(evidence,'$.sourceCatalogId')";
                $matches=$this->db->all("SELECT listing_key FROM inventory_listings WHERE company_id=? AND provider=? AND $code=?",
                    [$company,$line['provider'],$catalog]);
                if(count($matches)!==1||$matches[0]['listing_key']!==$sale['key'])throw new \DomainException('Hepsiburada kodunun tek ilana bağlı olduğu doğrulanamadı.');
            }
            if(MarketplaceStockJob::connectionVersion($this->db,$company,$provider)!==$sale['connectionVersion'])
                throw new \DomainException('Pazaryeri bağlantısı değişti.');
            $result('sending','Pazaryeri sonucu doğrulanıyor.');
            $sale['verifyUntil']=time()+self::VERIFY_SECONDS;
            $this->db->run('UPDATE marketplace_listing_transfers SET payload=?,due=? WHERE company_id=? AND request_id=? AND done=0',
                [json_encode($plan,JSON_THROW_ON_ERROR),time()+5,$company,$row['request_id']]);
            try{
                $receipt=$gateway instanceof AmazonTurkeyStockGateway
                    ?$gateway->switchSale($config,$remote,$requested,$deadline,$closure,$sale['amazonEndDate']??null)
                    :$gateway->switchSale($config,$remote,$requested,$deadline);
            }catch(MarketplaceStockFailure $error){
                if(!$error->writeDeferred)throw $error;
                unset($sale['before'],$sale['verifyUntil'],$sale['amazonBefore'],$sale['amazonEndDate']);
                $result($age<self::VERIFY_SECONDS?'waiting':'failed','Gönderim sırası bekleniyor.');return;
            }catch(\DomainException $error){
                $result('failed',$error->getMessage());return;
            }
            $sale['operatorSent']=true;
            if($receipt!==null)$sale['receipt']=$receipt;
        }catch(MarketplaceStockFailure $error){
            if($error->uncertain||$line['state']==='sending'&&$error->retryable)return;
            if($amazonReadback){
                $result('uncertain','Amazon Türkiye satış durumu, stok ve fiyatı yeniden doğrulanamadı.');return;
            }
            if($line['state']==='waiting'&&$error->retryable&&$age<self::VERIFY_SECONDS){
                // A lookup failed before any write. Retry only that lookup.
                $result('waiting','Pazaryeri ilanı yeniden kontrol edilecek.');return;
            }
            $result('failed',$error->httpStatus===403?'Bağlantı bu işlem için yetki vermiyor.':'Pazaryeri işlemi tamamlanamadı.');
        }catch(\DomainException|\OutOfBoundsException $error){
            $result($line['state']==='sending'?'uncertain':'failed',$error->getMessage());
        }
    }

    /** Only the last completed action on this exact seller connection and listing can authorize reopening. */
    private function amazonClosure(array $row,array $sale):?array
    {
        $provider="JSON_EXTRACT(payload,'$.sale.provider')";
        $key="JSON_EXTRACT(payload,'$.sale.key')";
        if($this->db->mysql()){
            $provider="JSON_UNQUOTE($provider)";
            $key="JSON_UNQUOTE($key)";
        }
        $previous=$this->db->one("SELECT payload FROM marketplace_listing_transfers
            WHERE company_id=? AND card_key=? AND done=1 AND created<? AND $provider='amazontr' AND $key=?
            ORDER BY created DESC,request_id DESC LIMIT 1",[$row['company_id'],$row['card_key'],$row['created'],$sale['key']]);
        if(!$previous)return null;
        $plan=json_decode($previous['payload'],true,64,JSON_THROW_ON_ERROR);
        $close=$plan['sale']??null;
        if(!is_array($close)||($plan['lines'][0]['state']??null)!=='succeeded'||($close['active']??null)!==false)return null;
        foreach(['key','provider','sku','remoteId','connectionVersion'] as $field){
            if(($close[$field]??null)!==$sale[$field])return null;
        }
        return $close;
    }

    private static function terms(array $remote):array
    {
        return [$remote['quantity']??null,$remote['salePriceCents']??null,$remote['listPriceCents']??null];
    }

    private function connected(int $company,string $provider):bool
    {
        if($provider==='pazarama'&&!MarketplaceStockJob::pazaramaEnabled($this->db,$this->pilot,$company))return false;
        if(isset(MarketplaceStockJob::DIRECT_WRITES[$provider])){
            $connection=(new DirectMarketplaceStore($this->db))->read($company,$provider);
            return MarketplaceStockJob::directWriteEnabled($provider,$connection['fields']??[]);
        }
        $vault=$this->vault??new IntegrationVault($this->db,dirname(__DIR__).'/storage/backup.key');
        return !empty($vault->get($company,$provider)['enabled']);
    }

    private function requireCard(int $company,string $card):void
    {
        if(!$this->enabled($company))throw new \OutOfBoundsException('Bu mağazada satış durumu işlemleri etkin değil.');
        if(!preg_match('/^[a-f0-9]{64}$/D',$card))throw new \InvalidArgumentException('Stok kartı geçersiz.');
        (new InventoryStock($this->db))->product($company,$card);
        (new InventoryVisibility($this->db))->requireVisible($company,$card);
    }

    private function pending(int $company,string $card):bool
    {
        return (new MarketplaceListingTransfers($this->db))->installed()&&(bool)$this->db->one(
            'SELECT 1 FROM marketplace_listing_transfers WHERE company_id=? AND card_key=? AND done=0 LIMIT 1',[$company,$card]);
    }

    private function listings(int $company,string $card,?string $target=null,?string $provider=null):array
    {
        $key=InventoryStockCard::productKeySql($this->db,'l');
        return $this->db->all("SELECT l.listing_key,l.provider,l.sku,l.remote_id,l.evidence,l.observed_at,l.source_quantity FROM inventory_listings l
            WHERE l.company_id=? AND $key=? AND l.remote_id NOT LIKE 'order-sku:%'"
            .($target===null?' ORDER BY l.provider,l.sku,l.listing_key':' AND l.listing_key=? AND l.provider=?'),$target===null?[$company,$card]:[$company,$card,$target,$provider]);
    }
}

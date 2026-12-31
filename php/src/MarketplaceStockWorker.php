<?php
declare(strict_types=1);
namespace Omnigo;

/** At most one leased stock write per tenant; ambiguous submissions are never blindly retried. */
final class MarketplaceStockWorker
{
    private ?bool $submissionTiming=null;
    private ?string $legacyKeySql=null;
    private const READBACK_RETRY=1800;
    private const READBACK_RETENTION=7*86400;

    public function __construct(private Database $db,private MarketplaceStockPolicy $policy,private MarketplaceStockGateway $gateway,private \Closure $configuration,private ?MarketplaceStockPilot $pilot=null,private ?\Closure $pilotGateway=null){}

    /** Mirror MarketplaceStockJob::origin for pilot:<provider>:<id> and legacy Hepsiburada jobs. */
    private static function providerSql(string $alias):string
    {
        $tail="SUBSTR($alias.request_id,7)";
        return "CASE WHEN $alias.request_id LIKE 'pilot:%' THEN SUBSTR($tail,1,INSTR($tail,':')-1) ELSE 'hepsiburada' END";
    }

    private static function submissionKey(int $company,string $request):string
    {
        return 'stock_sent:'.substr(hash('sha256',$company.':'.$request),0,52);
    }

    private function submissionKeySql():string
    {
        if($this->db->mysql()){
            return "CONCAT('stock_sent:',LEFT(SHA2(CONCAT(q.company_id,':',q.request_id),256),52))";
        }
        $this->db->pdo->sqliteCreateFunction('stock_submission_key',self::submissionKey(...),2);
        return 'stock_submission_key(q.company_id,q.request_id)';
    }

    public function tick(int $deadline):bool
    {
        if(time()+3>=$deadline)return false;
        $job=TransactionRetry::run($this->db,function(){
            $now=time();
            $this->submissionTiming??=MarketplaceStockSchema::hasSubmissionTiming($this->db);
            $cutoff=$now-self::READBACK_RETENTION;
            $join=$extra='';
            $submitted='q.submitted_at';
            if(!$this->submissionTiming){
                $key=$this->legacyKeySql??=$this->submissionKeySql();
                $join="LEFT JOIN application_preferences sent ON sent.preference_key=$key";
                $extra=',sent.updated AS submitted_at';
                $submitted='sent.updated';
            }
            $recent="($submitted>=$cutoff OR ($submitted IS NULL AND q.created>=?))";
            $channel=self::providerSql('q');
            $providerReady='';
            if(IntegrationImportSchema::tableAvailable($this->db,'provider_request_gates','company_id')){
                // A local cooldown is not a failed API attempt. Pazarama gates writes only.
                $providerReady="AND NOT EXISTS (SELECT 1 FROM provider_request_gates g
                    WHERE g.company_id=q.company_id AND g.provider=($channel)
                    AND (g.provider IN ('koctas','pttavm','idefix','teknosa','mediamarkt','amazontr','ciceksepeti')
                         OR (g.provider='pazarama' AND q.state='queued'))
                    AND (g.lease_until>$now OR g.retry_until>$now))";
            }
            // The listing key hashes only the remote ID, which may be shared across marketplaces.
            $sameProvider=self::providerSql('newer').'='.self::providerSql('q');
            // Reconcile due receipts before opening the next cooldown on a throttled channel.
            $protected=FiestaParasutCards::protectedStock($this->db,4)?"AND (q.company_id<>4 OR q.state<>'queued')":'';
            $job=$this->db->one("SELECT q.*$extra FROM marketplace_stock_requests q $join WHERE q.next_run<=? AND q.lease_until<=? $providerReady $protected
                AND NOT EXISTS (SELECT 1 FROM marketplace_stock_requests busy
                    WHERE busy.company_id=q.company_id AND busy.lease_until>$now)
                AND (q.state IN ('queued','sending','accepted') OR
                    (q.state='uncertain' AND (q.receipt_id IS NOT NULL OR q.next_run>0) AND $recent
                    AND NOT EXISTS (SELECT 1 FROM marketplace_stock_requests newer
                        WHERE newer.company_id=q.company_id AND newer.listing_key=q.listing_key
                        AND newer.request_id<>q.request_id AND newer.created>=q.created AND $sameProvider)))
                ORDER BY CASE WHEN q.state='uncertain' THEN 2
                    WHEN q.state='queued' AND ($channel) IN ('koctas','teknosa','mediamarkt','amazontr','ciceksepeti') THEN 1
                    ELSE 0 END,q.next_run,q.created,q.request_id LIMIT 1",
                [$now,$now,gmdate('c',$cutoff)]);
            if(!$job)return null;
            $company=(int)$job['company_id'];$this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);
            if($this->db->one("SELECT request_id FROM marketplace_stock_requests WHERE company_id=? AND lease_until>?",[$company,time()]))return null;
            $token=bin2hex(random_bytes(16));
            // A worker waiting for the company lock must not claim a now-completed request.
            $changed=$this->db->run("UPDATE marketplace_stock_requests SET lease_until=?,lease_token=?
                WHERE company_id=? AND request_id=? AND lease_until<=? AND state=? AND next_run=?",
                [time()+65,$token,$company,$job['request_id'],time(),$job['state'],$job['next_run']]);
            if($changed->rowCount()!==1)return null;
            return [...$job,'lease_token'=>$token];
        });
        if(!$job)return false;
        $company=(int)$job['company_id'];$state=$job['state'];$posting=false;
        try{
            $origin=MarketplaceStockJob::origin($job['request_id']);
            $provider=$origin??'hepsiburada';
            $submittedAt=(int)($job['submitted_at']??strtotime($job['created']));
            $readbackWindow=match($provider){'pazarama'=>14400,'ciceksepeti'=>16200,default=>900};
            $pollDelay=isset(MarketplaceStockJob::DIRECT_WRITES[$provider])?60:15;
            $this->validate($job,$origin);
            $configuration=($this->configuration)($company,$provider);
            if(!is_array($configuration)||empty($configuration['enabled']))throw new \DomainException('Pazaryeri bağlantısı kapalı; stok gönderilmedi.');
            $gateway=$origin===null?$this->gateway:($this->pilotGateway?($this->pilotGateway)($provider):MarketplaceStockJob::gateway($provider,$this->db,$company));
            if($state==='queued'){
                if(IdefixStockGrant::automatic($job['request_id']))$configuration['_requireOpenListing']=true;
                $commonPazarama=$provider==='pazarama'&&preg_match('/^pilot:pazarama:(?:sync|edit)-/D',$job['request_id']);
                $automatic=$this->automatic($job);
                // Only an internal, still-current sync revision can be renewed on live evidence.
                if(!$automatic&&strtotime($job['created'])<time()-($commonPazarama?3600:900))
                    throw new \DomainException('Stok gönderim onayı zaman aşımına uğradı. Güncel adetle yeniden deneyin.');
                $this->requireCurrentCommonStock($company,$job);
                $listing=MarketplaceStockJob::read($gateway,$configuration,$job['sku'],$job['remote_id'],$deadline);$this->identity($job,$listing);
                if($origin!==null&&($listing['saleActive']??null)!==true&&!($provider==='koctas'&&($listing['writeEligible']??false)===true))throw new \DomainException('Pazaryerinde ilan satışa açık olarak doğrulanamadı.');
                // The channel may have restored this exact reservation while the job was queued.
                if($automatic&&(int)$job['quantity']>(int)$job['source_quantity']
                    &&$this->matchesQuantity($provider,$listing,(int)$job['quantity'])){
                    $this->finish($job,'succeeded');
                    return true;
                }
                if($listing['quantity']!==(int)$job['source_quantity'])throw new \DomainException('Pazaryeri stoğu onaydan sonra değişti. Yeni değer gönderilmedi; güncel stoğu kontrol edin.');
                if($this->matchesQuantity($provider,$listing,(int)$job['quantity'])){$this->finish($job,'succeeded');return true;}
                // Commit sending before I/O. A crash after this point resumes with readback only.
                $this->validate($job,$origin);
                $this->requireCurrentCommonStock($company,$job);
                if(IdefixStockGrant::automatic($job['request_id'])&&empty($configuration['_idefixWriteApproved'])){
                    if(!IdefixStockGrant::approved($this->db,$company))throw new \DomainException('İdefix stok gönderim yetkisi doğrulanamadı.');
                    $configuration['_idefixWriteApproved']=true;
                }
                FiestaParasutCards::requireLegacyWrites($this->db,$company);
                $this->update($job,['state'=>'sending','submitted_at'=>time(),'error'=>null]);$state='sending';
                $posting=true;$receipt=$gateway->submit($configuration,$listing,(int)$job['quantity'],$deadline);$posting=false;
                $this->update($job,['state'=>'accepted','receipt_id'=>$receipt,'next_run'=>time()+(match($provider){'ciceksepeti'=>600,'mediamarkt'=>60,default=>5}),'attempts'=>0,'error'=>null]);return true;
            }
            if($state==='accepted'){
                // Trendyol retains a stock batch result for four hours. An older
                // accepted request can still be reconciled against the exact variant.
                $receiptExpired=$provider==='trendyol'&&!empty($job['receipt_id'])&&$submittedAt<=time()-14400;
                $status=$receiptExpired?'done':$gateway->status($configuration,(string)$job['receipt_id'],$deadline);
                if($status==='failed'){$this->finish($job,'failed','Pazaryeri stok güncellemesini reddetti. Mağaza panelinden kontrol edin.');return true;}
                if($status!=='done'){
                    if($submittedAt<=time()-$readbackWindow){$this->finish($job,'uncertain','Pazaryeri sonucu henüz kesinleşmedi. Yeniden dene yalnız önceki talebin sonucunu kontrol eder; ikinci gönderim yapılmaz.');return true;}
                    $this->update($job,['next_run'=>time()+$pollDelay]);return true;
                }
            }
            $readStarted=time();
            $listing=MarketplaceStockJob::read($gateway,$configuration,$job['sku'],$job['remote_id'],$deadline);$this->identity($job,$listing);
            if($this->matchesQuantity($provider,$listing,(int)$job['quantity']))$this->finish($job,'succeeded',readStarted:$readStarted);
            elseif($state==='uncertain')$this->finish($job,'uncertain','Pazaryeri adedi henüz eşleşmiyor. Sonuç arka planda yeniden okunacak.');
            elseif($origin!==null&&$state==='accepted'&&$submittedAt>time()-$readbackWindow){
                // The marketplace job may complete before its catalog exposes the new stock.
                $attempt=(int)$job['attempts']+1;
                $message=$provider==='amazontr'&&($listing['configuredQuantity']??null)===(int)$job['quantity']
                    ?'Amazon stok adedini kaydetti. Satışa sunulan adet henüz eşleşmiyor.'
                    :'Pazaryerinin güncel katalog adedi bekleniyor.';
                $this->update($job,['attempts'=>$attempt,'next_run'=>time()+max($pollDelay,min(120,15*(2**min($attempt,3)))),'error'=>$message]);
            }else $this->finish($job,$state==='sending'||$origin!==null?'uncertain':'failed','Güncel pazaryeri stoğu: '.$listing['quantity'].' adet. Gönderim sonucu beklenen adetle eşleşmedi; tekrar gönderilmedi.');
        }catch(MarketplaceStockFailure $error){
            if($posting&&$error->writeDeferred){
                // The provider gate did not let this request reach the write endpoint.
                $this->update($job,['state'=>'queued','submitted_at'=>null,'next_run'=>time()+$error->retryAfter,
                    'error'=>'Pazaryeri gönderim aralığı bekleniyor.']);
            }
            elseif($state==='queued'&&$this->automatic($job)&&$error->retryable){
                $attempt=(int)$job['attempts']+1;
                $this->update($job,['attempts'=>$attempt,'next_run'=>time()+max($error->retryAfter,min(900,30*(2**min($attempt,5)))),
                    'error'=>'Bağlantı bekleniyor. Güncel stok doğrulandıktan sonra otomatik yeniden denenecek.']);
            }
            elseif($state==='uncertain')$this->update($job,['next_run'=>time()+max(self::READBACK_RETRY,$error->retryAfter)]);
            elseif($origin!==null&&$state==='sending'&&!$posting&&!$error->retryable)$this->finish($job,'uncertain','Gönderim sonucu pazaryerinden doğrulanamadı; arka planda yeniden okunacak.');
            elseif($error->uncertain||($state==='sending'&&!$error->retryable))$this->update($job,['state'=>'sending','next_run'=>time()+15,'error'=>'Gönderim yanıtı kesinleşmedi; yalnız pazaryeri adedi kontrol ediliyor.']);
            elseif($provider==='trendyol'&&$state==='accepted'&&$submittedAt>time()-$readbackWindow
                &&in_array($error->httpStatus,[null,404],true)){
                $this->update($job,['attempts'=>(int)$job['attempts']+1,'next_run'=>time()+30,
                    'error'=>'Trendyol işlem sonucunu henüz göstermiyor. Gönderim tekrarlanmadan kontrol ediliyor.']);
            }
            elseif($error->retryable&&(int)$job['attempts']<5)$this->update($job,['state'=>$state==='sending'&&$posting?'queued':$state,'attempts'=>(int)$job['attempts']+1,'next_run'=>time()+max($error->retryAfter,min(600,15*(2**(int)$job['attempts']))),'error'=>'Pazaryeri geçici olarak yanıt vermiyor. Kontrollü yeniden deneme bekleniyor.']);
            else $this->finish($job,in_array($state,['sending','accepted'],true)?'uncertain':'failed','Pazaryeri yanıtı doğrulanamadı. Yeniden denemede önce eski talep kontrol edilir.');
        }catch(\DomainException|\OutOfBoundsException|\InvalidArgumentException $error){$this->finish($job,in_array($state,['sending','accepted','uncertain'],true)?'uncertain':'failed',$error->getMessage());}
        catch(\Throwable $error){$this->finish($job,in_array($state,['sending','accepted','uncertain'],true)?'uncertain':'failed','Stok işlemi güvenle tamamlanamadı; sonuç yeniden kontrol edilecek.');error_log('Omnigo pazaryeri stok görevi: '.get_class($error));}
        finally{$this->db->run('UPDATE marketplace_stock_requests SET lease_until=0,lease_token=NULL WHERE company_id=? AND request_id=? AND lease_token=?',[$company,$job['request_id'],$job['lease_token']]);}
        return true;
    }

    public function pazaramaWait(int $deadline): ?int
    {
        $now=time();
        if($deadline-$now<=6||!IntegrationImportSchema::tableAvailable($this->db,'provider_request_gates','company_id'))return null;
        $next=null;
        $rows=$this->db->all("SELECT MIN(q.next_run) AS due,g.retry_until,g.lease_until
            FROM marketplace_stock_requests q LEFT JOIN provider_request_gates g
            ON g.company_id=q.company_id AND g.provider='pazarama'
            WHERE q.state='queued' AND q.request_id LIKE 'pilot:pazarama:%' AND q.lease_until<=?
            GROUP BY q.company_id,g.retry_until,g.lease_until",[$now]);
        foreach($rows as $row){
            $due=max((int)$row['due'],(int)$row['retry_until'],(int)$row['lease_until']);
            $next=$next===null?$due:min($next,$due);
        }
        $delay=$next===null?0:$next-$now;
        return $delay>0&&$delay<=10&&$deadline-$next>6?$delay:null;
    }

    private function automatic(array $job): bool
    {
        return preg_match('/^pilot:[a-z0-9]+:sync-[a-f0-9]{24}-[a-f0-9]{16}$/D',$job['request_id'])===1;
    }

    private function requireCurrentCommonStock(int $company,array $job): void
    {
        if(str_starts_with($job['request_id'],'pilot:idefix:init-')){
            if(!IdefixStockGrant::automatic($job['request_id'])||!IdefixStockReconcile::currentWrite($this->db,$company,$job))
                throw new \DomainException('İdefix başlangıç stoğu değişti. Gönderim durduruldu.');
            return;
        }
        $common=new InventoryCommonStock($this->db);
        $automatic=$this->automatic($job);
        $enabled=$common->enabled($company);
        if(!$automatic&&!$enabled)return;
        if($enabled&&$common->currentWrite($company,$job))return;
        if($automatic&&$enabled){
            $pending=$common->pending($company,$job['product_key']);
            if($pending&&str_contains($job['request_id'],':sync-'.$pending['revision'].'-')
                &&(int)$pending['next_run']!==PHP_INT_MAX)
                throw new MarketplaceStockFailure(retryable:true,retryAfter:90);
        }
        throw new \DomainException('Kaynak pazaryeri stoğu yeniden doğrulanacak.');
    }
    private function matchesQuantity(string $provider,array $listing,int $quantity):bool
    {
        return $listing['quantity']===$quantity&&($provider!=='amazontr'||($listing['configuredQuantity']??null)===$quantity);
    }

    private function validate(array $job,?string $origin):void
    {
        $company=(int)$job['company_id'];
        $enabled=$origin===null?$this->policy->enabled($company):($this->pilot&&MarketplaceStockJob::allowed($this->db,$this->pilot,$company));
        if($origin==='pazarama'&&(!$this->pilot||!MarketplaceStockJob::pazaramaEnabled($this->db,$this->pilot,$company)))$enabled=false;
        if(!$enabled)throw new \DomainException('Pazaryeri yönetimi kapatıldı; yeni stok gönderilmedi.');
        if(!MarketplaceStockPolicy::activeOperator($this->db,$company,(int)$job['actor_id']))throw new \DomainException('İşlemi onaylayan hesap artık yetkili değil.');
        $provider=$origin??'hepsiburada';
        $version=MarketplaceStockJob::connectionVersion($this->db,$company,$provider);
        if($version!==(int)$job['connection_version'])throw new \DomainException('Mağaza bağlantısı değişti. Önce yeni bağlantıyı kontrol edin.');
        $columns=$origin==='hepsiburada'?'remote_id,sku,listing_key,evidence':'remote_id,sku';
        $listing=$this->db->one("SELECT $columns FROM inventory_listings WHERE company_id=? AND product_key=? AND listing_key=? AND provider=?",[$company,$job['product_key'],$job['listing_key'],MarketplaceStockJob::CHANNELS[$provider]]);
        $destination=$listing&&$origin==='hepsiburada'?HepsiburadaStockIdentity::catalogSku($listing):($listing['remote_id']??null);
        if($destination!==$job['remote_id']||$listing['sku']!==$job['sku']||$this->db->one('SELECT product_key FROM inventory_removed_products WHERE company_id=? AND product_key=?',[$company,$job['product_key']]))throw new \DomainException('Ürün eşleşmesi değişti. Stok gönderilmedi.');
        if($origin!==null&&$job['state']==='queued'){
            $confirmedZero=$provider==='pazarama'&&(new MarketplaceListingTransfers($this->db))
                ->approvedPazaramaZero($company,$job['product_key'],$job['listing_key'],(int)$job['actor_id'],$job['request_id'],(int)$job['quantity']);
            $target=(new ActiveMarketplaceListings($this->db,IdefixStockGrant::automatic($job['request_id']),$confirmedZero))->writableTarget($company,$job['product_key'],$job['listing_key'],MarketplaceStockJob::CHANNELS[$provider]);
            if($target===null&&$this->automatic($job)){
                $this->requireCurrentCommonStock($company,$job);
                throw new MarketplaceStockFailure(retryable:true,retryAfter:90);
            }
            $targetDestination=$target['catalogSku']??$target['remoteId']??null;
            if($targetDestination!==$job['remote_id']||$target['sku']!==$job['sku']||$target['provider']!==MarketplaceStockJob::CHANNELS[$origin]||$target['quantity']!==(int)$job['source_quantity'])throw new \DomainException('İlanın satış durumu, adedi veya eşleşmesi onaydan sonra değişti. Stok gönderilmedi.');
        }
    }
    private function identity(array $job,array $listing):void
    {
        $matches=MarketplaceStockJob::origin($job['request_id'])==='hepsiburada'?HepsiburadaStockIdentity::matchesRead($job,$listing):in_array($job['remote_id'],$listing['remoteIds'],true);
        if($listing['merchantSku']!==$job['sku']||!$matches)throw new \DomainException('Canlı ürün kimliği kayıtlı ürünle eşleşmiyor. Stok gönderilmedi.');
    }
    private function update(array $job,array $values):void
    {
        $legacy=!$this->submissionTiming;
        $sent=$values['submitted_at']??null;
        $clear=in_array($values['state']??null,['succeeded','failed','queued'],true);
        if($legacy)unset($values['submitted_at']);
        if(!$legacy||($sent===null&&!$clear)){
            $this->updateRequest($job,$values);
            return;
        }

        // The send marker must commit with the leased transition, before network I/O.
        $write=function()use($job,$values,$sent){
            $this->updateRequest($job,$values);
            $key=self::submissionKey((int)$job['company_id'],$job['request_id']);
            if($sent===null){
                $this->db->run('DELETE FROM application_preferences WHERE preference_key=?',[$key]);
                return;
            }
            $this->db->run("INSERT INTO application_preferences(preference_key,preference_value,version,updated)
                VALUES(?,'1',1,?)",[$key,$sent]);
        };
        if($this->db->pdo->inTransaction())$write();
        else TransactionRetry::run($this->db,$write);
    }

    private function updateRequest(array $job,array $values):void
    {
        $values['updated']=gmdate('c');$sets=implode(',',array_map(static fn($field)=>$field.'=?',array_keys($values)));
        $changed=$this->db->run('UPDATE marketplace_stock_requests SET '.$sets.' WHERE company_id=? AND request_id=? AND lease_token=?',[...array_values($values),(int)$job['company_id'],$job['request_id'],$job['lease_token']]);
        if($changed->rowCount()!==1)throw new \RuntimeException('Stok görevinin sahipliği değişti.');
    }
    private function finish(array $job,string $state,?string $error=null,?int $readStarted=null):void
    {
        if($state!=='succeeded'){
            $this->update($job,['state'=>$state,'error'=>$error,'next_run'=>$state==='uncertain'?time()+self::READBACK_RETRY:0]);
            return;
        }
        TransactionRetry::run($this->db,function()use($job,$readStarted){
            $this->update($job,['state'=>'succeeded','error'=>null,'next_run'=>0]);
            $provider=MarketplaceStockJob::origin($job['request_id'])??'hepsiburada';
            if($readStarted!==null&&!$this->automatic($job)&&!IdefixStockGrant::automatic($job['request_id'])
                &&(int)$job['source_quantity']!==(int)$job['quantity']){
                (new InventoryChangeEvents($this->db))->movement((int)$job['company_id'],hash('sha256','market-edit:'.$job['request_id']),
                    $job['product_key'],(int)$job['actor_id'],['movementKind'=>'market_edit','stockMode'=>'marketplace',
                        'stockProvider'=>MarketplaceStockJob::CHANNELS[$provider],'quantityBefore'=>(int)$job['source_quantity'],
                        'quantity'=>(int)$job['quantity'],'delta'=>(int)$job['quantity']-(int)$job['source_quantity']]);
            }
            if($readStarted!==null){
                // Do not advance catalogue freshness or change the shared stock and its ledger.
                $this->db->run('UPDATE inventory_listings SET source_quantity=? WHERE company_id=? AND provider=? AND product_key=?
                    AND listing_key=? AND sku=? AND source_quantity=? AND observed_at<?',
                    [(int)$job['quantity'],(int)$job['company_id'],MarketplaceStockJob::CHANNELS[$provider],$job['product_key'],
                     $job['listing_key'],$job['sku'],(int)$job['source_quantity'],gmdate('Y-m-d\TH:i:s',$readStarted)]);
            }
            if(!isset(MarketplaceStockJob::DIRECT_WRITES[$provider])){
                $this->db->run('UPDATE inventory_catalog_jobs SET next_run=0 WHERE company_id=? AND provider=?',[(int)$job['company_id'],$provider]);
            }
            $this->db->run('INSERT INTO audit(user_id,company_id,action,record_id,after_value,created) VALUES(?,?,?,?,?,?)',[(int)$job['actor_id'],(int)$job['company_id'],MarketplaceStockJob::CHANNELS[$provider].' stok adedi doğrulandı',0,json_encode(['productKey'=>$job['product_key'],'sku'=>$job['sku'],'quantity'=>(int)$job['quantity'],'requestId'=>$job['request_id']],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),gmdate('c')]);
        });
    }
}

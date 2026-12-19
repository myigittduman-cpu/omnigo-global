<?php
declare(strict_types=1);
namespace Omnigo;

/** Use the existing listing queue and connection. Never change price or quantity. */
final class MarketplaceListingSale
{
    private const PROVIDERS=['hepsiburada','pttavm','trendyol'];
    private const VERIFY_SECONDS=600;

    public function __construct(private Database $db,private MarketplaceStockPilot $pilot,private ?IntegrationVault $vault=null,private ?\Closure $gateway=null){}

    public function enabled(int $company): bool
    {
        return InventoryWorkflow::enabled($this->db,$company)&&MarketplaceStockJob::allowed($this->db,$this->pilot,$company);
    }

    public function offers(int $company,string $card,?string $request=null):array
    {
        $this->requireCard($company,$card);
        $pending=$this->pending($company,$card);
        $labelToProvider=array_flip(MarketplaceStockJob::CHANNELS);
        $connections=[];
        $offers=[];
        foreach($this->listings($company,$card) as $listing){
            $provider=$labelToProvider[$listing['provider']]??'';
            $evidence=json_decode($listing['evidence'],true)?:[];
            // Showing a catalog row never promises the seller's permission to modify it.
            $supported=in_array($provider,self::PROVIDERS,true);
            $connected=$supported&&($connections[$provider]??=$this->connected($company,$provider));
            $variant=$provider==='pttavm'&&(!empty($evidence['stockHasVariants'])||empty($evidence['stockBarcode']));
            $sale=$evidence['saleActive']??null;
            $offers[]=['key'=>$listing['listing_key'],'provider'=>$listing['provider'],'sku'=>$listing['sku'],
                'active'=>$sale===1||$sale===true?true:($sale===0||$sale===false?false:null),
                'writable'=>$connected&&!$variant&&!$pending,
                'reason'=>$pending?'Bu ürünün önceki aktarımı sürüyor.':(!$supported?'Satıcı panelinden yönetilir.':
                    ($variant?'PttAVM varyantlı ilanı veya barkodu doğrulanamadı.':(!$connected?'Bağlantı etkin değil.':'')))];
        }
        $status=null;
        if($request!==null){
            $row=(new MarketplaceListingTransfers($this->db))->installed()?$this->db->one(
                'SELECT payload,done FROM marketplace_listing_transfers WHERE company_id=? AND card_key=? AND request_id=?',[$company,$card,$request]):null;
            $plan=json_decode($row['payload']??'null',true)??[];
            if(!isset($plan['sale']))throw new \OutOfBoundsException('Satış durumu işlemi bulunamadı.');
            $status=['done'=>(bool)$row['done'],'listingKey'=>$plan['sale']['key'],'active'=>$plan['sale']['active'],
                'state'=>$plan['lines'][0]['state'],'message'=>$plan['lines'][0]['message']??''];
        }
        return ['offers'=>$offers,'pending'=>$pending,'status'=>$status];
    }

    public function enqueue(int $company,string $card,array $input,array $user):array
    {
        $this->requireCard($company,$card);
        $id=$input['requestId']??null;$target=$input['listingKey']??null;$active=$input['active']??null;
        if(($input['confirmed']??false)!==true||!is_bool($active)||!is_string($id)||!preg_match('/^[a-zA-Z0-9-]{16,40}$/D',$id)
            ||!is_string($target)||!preg_match('/^[a-f0-9]{64}$/D',$target))throw new \InvalidArgumentException('İlanı ve işlem onayını kontrol edin.');
        $transfers=new MarketplaceListingTransfers($this->db);
        if(!$transfers->installed())MarketplaceListingTransfers::install($this->db);
        $retryOf=is_string($input['retryOf']??null)?$input['retryOf']:null;
        return TransactionRetry::run($this->db,function()use($company,$card,$id,$target,$active,$user,$retryOf){
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);
            $prior=$this->db->one('SELECT card_key,actor_id,payload,done FROM marketplace_listing_transfers WHERE company_id=? AND request_id=?',[$company,$id]);
            if($prior){
                $sale=json_decode($prior['payload'],true,64,JSON_THROW_ON_ERROR)['sale']??[];
                if($prior['card_key']!==$card||(int)$prior['actor_id']!==(int)$user['id']||($sale['key']??null)!==$target||($sale['active']??null)!==$active)
                    throw new \DomainException('İşlem numarası farklı bir gönderimde kullanılmış.');
                return ['requestId'=>$id,'done'=>(bool)$prior['done']];
            }
            if($this->pending($company,$card))throw new \DomainException('Bu ürünün önceki aktarımı sürüyor.');
            if($retryOf!==null){
                $original=$this->db->one('SELECT created,payload,done FROM marketplace_listing_transfers WHERE company_id=? AND card_key=? AND request_id=?',
                    [$company,$card,$retryOf]);
                $old=$original?json_decode($original['payload'],true,64,JSON_THROW_ON_ERROR):[];
                if(!$original||!$original['done']||($old['sale']['key']??null)!==$target||($old['sale']['active']??null)!==$active
                    ||($old['lines'][0]['state']??null)!=='failed')throw new \DomainException('Yeniden gönderilecek satış işlemi doğrulanamadı.');
                foreach($this->db->all('SELECT payload FROM marketplace_listing_transfers WHERE company_id=? AND card_key=? AND created>?',
                    [$company,$card,$original['created']]) as $next){
                    if((json_decode($next['payload'],true,64,JSON_THROW_ON_ERROR)['sale']['key']??null)===$target)
                        throw new \DomainException('Bu ilan için daha yeni bir satış işlemi var.');
                }
            }
            $listing=$this->listings($company,$card,$target)[0]??throw new \OutOfBoundsException('İlan bu stok kartında bulunamadı.');
            $provider=array_search($listing['provider'],MarketplaceStockJob::CHANNELS,true);
            if(!in_array($provider,self::PROVIDERS,true)||!$this->connected($company,$provider))
                throw new \DomainException('Bu pazaryerinde satış durumu mevcut bağlantıyla değiştirilemiyor.');
            $version=MarketplaceStockJob::connectionVersion($this->db,$company,$provider);
            if($version===null)throw new \DomainException('Pazaryeri bağlantısı doğrulanamadı.');
            $sale=['key'=>$target,'provider'=>$provider,'active'=>$active,'sku'=>$listing['sku'],'remoteId'=>$listing['remote_id'],'connectionVersion'=>$version];
            $plan=['sale'=>$sale,'targets'=>[],'lines'=>[['provider'=>$listing['provider'],'state'=>'waiting','hasListing'=>true,'details'=>[]]]];
            $this->db->run('INSERT INTO marketplace_listing_transfers(company_id,request_id,card_key,actor_id,payload,done,due,created)
                VALUES(?,?,?,?,?,0,0,?)',[$company,$id,$card,$user['id'],json_encode($plan,JSON_THROW_ON_ERROR),(int)(microtime(true)*1000000)]);
            return ['requestId'=>$id,'done'=>false];
        });
    }

    /** Persist the read-back phase before making a write so connection failures cannot replay it. */
    public function advance(array $row,array &$plan):void
    {
        $company=(int)$row['company_id'];$sale=&$plan['sale'];$line=&$plan['lines'][0];
        $requested=(bool)$sale['active'];$provider=$sale['provider'];
        $result=static function(string $state,string $message)use(&$line,$sale):void{
            $line['state']=$state;
            $line['message']=$message;
            $line['details']=[['kind'=>'sale','sku'=>$sale['sku'],'state'=>$state,'message'=>$message]];
        };
        $age=time()-(int)($row['created']/1000000);
        if($line['state']==='sending'&&time()>($sale['verifyUntil']??0)){
            $result('uncertain','Pazaryeri son durumu doğrulanamadı.');return;
        }
        $actor=$this->db->one('SELECT role FROM users WHERE id=?',[$row['actor_id']]);
        if(!$this->enabled($company)||($actor['role']??null)!=='admin'||!(new Security($this->db,[]))->active((int)$row['actor_id'])
            ||$age>5400||MarketplaceStockJob::connectionVersion($this->db,$company,$provider)!==$sale['connectionVersion']){
            $result($line['state']==='waiting'?'failed':'uncertain','Mağaza, bağlantı veya gönderim yetkisi değişti.');return;
        }
        try{
            $rowNow=$this->listings($company,$row['card_key'],$sale['key'])[0]??null;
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
            $remote=MarketplaceStockJob::read($gateway,$config,$sale['sku'],$sale['remoteId'],$deadline);
            if(($remote['merchantSku']??null)!==$sale['sku']||!in_array($sale['remoteId'],$remote['remoteIds']??[],true))
                throw new \DomainException('Pazaryerindeki ilan kimliği doğrulanamadı.');
            if(($remote['saleActive']??null)===$requested){
                $result('succeeded',$requested?'Satışa açık olduğu doğrulandı.':'Satışa kapalı olduğu doğrulandı.');return;
            }
            if($line['state']==='sending')return;
            if($requested&&(($remote['quantity']??0)<1||($remote['salePriceCents']??0)<1))
                throw new \DomainException('Satışa açmak için pazaryerinde stok ve fiyat bulunmalı.');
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
            $receipt=$gateway->switchSale($config,$remote,$requested,$deadline);
            if($receipt!==null)$sale['receipt']=$receipt;
        }catch(MarketplaceStockFailure $error){
            if($error->uncertain||$line['state']==='sending'&&$error->retryable)return;
            if($line['state']==='waiting'&&$error->retryable&&$age<self::VERIFY_SECONDS){
                // A lookup failed before any write. Retry only that lookup.
                $result('waiting','Pazaryeri ilanı yeniden kontrol edilecek.');return;
            }
            $result('failed',$error->httpStatus===403?'Bağlantı bu işlem için yetki vermiyor.':'Pazaryeri işlemi tamamlanamadı.');
        }catch(\DomainException|\OutOfBoundsException $error){
            $result($line['state']==='sending'?'uncertain':'failed',$error->getMessage());
        }
    }

    private function connected(int $company,string $provider):bool
    {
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

    private function listings(int $company,string $card,?string $target=null):array
    {
        $key=InventoryStockCard::productKeySql($this->db,'l');
        return $this->db->all("SELECT l.listing_key,l.provider,l.sku,l.remote_id,l.evidence FROM inventory_listings l
            WHERE l.company_id=? AND $key=? AND l.remote_id NOT LIKE 'order-sku:%'"
            .($target===null?' ORDER BY l.provider,l.sku,l.listing_key':' AND l.listing_key=?'),$target===null?[$company,$card]:[$company,$card,$target]);
    }
}

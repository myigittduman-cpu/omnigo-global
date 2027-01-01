<?php
declare(strict_types=1);
namespace Omnigo;

/** Durable per-store, per-channel, per-barcode requests. A timed-out POST is never replayed. */
final class MarketplacePublicationQueue
{
    public const PROVIDERS=['trendyol','n11','idefix','pttavm','pazarama','hepsiburada','koctas'];
    public const MATCH_PROVIDERS=['idefix','hepsiburada','koctas'];
    private const TABLE='marketplace_publications';
    private const SEND_WINDOW=1800;
    public function __construct(private Database $db,private ?\Closure $connection=null,private ?TrendyolListingPublication $gateway=null,
        private ?N11ListingPublication $n11Gateway=null,private ?IdefixListingPublication $idefixGateway=null,
        private ?PttavmListingPublication $pttavmGateway=null,private ?PazaramaListingPublication $pazaramaGateway=null,
        private ?HepsiburadaListingPublication $hepsiburadaGateway=null,private ?KoctasListingPublication $koctasGateway=null){}

    public static function install(Database $db):void
    {
        $text=$db->mysql()?'LONGTEXT':'TEXT';
        $db->run('CREATE TABLE IF NOT EXISTS '.self::TABLE." (company_id INT NOT NULL,provider VARCHAR(32) NOT NULL,barcode VARCHAR(40) NOT NULL,product_key VARCHAR(64) NOT NULL,
            actor_id INT NOT NULL,connection_version INT NOT NULL,payload $text NOT NULL,state VARCHAR(20) NOT NULL,receipt VARCHAR(100) NOT NULL,
            due BIGINT NOT NULL,created BIGINT NOT NULL,PRIMARY KEY(company_id,provider,barcode))".($db->mysql()?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':''));
    }

    public function ready():bool{return IntegrationImportSchema::tableAvailable($this->db,self::TABLE,'state');}

    public function status(int $company,string $product,string $provider='trendyol'):?array
    {
        if(!$this->ready())return null;
        $row=$this->db->one('SELECT provider,barcode,state,receipt,payload,connection_version,created FROM '.self::TABLE.
            ' WHERE company_id=? AND product_key=? AND provider=? ORDER BY created DESC LIMIT 1',[$company,$product,$provider]);
        if(!$row)return null;
        if($provider==='pttavm'){
            $item=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
            if(isset($item['_pttIssue']))$row['message']=$row['state']==='approved'
                ?'İlan satışa açık. Stok ve fiyat doğrulandı. PTT AVM marka adında uyarı verdi.'
                :$item['_pttIssue'];
        }
        if($provider==='pazarama'&&$row['state']==='waiting'){
            $data=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
            if(PublicationPendingReview::acknowledged($provider,$data,$row['receipt']))
                $row['message']='Ürün Pazarama kataloğunda bulundu. İlk onay bekleniyor.';
        }
        if($provider==='n11'&&$row['state']==='waiting'){
            $data=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
            if(!empty($data['_n11Review']['productId'])&&($data['_n11Review']['receipt']??null)===$row['receipt'])
                $row['message']='n11 ürünü aldı. Katalog onayı bekleniyor.';
        }
        if($provider==='ciceksepeti'){
            $payload=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
            if($row['state']==='waiting'){
                try{
                    $snapshot=(new PublicationPendingReview($this->db))->snapshot($company,time());
                    if($snapshot&&PublicationPendingReview::matches($snapshot,$row,$payload))
                        $row['message']='Çiçeksepeti kataloğunda barkod ve stok kodu eşleşti. Ürün onay bekliyor.';
                }catch(\Throwable $error){error_log('Publication status unavailable: '.get_class($error));}
            }
            if(isset($payload['previousReceipt']))$row['previousReceipt']=$payload['previousReceipt'];
        }
        if($provider==='hepsiburada'){
            $payload=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
            if(isset($payload['catalogSku']))$row['catalogSku']=$payload['catalogSku'];
            if(isset($payload['_hbIssue']))$row['message']=$payload['_hbIssue'];
            if($row['state']==='waiting'&&$row['receipt']!==''&&($payload['_hbAcceptedReceipt']??null)===$row['receipt']){
                $row['importAccepted']=true;
                $images=$payload['_hbValidationImages']??[];
                $notes=[];
                if(!empty($payload['_hbStaged']))$notes[]='Ön katalog eşleşmesi incelemede.';
                elseif(!empty($payload['catalogSku']))$notes[]='Katalog eşleşti. Aktif ilan, stok ve fiyat doğrulaması bekleniyor.';
                if($images)$notes[]='Görsel kontrolü gereken sıra numaraları '.implode(', ',$images).'.';
                if($notes)$row['message']=implode(' ',$notes);
            }
            if($row['state']==='rejected'&&!empty($payload['fastListing'])&&!empty($payload['_hbIssue'])&&empty($payload['_hbDenied'])&&$row['receipt']!=='')$row['canImport']=true;
            if(isset($payload['shippingReceipt']))$row['shippingReceipt']=$payload['shippingReceipt'];
        }
        if($provider==='n11'&&str_starts_with($row['barcode'],'sku#'))$row['barcode']='';
        unset($row['payload'],$row['connection_version'],$row['created']);
        return $row;
    }

    public function trendyolCategories(int $company):array
    {
        if($problem=$this->connectionStatus($company,'trendyol'))throw new \DomainException($problem);
        return ($this->gateway??new TrendyolListingPublication())->categories($this->configuration($company,'trendyol'),time()+15);
    }

    public function n11CatalogMatches(int $company,string $barcode):array
    {
        return ($this->n11Gateway??new N11ListingPublication())->catalogMatches($this->configuration($company,'n11'),$barcode,time()+16);
    }

    public function categoryFields(int $company,string $provider,string $code,?int $deadline=null):array
    {
        $until=min($deadline??PHP_INT_MAX,time()+15);
        if($provider==='trendyol')
            return ($this->gateway??new TrendyolListingPublication())->categoryFields($this->configuration($company,$provider),$code,$until);
        $gateway=match($provider){
            'hepsiburada'=>$this->hepsiburadaGateway??new HepsiburadaListingPublication(),
            'n11'=>$this->n11Gateway??new N11ListingPublication(),
            'idefix'=>$this->idefixGateway??new IdefixListingPublication(),
            'pazarama'=>$this->pazaramaGateway??new PazaramaListingPublication(),
            default=>throw new \InvalidArgumentException('Pazaryeri özellik listesi desteklenmiyor.')
        };
        $config=$this->configuration($company,$provider);
        $fields=[];
        foreach($gateway->categoryFields($config,$code,$until) as $rule){
            $id=$rule['attributeId']??$rule['id']??null;
            $required=$rule['isMandatory']??$rule['required']??$rule['isRequired']??$rule['mandatory']??null;
            if(!is_scalar($id)||!is_bool($required))throw new MarketplaceStockFailure();
            $options=[];
            foreach($rule['attributeValues']??[] as $option){
                if(!is_scalar($option['id']??null))throw new MarketplaceStockFailure();
                $options[]=['id'=>(string)$option['id'],'label'=>(string)($option['name']??$option['value']??$option['id'])];
            }
            $fields[]=['id'=>(string)$id,'label'=>(string)($rule['attributeName']??$rule['attributeTitle']??$rule['name']??$id),'required'=>$required,
                'custom'=>$provider==='hepsiburada'||($rule['isCustomValue']??$rule['allowCustom']??false)===true,'options'=>$options];
        }
        return $fields;
    }

    public function trendyolCategoryValues(int $company,string $category,string $attribute,int $page):array
    {
        return ($this->gateway??new TrendyolListingPublication())->categoryValues($this->configuration($company,'trendyol'),$category,$attribute,$page,time()+15);
    }

    /** Verification is scoped to the seller, connection version and operation. */
    public function hepsiburadaVerification(int $company):array
    {
        $version=MarketplaceStockJob::connectionVersion($this->db,$company,'hepsiburada');
        $config=$version?$this->configuration($company,'hepsiburada'):[];
        $identity=HepsiburadaPublicationCheck::automatic($this->db,$company,$version??0,$config);
        if($identity===null||!$this->ready())return [];
        $evidence=HepsiburadaPublicationCheck::evidence($this->db,$company,$version,$identity);
        $agent=HepsiburadaPublicationCheck::integratorName($this->db,$company,$version,$config,trim($config['userAgent']));
        if($agent==='omnigo_dev')$evidence['integrator']=$agent;
        return $evidence;
    }

    /** Operator-confirmed catalog offer. Do not accept client-supplied gallery, seller or transport fields. */
    public function enqueueHepsiburadaOffer(int $company,string $key,int $actor,array $input):array
    {
        if(PHP_SAPI!=='cli'||($input['confirmed']??null)!==true||($input['catalogConfirmed']??null)!==true||
            !$this->ready()||(new UpcomingPayoutStore($this->db))->fiesta()!==$company)
            throw new \DomainException('Doğrulanmış katalog ürünü ve yönetici onayı gerekiyor.');
        return TransactionRetry::run($this->db,function()use($company,$key,$actor,$input){
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);
            HepsiburadaPublicationCheck::requireActor($this->db,$company,$actor);
            (new InventoryVisibility($this->db))->requireVisible($company,$key);
            if($problem=$this->connectionStatus($company,'hepsiburada'))throw new \DomainException($problem);
            $version=MarketplaceStockJob::connectionVersion($this->db,$company,'hepsiburada');
            if(!$version||$version!==($input['connectionVersion']??null))throw new \DomainException('Mağaza bağlantısı değişti.');
            $item=HepsiburadaCatalogOffer::prepare($this->db,$company,$key,$input);
            $barcode=$item['attributes']['Barcode'];
            $retry=null;
            $existing=$this->db->all("SELECT product_key,barcode,payload,state,receipt,connection_version,created FROM ".self::TABLE."
                WHERE company_id=? AND provider='hepsiburada'",[$company]);
            foreach($existing as $row){
                $saved=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
                if($row['product_key']===$key&&$row['barcode']===$barcode&&($saved['catalogSku']??null)===$item['catalogSku']&&
                    ($saved['attributes']??null)===$item['attributes']){
                    $oldProof=$saved['catalogProof']??[];
                    $proof=$item['catalogProof'];
                    $parentCorrection=empty($oldProof['sellerCatalogSku'])&&!empty($proof['sellerCatalogSku'])&&!isset($saved['_hbPrevious']);
                    // One explicit return to a rechecked variant after a rejected parent, never an automatic retry.
                    $variantCorrection=($input['reconfirmVariant']??null)===true&&!empty($oldProof['sellerCatalogSku'])&&
                        !isset($proof['sellerCatalogSku'])&&($proof['singleVariant']??null)===true&&
                        ($proof['productId']??null)===$oldProof['sellerCatalogSku']&&($proof['sellerBarcode']??null)===$barcode&&
                        $proof['checkedAt']>max((int)$row['created'],(int)($oldProof['checkedAt']??0))&&
                        !empty($saved['_hbPrevious']['receipt'])&&!isset($saved['_hbPrevious']['previous']);
                    if($row['state']!=='rejected'||empty($saved['_hbIssue'])||empty($saved['fastListing'])||!empty($saved['_hbDenied'])||
                        $row['receipt']===''||($input['rejectedReceipt']??null)!==$row['receipt']||
                        (int)$row['connection_version']!==$version||(!$parentCorrection&&!$variantCorrection))
                        return $this->status($company,$key,'hepsiburada');
                    HepsiburadaPublicationCheck::requireBinding($this->db,$company,$version,$this->configuration($company,'hepsiburada'),$saved);
                    $retry=['receipt'=>$row['receipt'],'issue'=>$saved['_hbIssue'],'created'=>(int)$row['created'],
                        'requestSku'=>$oldProof['sellerCatalogSku']??$saved['catalogSku']];
                    if($variantCorrection)$retry['previous']=$saved['_hbPrevious'];
                    continue;
                }
                if($row['product_key']===$key||$row['barcode']===$barcode||($saved['catalogSku']??null)===$item['catalogSku'])
                    throw new \DomainException('Bu ürün için daha önce bir Hepsiburada isteği oluşturuldu.');
            }
            $item=HepsiburadaPublicationCheck::bind($this->db,$company,$actor,$version,$this->configuration($company,'hepsiburada'),$item);
            $now=time();
            if($retry!==null){
                $item['_hbPrevious']=$retry;
                $changed=$this->db->run("UPDATE ".self::TABLE." SET payload=?,actor_id=?,state='queued',receipt='',due=?,created=?
                    WHERE company_id=? AND provider='hepsiburada' AND barcode=? AND product_key=? AND state='rejected'
                    AND connection_version=? AND receipt=? AND created=?",
                    [json_encode($item,JSON_THROW_ON_ERROR),$actor,$now,$now,$company,$barcode,$key,$version,$retry['receipt'],$retry['created']]);
                if($changed->rowCount()!==1)throw new \DomainException('İlanın durumu değişti. Yeniden kontrol edin.');
                return $this->status($company,$key,'hepsiburada')??throw new \RuntimeException('İlan kuyruğuna kaydedilemedi.');
            }
            $this->db->run('INSERT INTO '.self::TABLE." (company_id,provider,barcode,product_key,actor_id,connection_version,payload,state,receipt,due,created)
                VALUES (?,'hepsiburada',?,?,?,?,?,'queued','',?,?)",
                [$company,$barcode,$key,$actor,$version,json_encode($item,JSON_THROW_ON_ERROR),$now,$now]);
            return $this->status($company,$key,'hepsiburada')??throw new \RuntimeException('İlan kuyruğuna kaydedilemedi.');
        });
    }

    /** Reuse a final, failed fast listing only after an explicit full product confirmation. */
    public function importRejectedOffer(int $company,string $key,int $actor,array $input,?array $draft=null):array
    {
        if($draft!==null&&PHP_SAPI!=='cli')throw new \DomainException('Kaydedilmiş ilan taslağı gerekiyor.');
        if(!$this->ready()||($input['confirmed']??null)!==true||!is_string($input['rejectedReceipt']??null)||
            $input['rejectedReceipt']===''||(new UpcomingPayoutStore($this->db))->fiesta()!==$company||
            !MarketplaceStockJob::allowed($this->db,MarketplaceStockPilot::load(),$company))
            throw new \DomainException('Katalog reddi ve yeni ürün gönderimi için mağaza onayı gerekiyor.');
        return TransactionRetry::run($this->db,function()use($company,$key,$actor,$input,$draft){
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);
            HepsiburadaPublicationCheck::requireActor($this->db,$company,$actor);
            (new InventoryVisibility($this->db))->requireVisible($company,$key);
            if($problem=$this->connectionStatus($company,'hepsiburada'))throw new \DomainException($problem);
            $rows=$this->db->all('SELECT * FROM '.self::TABLE." WHERE company_id=? AND provider='hepsiburada' AND product_key=?".$this->db->lock(),[$company,$key]);
            $row=count($rows)===1?$rows[0]:null;
            $version=MarketplaceStockJob::connectionVersion($this->db,$company,'hepsiburada');
            if(!$row||!$version||(int)$row['connection_version']!==$version||$row['state']!=='rejected'||$row['receipt']!==$input['rejectedReceipt'])
                throw new \DomainException('İlan işlemi veya bağlantı değişti. Güncel durumu kontrol edin.');
            $previous=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
            $config=$this->configuration($company,'hepsiburada');
            HepsiburadaPublicationCheck::requireBinding($this->db,$company,$version,$config,$previous);
            $card=InventoryProductContent::product($this->db,$company,$key);
            $content=(new InventoryProductContent($this->db,new InventoryImageFile(dirname(__DIR__).'/storage/inventory-images')))->configuration($company,$key);
            if($draft===null){
                $draft=array_column($content['listingDrafts'],null,'provider')['hepsiburada']??null;
                if(!$draft||$content['version']!==($input['version']??null)||$content['variants'])
                    throw new \DomainException('Güncel, tek barkodlu Hepsiburada ilan taslağını kaydedin.');
            }
            if(!empty($content['variants']))throw new \DomainException('Bu gönderim tek barkodlu ürünleri destekliyor.');
            InventoryPublicationProfile::requireChannel($content['publicationProduct']['profile']??null,'hepsiburada',$draft);
            $fields=MarketplacePublicationImages::fields($this->db,$company,$card,'hepsiburada',$input);
            $item=HepsiburadaListingPublication::afterCatalogMiss($previous,$row['receipt'],$row['barcode'],$card,$draft,$fields);
            HepsiburadaCatalogOffer::checkSource($this->db,$company,$key,$item['attributes']);
            $item=HepsiburadaPublicationCheck::bind($this->db,$company,$actor,$version,$config,$item);
            $now=time();
            $changed=$this->db->run('UPDATE '.self::TABLE." SET payload=?,actor_id=?,state='queued',receipt='',created=?,due=?
                WHERE company_id=? AND provider='hepsiburada' AND product_key=? AND barcode=? AND state='rejected' AND connection_version=? AND receipt=? AND created=?",
                [json_encode($item,JSON_THROW_ON_ERROR),$actor,$now,$now,$company,$key,$row['barcode'],$version,$row['receipt'],$row['created']]);
            if($changed->rowCount()!==1)throw new \DomainException('Gönderim durumu değişti. İşlem tekrarlanmadı.');
            return $this->status($company,$key,'hepsiburada')??throw new \RuntimeException('Gönderim kaydı okunamadı.');
        });
    }

    public function connectionStatus(int $company,string $provider):?string
    {
        $connection=$this->db->one('SELECT version FROM records WHERE company_id=? AND kind=?',[$company,'integration_'.$provider]);
        $configuration=$connection?$this->configuration($company,$provider):[];
        if(empty($configuration['enabled']))
            return 'Mağazanın doğrudan pazaryeri bağlantısı etkin değil.';
        if($provider!=='trendyol'){
            $integrator=$provider==='hepsiburada'?trim((string)($configuration['userAgent']??'')):'omnigo_dev';
            $approval=MarketplacePublicationAccess::read($this->db,$company,$provider);
            if($provider==='hepsiburada'&&$approval===[]&&
                HepsiburadaPublicationCheck::automatic($this->db,$company,(int)$connection['version'],$configuration)!==null)
                return null; // Eligible for a confirmed first submission, not yet verified.
            $approvedIntegrator=$approval['integrator']??null;
            if($provider==='hepsiburada'){
                $version=(int)$connection['version'];
                $integrator=HepsiburadaPublicationCheck::integratorName($this->db,$company,$version,$configuration,$integrator);
                if(is_string($approvedIntegrator))
                    $approvedIntegrator=HepsiburadaPublicationCheck::integratorName($this->db,$company,$version,$configuration,$approvedIntegrator);
            }
            $pttMerchant=$provider==='pttavm'&&MarketplacePublicationAccess::pttMerchantApproval(
                $approval,$company,empty($configuration['sellerId'])?null:(string)$configuration['sellerId']);
            $verified=match(true){
                $provider==='pazarama'&&PazaramaPublicationGrant::isMerchantGrant($approval)=>
                    PazaramaPublicationGrant::matches($this->db,$company,(int)$connection['version'],$configuration,$approval),
                $provider==='koctas'&&($approval['basis']??null)===KoctasOfferGrant::BASIS=>
                    KoctasOfferGrant::matches($this->db,$company,(int)$connection['version'],$configuration,$approval),
                default=>($approval['stageVerified']??null)===true,
            };
            if(($approval['approved']??null)!==true||($approval['connectionVersion']??null)!==(int)$connection['version']||
                $integrator===''||$approvedIntegrator!==$integrator||
                ($provider!=='n11'&&!$pttMerchant&&!$verified)){
                $label=CustomerMarketplaces::PROVIDERS[$provider];
                if($provider!=='hepsiburada')return 'Bu mağazada omnigo_dev için '.$label.' ilan gönderim yetkisi henüz doğrulanmadı.';
                $scope=preg_match('/^[a-zA-Z0-9_-]{1,64}$/D',$integrator)===1?$integrator.' bağlantısının ':'Bu mağazanın ';
                return $scope.$label.' ilan gönderim yetkisi henüz doğrulanmadı.';
            }
            if($provider==='idefix'&&!MarketplaceProviderWrites::idefixApproved($this->db,$company))
                return 'İdefix stok ve fiyat gönderim yetkisi henüz doğrulanmadı.';
        }
        return null;
    }

    public static function listingPayload(string $provider,array $card,array $draft,array $input):array
    {
        $images=$input['images']??null;
        return match($provider){
            'n11'=>N11ListingPublication::payload($card,$draft,$input['preparingDay']??null,$images),
            'idefix'=>IdefixListingPublication::payload($card,$draft,$input['preparingDay']??null,$images),
            'pttavm'=>PttavmListingPublication::payload($card,$draft,$input['desi']??null,$images),
            'pazarama'=>PazaramaListingPublication::payload($card,$draft,$input['desi']??null,$images),
            'hepsiburada'=>HepsiburadaListingPublication::payload($card,$draft,$input['warranty']??null,$input['weight']??null,$images),
            'koctas'=>KoctasListingPublication::payload($card,$draft,$input['condition']??null,$input['preparingDay']??null),
            'trendyol'=>TrendyolListingPayload::fromDraft($card,$draft,$input['origin']??null,$images),
        };
    }

    public function enqueue(int $company,string $key,int $actor,array $input):array
    {
        if(!$this->ready())throw new \DomainException('Yeni ilan aktarım tablosu henüz hazır değil.');
        $provider=$input['provider']??null;
        if(!in_array($provider,self::PROVIDERS,true)||($input['confirmed']??null)!==true||!is_int($input['version']??null))
            throw new \InvalidArgumentException('Pazaryeri ilanı ve gönderim onayı gerekiyor.');
        if($provider==='hepsiburada'&&isset($input['rejectedReceipt']))return $this->importRejectedOffer($company,$key,$actor,$input);
        return TransactionRetry::run($this->db,function()use($company,$key,$actor,$input,$provider){
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);
            $card=InventoryProductContent::product($this->db,$company,$key);
            $key=$card['product_key'];
            (new InventoryVisibility($this->db))->requireVisible($company,$key);
            $connection=$this->db->one('SELECT version FROM records WHERE company_id=? AND kind=?',[$company,'integration_'.$provider]);
            if($problem=$this->connectionStatus($company,$provider))throw new \DomainException($problem);
            $content=(new InventoryProductContent($this->db,new InventoryImageFile(dirname(__DIR__).'/storage/inventory-images')))->configuration($company,$key);
            if($content['version']!==$input['version'])throw new \DomainException('İlan taslağı değişti. Kartı yeniden açıp tekrar deneyin.');
            if($content['variants'])throw new \DomainException('İlk canlı gönderim tek barkodlu ürünleri destekler.');
            $draft=array_column($content['listingDrafts'],null,'provider')[$provider]??null;
            if(!$draft)throw new \DomainException('Önce seçili pazaryerinin ilan taslağını kaydedin.');
            InventoryPublicationProfile::requireChannel($content['publicationProduct']['profile']??null,$provider,$draft);
            $fields=MarketplacePublicationImages::fields($this->db,$company,$card,$provider,$input);
            $payload=self::listingPayload($provider,$card,$draft,$fields);
            $barcode=match($provider){
                'trendyol','pazarama'=>$payload['barcode'],
                'n11'=>N11ListingPublication::queueKey($payload),
                'pttavm'=>$payload['ean'],
                default=>$card['barcode'],
            };
            if(in_array($provider,['pttavm','n11','pazarama','hepsiburada'],true)&&$this->db->one('SELECT barcode FROM '.self::TABLE.
                ' WHERE company_id=? AND product_key=? AND provider=? AND barcode<>? LIMIT 1',[$company,$key,$provider,$barcode]))
                throw new \DomainException('Bu stok kartı için aynı pazaryerinde farklı barkodla bir gönderim zaten var.');
            $existing=$this->db->one('SELECT product_key,provider,barcode,state,receipt,payload FROM '.self::TABLE.' WHERE company_id=? AND provider=? AND barcode=?',[$company,$provider,$barcode]);
            $now=time();
            if($existing){
                if($existing['product_key']!==$key)throw new \DomainException('Bu barkod için başka bir stok kartından ilan isteği bulunuyor.');
                if((in_array($provider,['n11','pttavm'],true)&&$existing['state']==='rejected')||($provider==='koctas'&&$existing['state']==='catalog_required')){
                    $this->db->run('UPDATE '.self::TABLE." SET actor_id=?,connection_version=?,payload=?,state='queued',receipt='',due=?,created=? WHERE company_id=? AND provider=? AND barcode=?",
                        [$actor,(int)$connection['version'],json_encode($payload,JSON_THROW_ON_ERROR),$now,$now,$company,$provider,$barcode]);
                    return ['provider'=>$provider,'barcode'=>$provider==='n11'?($payload['barcode']??''):$barcode,'state'=>'queued','receipt'=>''];
                }
                if($provider==='hepsiburada'&&$existing['state']==='shipping_rejected'){
                    $previous=json_decode($existing['payload'],true,32,JSON_THROW_ON_ERROR);
                    if(empty($previous['catalogSku']))throw new \DomainException('Hepsiburada SKU doğrulanamadı.');
                    $previous['shipping']=$payload['shipping']??[];
                    unset($previous['shippingReceipt']);
                    $this->db->run('UPDATE '.self::TABLE." SET actor_id=?,connection_version=?,payload=?,state='shipping_required',due=?,created=? WHERE company_id=? AND provider=? AND barcode=?",
                        [$actor,(int)$connection['version'],json_encode($previous,JSON_THROW_ON_ERROR),$now,$now,$company,$provider,$barcode]);
                    return ['provider'=>$provider,'barcode'=>$barcode,'state'=>'shipping_required','receipt'=>$existing['receipt'],'catalogSku'=>$previous['catalogSku']];
                }
                unset($existing['product_key'],$existing['payload']);
                if($provider==='n11')$existing['barcode']=$payload['barcode']??'';
                return $existing;
            }
            if($provider==='hepsiburada'){
                $payload=HepsiburadaPublicationCheck::bind($this->db,$company,$actor,(int)$connection['version'],
                    $this->configuration($company,$provider),$payload);
            }
            if($provider==='trendyol'){
                if($this->status($company,$key,$provider))
                    throw new \DomainException('Bu stok kartı için farklı barkodla açılmış bir Trendyol ilan isteği bulunuyor.');
                if($this->db->one("SELECT listing_key FROM inventory_listings WHERE company_id=? AND product_key=? AND provider=? AND remote_id NOT LIKE 'order-sku:%' LIMIT 1",
                    [$company,$key,CustomerMarketplaces::PROVIDERS[$provider]]))
                    throw new \DomainException('Trendyol ilanı zaten bu stok kartına bağlı.');
            }
            $this->db->run('INSERT INTO '.self::TABLE." (company_id,provider,barcode,product_key,actor_id,connection_version,payload,state,receipt,due,created) VALUES (?,?,?,?,?,?,?,'queued','',?,?)",
                [$company,$provider,$barcode,$key,$actor,(int)$connection['version'],json_encode($payload,JSON_THROW_ON_ERROR),$now,$now]);
            return ['provider'=>$provider,'barcode'=>$provider==='n11'?($payload['barcode']??''):$barcode,'state'=>'queued','receipt'=>''];
        });
    }

    public function enqueueDirect(int $company,array $card,int $actor,string $provider,array $draft,array $input,?int $deadline=null):array
    {
        if(!$this->ready())throw new \DomainException('Yeni ilan aktarım tablosu henüz hazır değil.');
        if(($input['confirmed']??null)!==true)throw new \InvalidArgumentException('İlan gönderim onayı gerekiyor.');
        $profile=InventoryProductContent::publicationProfile($this->db,$company,$card['product_key']);
        InventoryPublicationProfile::requireChannel($profile,$provider,$draft);
        [$configuration,$version]=DirectListingRoutes::connection($this->db,$company,$provider);
        if(!DirectListingRoutes::approved($this->db,$company,$provider,$version))
            throw new \DomainException('Bu mağaza bağlantısı için canlı ürün gönderimi doğrulanmayı bekliyor.');
        $gateway=new DirectListingPublication($provider,$configuration,$deadline??time()+25);
        $fields=MarketplacePublicationImages::fields($this->db,$company,$card,$provider,$draft['publicationDraft']??[]);
        $payload=$gateway->prepare($card,$draft,$fields);
        if($provider==='amazontr'&&$gateway->preview($payload)['status']!=='valid')
            throw new \DomainException('Amazon doğrulaması hata verdi. Göndermeden önce alanları kontrol edin.');
        return $this->persistDirect($company,$card,$actor,$provider,$input,$version,$payload);
    }

    /** A seller can explicitly correct each supported image delivery failure once, keeping the draft intact. */
    public function retryCiceksepetiImages(int $company,array $card,int $actor,array $input,int $deadline):array
    {
        $provider='ciceksepeti';
        $key=$card['product_key']??'';
        $receipt=$input['rejectedReceipt']??null;
        if(PHP_SAPI!=='cli'||!$this->ready()||($input['confirmed']??null)!==true||
            !is_string($receipt)||$receipt===''||!is_int($input['version']??null)||$deadline<=time()+4)
            throw new \DomainException('Görsel düzeltmesi için önceki başvuru numarası ve onay gerekiyor.');
        $role=$this->db->one('SELECT role FROM users WHERE id=?',[$actor])['role']??null;
        if($role!=='admin'||!(new Security($this->db,[]))->active($actor))
            throw new \DomainException('Etkin bir yönetici hesabı gerekiyor.');
        (new CustomerPermissions($this->db,$company))->require(['id'=>$actor,'role'=>$role],'inventory');
        (new InventoryVisibility($this->db))->requireVisible($company,$key);
        [$configuration,$version]=DirectListingRoutes::connection($this->db,$company,$provider);
        if(($configuration['environment']??null)!=='production'||!DirectListingRoutes::approved($this->db,$company,$provider,$version))
            throw new \DomainException('Çiçeksepeti canlı gönderim yetkisi değişti.');
        $old=$this->db->one('SELECT barcode,payload,receipt,connection_version,state FROM '.self::TABLE.
            ' WHERE company_id=? AND provider=? AND product_key=?',[$company,$provider,$key]);
        if(!$old||$old['state']!=='rejected'||$old['receipt']!==$receipt||(int)$old['connection_version']!==$version)
            throw new \DomainException('Reddedilen başvuru bu mağazaya, bağlantıya ve ürüne ait değil.');
        $gallery=new InventoryProductContent($this->db,new InventoryImageFile(dirname(__DIR__).'/storage/inventory-images'));
        $content=$gallery->configuration($company,$key);
        $draft=array_column($content['listingDrafts'],null,'provider')[$provider]??null;
        if(!$draft||$content['version']!==$input['version']||$content['variants'])
            throw new \DomainException('Kayıtlı Çiçeksepeti taslağı veya varyant bilgisi değişti.');
        InventoryPublicationProfile::requireChannel($content['publicationProduct']['profile']??null,$provider,$draft);
        $fields=MarketplacePublicationImages::fields($this->db,$company,$card,$provider,$draft['publicationDraft']??[]);
        $gateway=new DirectListingPublication($provider,$configuration,$deadline);
        $prepared=$gateway->prepare($card,$draft,$fields);
        if($prepared['barcode']!==$old['barcode'])throw new \DomainException('Başvurunun barkodu değişti.');
        $checkedAt=self::cicekCatalogCheck($input['catalog']??[],$company,$version,$prepared['sku'],$prepared['barcode']);
        $prior=json_decode($old['payload'],true,32,JSON_THROW_ON_ERROR);
        $originals=null;
        if(isset($input['originalImages'])){
            if(($prior['previousErrorCode']??null)!==1035||isset($prior['initialReceipt']))
                throw new \DomainException('Yalnızca reddedilmiş galeri bağlantıları kaynak görsellerle değiştirilebilir.');
            $originals=self::verifiedOriginals($gallery,$company,$key,$draft['publicationDraft']['images']??[],$input['originalImages'],$deadline);
        }
        $payload=$gateway->cicekImageRetry($receipt,$prior,$prepared,[
            'company'=>$company,'product'=>$key,'sourceImages'=>$input['sourceImages']??[],
            'galleryRefs'=>$draft['publicationDraft']['images']??[],'signedImages'=>$fields['images']??[],
            'verifiedOriginals'=>$originals,
        ]);
        $payload['catalogCheckedAt']=$checkedAt;
        return $this->persistDirect($company,$card,$actor,$provider,$input,$version,$payload,$old);
    }

    /** Match each original to the same stored pixels, in order. Never follow a redirect to another asset. */
    private static function verifiedOriginals(InventoryProductContent $gallery,int $company,string $key,array $refs,mixed $urls,int $deadline):array
    {
        if(!is_array($urls)||!array_is_list($urls)||!$urls||count($urls)>5||count($urls)!==count($refs)||!array_is_list($refs))
            throw new \DomainException('Kaynak görsel sayısı galeriyle uyuşmuyor.');
        $http=new InventoryImageHttp();
        $verified=[];
        foreach($urls as $index=>$url){
            if(!is_string($url)||!preg_match('~^https://productimages\.hepsiburada\.net/s/[0-9]+/1500/[0-9]+\.jpg$~D',$url)||
                isset($verified[$url])||!is_string($refs[$index])||!preg_match('/^gallery:([a-f0-9]{48})$/D',$refs[$index],$match))
                throw new \DomainException('Doğrulanabilir bir Hepsiburada görseli ve galeri kaydı gerekiyor.');
            $bytes=$http->get($url,min(time()+12,$deadline-4),5242880,static fn(string $target):bool=>$target===$url);
            if((@getimagesizefromstring($bytes)[2]??null)!==IMAGETYPE_JPEG||
                !hash_equals($gallery->image($company,$key,$match[1]),InventoryImageFile::normalize($bytes,1800)))
                throw new \DomainException('Kaynak görsel galerideki '.($index+1).'. fotoğrafla eşleşmedi.');
            $verified[$url]=$match[1];
        }
        return $verified;
    }

    /** Products supports StockCode only. Use the last complete seller read for the barcode, then query the SKU at dispatch. */
    private static function cicekCatalogCheck(array $catalog,int $company,int $version,string $sku,string $barcode):int
    {
        $items=$catalog['items']??null;
        $at=$catalog['checkedAt']??null;
        if(($catalog['company']??null)!==$company||($catalog['connectionVersion']??null)!==$version||
            ($catalog['complete']??null)!==true||!is_int($at)||$at>time()||$at<time()-900||
            !is_array($items)||!$items||count($items)!==($catalog['totalCount']??null))
            throw new \DomainException('Bu satıcının son 15 dakikadaki tam Çiçeksepeti kataloğu gerekiyor.');
        $keys=[strtoupper($sku),strtoupper($barcode)];$seen=[];
        foreach($items as $item){
            $code=$item['stockCode']??null;$ean=$item['barcode']??null;
            if(!is_string($code)||trim($code)===''||!is_string($ean)||trim($ean)===''||isset($seen[$code]))
                throw new \DomainException('Çiçeksepeti kataloğunda eksik veya mükerrer kayıt var.');
            if(in_array(strtoupper(trim($code)),$keys,true)||in_array(strtoupper(trim($ean)),$keys,true))
                throw new \DomainException('Çiçeksepeti stok kodu veya barkodu mevcut bir ilanda kullanılıyor.');
            $seen[$code]=true;
        }
        return $at;
    }

    /** Only a validated offer against an existing Amazon catalog item, never a catalog edit. */
    public function enqueueAmazonOffer(int $company,array $card,int $actor,array $input,int $deadline):array
    {
        if(PHP_SAPI!=='cli'||!$this->ready()||($input['confirmed']??null)!==true)
            throw new \DomainException('Amazon katalog teklif onayı gerekiyor.');
        $role=$this->db->one('SELECT role FROM users WHERE id=?',[$actor])['role']??null;
        if($role!=='admin'||!(new Security($this->db,[]))->active($actor))
            throw new \DomainException('Yönetici doğrulanamadı.');
        (new CustomerPermissions($this->db,$company))->require(['id'=>$actor,'role'=>$role],'inventory');
        $key=$card['product_key'];
        (new InventoryVisibility($this->db))->requireVisible($company,$key);
        $profile=InventoryProductContent::publicationProfile($this->db,$company,$key);
        InventoryPublicationProfile::requireChannel($profile,'amazontr',$input);
        [$config,$version]=DirectListingRoutes::connection($this->db,$company,'amazontr');
        $gateway=new DirectListingPublication('amazontr',$config,$deadline);
        $payload=$gateway->prepareAmazonOffer($card,$input['asin'],$input['quantity'],$input['priceCents'],$input['brand']);
        if(!$this->directApproved($company,'amazontr',$actor,$version,$payload))
            throw new \DomainException('Bu teklif için gönderim onayı bulunamadı.');
        return $this->persistDirect($company,$card,$actor,'amazontr',$input,$version,$payload);
    }

    /** Confirm one immutable seller preview. Legacy CLI and general staging approvals remain independent. */
    public function enqueueConfirmedAmazon(int $company,string $productKey,int $actorId,array $input):array
    {
        if(!$this->ready()||!AmazonListingConfirmation::available($this->db,$company,$actorId))
            throw new \DomainException('Amazon gönderim bağlantısı doğrulanamadı.');
        $payload=AmazonListingConfirmation::confirmed($this->db,$company,$actorId,$productKey,$input);
        $card=InventoryProductContent::product($this->db,$company,$productKey);
        $version=$payload['_amazonConfirmation']['connectionVersion']??null;
        if(!is_int($version)||$card['product_key']!==$productKey)
            throw new \DomainException('Amazon bağlantısı veya ürün değişti. Yeniden doğrulayın.');
        return $this->persistDirect($company,$card,$actorId,'amazontr',$input,$version,$payload);
    }

    /** Reload the actor at dispatch so a revoked grant or store change stops pending work. */
    private function requireSender(int $company,int $actor,int $age,int $limit):void
    {
        $user=$this->db->one('SELECT id,role,company_id FROM users WHERE id=?',[$actor]);
        if(!$user||$age>$limit||!(new Security($this->db,[]))->active($actor)
            ||($user['role']!=='admin'&&!CustomerPermissions::storeOperator($this->db,$user,$company)))
            throw new \DomainException('İlanı gönderen hesap veya işlem süresi doğrulanamadı.');
        (new CustomerPermissions($this->db,$company))->require($user,'inventory');
    }

    private function directApproved(int $company,string $provider,int $actor,int $version,array $payload,
        string $product='',bool $queued=false,bool $sending=true):bool
    {
        if($provider==='amazontr'&&array_key_exists('_amazonConfirmation',$payload))
            return AmazonListingConfirmation::matches($this->db,$company,$actor,$product,$version,$payload,$queued,$sending);
        if($provider!=='amazontr'||!isset($payload['expectedAsin']))
            return DirectListingRoutes::approved($this->db,$company,$provider,$version);
        [$configuration,$current]=DirectListingRoutes::connection($this->db,$company,$provider);
        return $current===$version&&AmazonCatalogOfferGrant::matches(
            MarketplacePublicationAccess::read($this->db,$company,$provider),$company,$actor,$version,$configuration,$payload);
    }

    private function persistDirect(int $company,array $card,int $actor,string $provider,array $input,int $version,array $payload,?array $retry=null):array
    {
        return TransactionRetry::run($this->db,function()use($company,$card,$actor,$provider,$input,$version,$payload,$retry){
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);
            $current=(new DirectMarketplaceStore($this->db))->version($company,$provider);
            if($current!==$version||!$this->directApproved($company,$provider,$actor,$version,$payload,$card['product_key']))
                throw new \DomainException('Pazaryeri bağlantısı değişti. Ekranı yenileyip tekrar deneyin.');
            $key=$card['product_key'];
            (new InventoryVisibility($this->db))->requireVisible($company,$key);
            $nowCard=InventoryProductContent::product($this->db,$company,$key);
            if(!self::directIdentityMatches($nowCard,$payload))
                throw new \DomainException('Stok kodu veya barkod değişti. Ekranı yenileyip tekrar deneyin.');
            $content=$this->db->one('SELECT version FROM '.InventoryProductContent::TABLE.' WHERE company_id=? AND product_key=?',[$company,$key]);
            if(!is_int($input['version']??null)||(int)($content['version']??0)!==$input['version'])
                throw new \DomainException('İlan taslağı değişti. Ekranı yenileyip tekrar deneyin.');
            $barcode=$payload['barcode'];$now=time();
            if($provider==='amazontr'&&(isset($payload['expectedAsin'])||isset($payload['_amazonConfirmation']))&&
                ($this->status($company,$key,$provider)||$this->db->one("SELECT listing_key FROM inventory_listings
                WHERE company_id=? AND provider=? AND product_key=? AND remote_id NOT LIKE 'order-sku:%' LIMIT 1",
                [$company,'Amazon Türkiye',$key])))
                throw new \DomainException('Amazon ilanı veya başvurusu zaten var.');
            if($provider==='ciceksepeti'){
                $productJob=$this->db->one('SELECT barcode FROM '.self::TABLE.' WHERE company_id=? AND product_key=? AND provider=? AND barcode<>? LIMIT 1',
                    [$company,$key,$provider,$barcode]);
                if($productJob!==null)
                    throw new \DomainException('Bu stok kartı için farklı bir Çiçeksepeti barkoduyla ilan isteği var.');
            }
            if($retry!==null){
                $prior=$this->db->one('SELECT product_key,state,receipt,payload FROM '.self::TABLE.
                    ' WHERE company_id=? AND provider=? AND barcode=?'.$this->db->lock(),[$company,$provider,$barcode]);
                if($provider!=='ciceksepeti'||!$prior||$prior['product_key']!==$key||$prior['state']!=='rejected'||
                    $prior['receipt']!==$retry['receipt']||$prior['payload']!==$retry['payload']||
                    $this->db->one("SELECT listing_key FROM inventory_listings WHERE company_id=? AND provider=?
                        AND (product_key=? OR sku=?) AND remote_id NOT LIKE 'order-sku:%' LIMIT 1",
                        [$company,DirectMarketplaceTransfers::LABELS[$provider],$key,$card['sku']]))
                    throw new \DomainException('Başvuru değişti veya bu ürün için bir ilan zaten var.');
                $updated=$this->db->run('UPDATE '.self::TABLE." SET actor_id=?,payload=?,state='queued',receipt='',due=?,created=?
                    WHERE company_id=? AND product_key=? AND provider=? AND barcode=? AND state='rejected' AND receipt=? AND connection_version=?",
                    [$actor,json_encode($payload,JSON_THROW_ON_ERROR),$now,$now,$company,$key,$provider,$barcode,$retry['receipt'],$version]);
                if($updated->rowCount()!==1)throw new \DomainException('Başvuru değişti.');
                return ['provider'=>$provider,'barcode'=>$barcode,'state'=>'queued','receipt'=>'','previousReceipt'=>$retry['receipt']];
            }
            $existing=$this->db->one('SELECT product_key,provider,barcode,state,receipt FROM '.self::TABLE.' WHERE company_id=? AND provider=? AND barcode=?',[$company,$provider,$barcode]);
            if($provider==='amazontr'&&isset($payload['_amazonConfirmation'])){
                if($existing)throw new \DomainException('Amazon ilan başvurusu zaten var.');
                AmazonListingConfirmation::consume($this->db,$company,$actor,$key,$payload['_amazonConfirmation']);
            }
            if($existing){
                if($existing['product_key']!==$key)throw new \DomainException('Bu barkod için başka bir stok kartından ilan isteği var.');
                return ['provider'=>$provider,'barcode'=>$barcode,'state'=>$existing['state'],'receipt'=>$existing['receipt']];
            }
            $this->db->run('INSERT INTO '.self::TABLE." (company_id,provider,barcode,product_key,actor_id,connection_version,payload,state,receipt,due,created) VALUES (?,?,?,?,?,?,?,'queued','',?,?)",
                [$company,$provider,$barcode,$key,$actor,$version,json_encode($payload,JSON_THROW_ON_ERROR),$now,$now]);
            return ['provider'=>$provider,'barcode'=>$barcode,'state'=>'queued','receipt'=>''];
        });
    }

    public function matchDetails(int $company,string $key,string $provider):array
    {
        $row=$this->matchRow($company,$key,$provider);
        $config=$this->configuration($company,$provider);
        $config['_publicationApproved']=true;
        $gateway=$this->matchGateway($company,$provider);
        return $gateway->matchDetails($config,$row['receipt'],json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR),time()+20);
    }

    public function approveMatch(int $company,string $key,int $actor,string $provider,array $input):array
    {
        $fingerprint=$input['fingerprint']??null;
        if(($input['confirmed']??null)!==true||!is_string($fingerprint)||!preg_match('/^[0-9a-f]{64}$/D',$fingerprint))
            throw new \InvalidArgumentException('Katalog eşleşmesi için açık onay gerekiyor.');
        return TransactionRetry::run($this->db,function()use($company,$key,$actor,$provider,$fingerprint){
            $row=$this->matchRow($company,$key,$provider,true);
            $payload=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
            $payload['matchFingerprint']=$fingerprint;
            $this->db->run('UPDATE '.self::TABLE." SET actor_id=?,payload=?,state='match_queued',due=? WHERE company_id=? AND provider=? AND barcode=?",
                [$actor,json_encode($payload,JSON_THROW_ON_ERROR),time(),$company,$provider,$row['barcode']]);
            return ['provider'=>$provider,'barcode'=>$row['barcode'],'state'=>'match_queued','receipt'=>$row['receipt']];
        });
    }

    private function matchRow(int $company,string $key,string $provider,bool $lock=false):array
    {
        if(!in_array($provider,self::MATCH_PROVIDERS,true))throw new \InvalidArgumentException('Bu pazaryerinde katalog eşleşmesi onaylanamaz.');
        if(!$this->ready())throw new \DomainException('Yeni ilan aktarım tablosu henüz hazır değil.');
        (new InventoryVisibility($this->db))->requireVisible($company,$key);
        $row=$this->db->one('SELECT * FROM '.self::TABLE.' WHERE company_id=? AND product_key=? AND provider=? ORDER BY created DESC LIMIT 1'.($lock?$this->db->lock():''),[$company,$key,$provider]);
        $version=$this->db->one('SELECT version FROM records WHERE company_id=? AND kind=?',[$company,'integration_'.$provider]);
        if(!$row||$row['state']!=='action_required'||time()-(int)$row['created']>$this->reviewLimit($provider)||
            (int)$row['connection_version']!==(int)($version['version']??-1)||$this->connectionStatus($company,$provider)!==null)
            throw new \DomainException('Bu mağazada onaylanabilecek güncel bir katalog eşleşmesi bulunamadı.');
        return $row;
    }

    private function matchGateway(int $company,string $provider):IdefixListingPublication|HepsiburadaListingPublication|KoctasListingPublication
    {
        $gate=MarketplaceProviderWrites::gate($this->db,$company,$provider,$provider==='koctas'?60:0);
        return match($provider){
            'idefix'=>$this->idefixGateway??new IdefixListingPublication(gate:$gate),
            'hepsiburada'=>$this->hepsiburadaGateway??new HepsiburadaListingPublication(gate:$gate),
            'koctas'=>$this->koctasGateway??new KoctasListingPublication(gate:$gate),
        };
    }

    private function reviewLimit(string $provider):int{return in_array($provider,['hepsiburada','n11','pttavm','pazarama','trendyol'],true)?604800:82800;}

    public function tick(int $deadline):bool
    {
        return $this->advanceDue($deadline);
    }

    /** Dispatch only a specific queued submission. Never consume a review or another merchant's work. */
    public function dispatchQueued(int $company,string $product,string $provider,int $deadline):bool
    {
        if($company<1||!preg_match('/^[a-f0-9]{64}$/D',$product)||
            !in_array($provider,[...self::PROVIDERS,...DirectListingPublication::PROVIDERS],true))
            throw new \InvalidArgumentException('İlanın mağaza, stok kartı ve kanal bilgilerini kontrol edin.');
        return $this->advanceDue($deadline,[$company,$product,$provider,'queued']);
    }

    /** Read one due batch status. The waiting path can never lease a create or offer operation. */
    public function reviewWaitingCiceksepeti(int $company,string $product,int $deadline):bool
    {
        return $this->reviewWaiting($company,$product,'ciceksepeti',$deadline);
    }

    /** Refresh an exact seller's pending listing without consuming any other queued work. */
    public function reviewWaiting(int $company,string $product,string $provider,int $deadline):bool
    {
        if($company<1||!preg_match('/^[a-f0-9]{64}$/D',$product)||
            !in_array($provider,['ciceksepeti','pttavm','pazarama','n11','trendyol','hepsiburada'],true))
            throw new \InvalidArgumentException('İlanın mağaza ve stok kartı bilgilerini kontrol edin.');
        return $this->advanceDue($deadline,[$company,$product,$provider,'waiting']);
    }

    /** Poll existing receipts only, without drawing a queued write or another store's work. */
    public function refreshPending(int $company,int $deadline):int
    {
        if($company<1||time()+4>=$deadline||!$this->ready())return 0;
        try{(new PublicationPendingReview($this->db))->refresh($company,time());}
        catch(\Throwable $error){error_log('Pending publication refresh: '.get_class($error));}
        $rows=$this->db->all("SELECT product_key,provider,state FROM ".self::TABLE."
            WHERE company_id=? AND due<=? AND (
                (provider IN ('n11','pttavm','pazarama','trendyol','hepsiburada') AND state='waiting')
                OR (provider='n11' AND state='action_required'))
            ORDER BY due,created LIMIT 8",[$company,time()]);
        $count=0;
        foreach($rows as $row){
            if(time()+4>=$deadline)break;
            if($this->advanceDue($deadline,[$company,$row['product_key'],$row['provider'],$row['state']]))$count++;
        }
        return $count;
    }

    /** Re-evaluate a terminal PTT receipt. A rejected job can never authorize an upsert. */
    public function reconcilePttavm(int $company,string $key,int $deadline):bool
    {
        if(PHP_SAPI!=='cli'||!preg_match('/^[a-f0-9]{64}$/D',$key)||time()+5>=$deadline||
            (new UpcomingPayoutStore($this->db))->fiesta()!==$company||!InventoryWorkflow::enabled($this->db,$company)||
            !$this->ready()||$this->connectionStatus($company,'pttavm')!==null)return false;
        $row=$this->db->one("SELECT * FROM ".self::TABLE." WHERE company_id=? AND product_key=? AND provider='pttavm' AND state='rejected'",[$company,$key]);
        if(!$row||$row['receipt']===''||MarketplaceStockJob::connectionVersion($this->db,$company,'pttavm')!==(int)$row['connection_version'])return false;
        $config=$this->configuration($company,'pttavm',true);
        $approval=MarketplacePublicationAccess::read($this->db,$company,'pttavm');
        if(($approval['stageVerified']??null)!==true&&
            !MarketplacePublicationAccess::pttMerchantApproval($approval,$company,(string)($config['sellerId']??'')))return false;
        $config['_publicationApproved']=true;
        $payload=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
        $gateway=$this->pttavmGateway??new PttavmListingPublication(gate:MarketplaceProviderWrites::gate($this->db,$company,'pttavm'));
        $state=$gateway->review($config,$row['receipt'],$row['barcode'],$deadline,$payload);
        if(!in_array($state,['approved','rejected'],true)||$gateway->issue()===null)return false;
        $payload['_pttIssue']=$gateway->issue();
        return $this->db->run("UPDATE ".self::TABLE." SET state=?,payload=? WHERE company_id=? AND provider='pttavm'
            AND product_key=? AND barcode=? AND receipt=? AND state='rejected' AND connection_version=? AND created=? AND payload=?",
            [$state,json_encode($payload,JSON_THROW_ON_ERROR),$company,$key,$row['barcode'],$row['receipt'],
             $row['connection_version'],$row['created'],$row['payload']])->rowCount()===1;
    }

    /** Reconcile a previous submission using only the seller's tracking history. */
    public function recoverHepsiburada(int $company,string $product,int $deadline):bool
    {
        if(PHP_SAPI!=='cli'||(new UpcomingPayoutStore($this->db))->fiesta()!==$company||
            !preg_match('/^[a-f0-9]{64}$/D',$product))return false;
        return $this->advanceDue($deadline,[$company,$product,'hepsiburada','uncertain']);
    }

    private function advanceDue(int $deadline,array $target=[]):bool
    {
        if(!$this->ready()||time()+4>=$deadline)return false;
        $now=time();
        $row=TransactionRetry::run($this->db,function()use($now,$target){
            $filter=$target?"company_id=? AND product_key=? AND provider=? AND state=?":
                "state IN ('queued','waiting','action_required','sending','match_queued','match_sending','match_waiting','stock_required','stock_sending','stock_waiting','shipping_required','shipping_sending','shipping_waiting')";
            // Live submissions expire in minutes. A backlog of routine approval polls can take hours.
            $row=$this->db->one('SELECT * FROM '.self::TABLE." WHERE $filter AND due<=?
                ORDER BY CASE WHEN state='queued' AND created>=? THEN 0 ELSE 1 END,due,created LIMIT 1".
                $this->db->lock(),[...$target,$now,$now-self::SEND_WINDOW]);
            if($row){
                $lease=match($row['state']){'queued'=>'sending','stock_required'=>'stock_sending','match_queued'=>'match_sending','shipping_required'=>'shipping_sending',default=>$row['state']};
                $this->record($row,$lease,$row['receipt'],$now+90);
                $row['lease']=$lease;
            }
            return $row;
        });
        if(!$row)return false;
        $company=(int)$row['company_id'];$provider=$row['provider'];$barcode=$row['barcode'];$receipt=$row['receipt'];
        $reviewing=in_array($row['state'],['uncertain','waiting','action_required','match_waiting','stock_waiting','shipping_waiting'],true);
        if($row['state']==='shipping_sending'){
            $this->record($row,'shipping_waiting',$receipt,$now+60);
            return true;
        }
        if(in_array($row['state'],['sending','stock_sending','match_sending'],true)){
            $this->record($row,'uncertain',$receipt,0);
            return true;
        }
        $shippingWork=in_array($row['state'],['shipping_required','shipping_waiting'],true);
        $receiptKnown=false;
        $state=$shippingWork?'shipping_rejected':'rejected';$due=0;$resultPayload=null;$confirmedReview=false;
        try{
            if(in_array($provider,DirectListingPublication::PROVIDERS,true))
                return $this->tickDirect($row,$deadline,$now);
            $version=$this->db->one('SELECT version FROM records WHERE company_id=? AND kind=?',[$company,'integration_'.$provider]);
            if(!in_array($provider,self::PROVIDERS,true)||(int)($version['version']??-1)!==(int)$row['connection_version']||$this->connectionStatus($company,$provider)!==null)
                throw new \DomainException('İlan gönderilirken mevcut bağlantı doğrulanamadı.');
            $config=$this->configuration($company,$provider,resolveSeller:true);
            if($provider==='pazarama'){
                $approval=MarketplacePublicationAccess::read($this->db,$company,$provider);
                $config['_requireProductGrant']=PazaramaPublicationGrant::isMerchantGrant($approval);
                $valid=$config['_requireProductGrant']
                    ?PazaramaPublicationGrant::matches($this->db,$company,(int)$row['connection_version'],$config,$approval)
                    :($approval['approved']??null)===true&&($approval['stageVerified']??null)===true&&
                        ($approval['integrator']??null)==='omnigo_dev'&&($approval['connectionVersion']??null)===(int)$row['connection_version'];
                if(!$valid)
                    throw new \DomainException('Pazarama ürün ekleme izni güncel mağazaya ait değil.');
            }
            if($provider==='pttavm'){
                $approval=MarketplacePublicationAccess::read($this->db,$company,$provider);
                if(($approval['stageVerified']??null)!==true&&
                    !MarketplacePublicationAccess::pttMerchantApproval($approval,$company,(string)($config['sellerId']??'')))
                    throw new \DomainException('PTT AVM gönderim onayı güncel satıcı hesabına ait değil.');
            }
            $gate=MarketplaceProviderWrites::gate($this->db,$company,$provider,$provider==='pazarama'?10:0);
            $gateway=match($provider){
                'n11'=>$this->n11Gateway??new N11ListingPublication(),
                'idefix','hepsiburada','koctas'=>$this->matchGateway($company,$provider),
                'pttavm'=>$this->pttavmGateway??new PttavmListingPublication(gate:$gate),
                'pazarama'=>$this->pazaramaGateway??new PazaramaListingPublication(gate:$gate),
                'trendyol'=>$this->gateway??new TrendyolListingPublication(),
            };
            $payload=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
            if($provider==='hepsiburada')
                HepsiburadaPublicationCheck::requireBinding($this->db,$company,(int)$row['connection_version'],$config,$payload);
            if(in_array($provider,['idefix','pttavm','pazarama','hepsiburada','koctas'],true))$config['_publicationApproved']=true;
            if(in_array($row['state'],['queued','stock_required','match_queued','shipping_required'],true)){
                $actor=(int)$row['actor_id'];
                $limit=$row['state']==='queued'?self::SEND_WINDOW:$this->reviewLimit($provider);
                $this->requireSender($company,$actor,$now-(int)$row['created'],$limit);
                (new InventoryVisibility($this->db))->requireVisible($company,$row['product_key']);
                if($provider==='idefix'&&FiestaParasutCards::protectedStock($this->db,$company)){
                    // Never substitute a stale draft quantity when creating, matching or activating an offer.
                    if(!FiestaParasutStockSync::local($this->db,(int)$row['created'])->enabled()
                        ||IdefixStockGrant::source($this->db,$company)!=='parasut_main'
                        ||($payload['barcode']??null)!==$barcode||!is_string($payload['vendorStockCode']??null)
                        ||!is_int($payload['inventoryQuantity']??null)
                        ||!FiestaWebStock::local($this->db,[],[])->matchesOfferQuantity(
                            $row['product_key'],$payload['vendorStockCode'],$barcode,$payload['inventoryQuantity']
                        ))throw new \DomainException('İdefix ilanı için güncel Ana Depo miktarı veya gönderim izni doğrulanamadı.');
                }
                if($provider==='hepsiburada'&&$row['state']==='queued'&&(!empty($payload['fastListing'])||isset($payload['_hbRejectedOffer'])))
                    HepsiburadaCatalogOffer::confirmSource($this->db,$company,$row['product_key'],$payload,$deadline);
                if($row['state']==='match_queued'&&in_array($provider,self::MATCH_PROVIDERS,true)){
                    try{
                        if($gateway instanceof KoctasListingPublication)
                            $receipt=$gateway->approveMatch($config,$receipt,$payload,$payload['matchFingerprint'],$deadline);
                        else $gateway->approveMatch($config,$receipt,$payload,$payload['matchFingerprint'],$deadline);
                        $state='match_waiting';
                    }catch(\DomainException){
                        $state='action_required';
                    }
                }elseif($row['state']==='shipping_required'&&$gateway instanceof HepsiburadaListingPublication){
                    $shippingReceipt=$gateway->submitShipping($config,$payload,$deadline);
                    $state=$shippingReceipt===null?'approved':'shipping_waiting';
                    if($shippingReceipt!==null)$resultPayload=[...$payload,'shippingReceipt'=>$shippingReceipt];
                }elseif($row['state']==='stock_required'&&$gateway instanceof IdefixListingPublication){
                    $stockReceipt=$gateway->submitStock($config,$receipt,$payload,$deadline);
                    $state=$stockReceipt===null?'approved':'stock_waiting';
                    $receipt=$stockReceipt??$receipt;
                }else{
                    if($gateway instanceof PttavmListingPublication){
                        $payload=PttavmListingPublication::withApprovedBrand($this->db,$company,(int)$row['connection_version'],$payload);
                        $resultPayload=$payload;
                    }
                    $receipt=$gateway->submit($config,$payload,$deadline);
                    $state=$gateway instanceof KoctasListingPublication
                        ?$gateway->review($config,$receipt,$barcode,$deadline,$payload):'waiting';
                }
                $due=match($state){'approved','catalog_required'=>0,'action_required'=>PHP_INT_MAX,default=>$now+60};
            }else{
                $receiptKnown=$row['state']==='waiting'&&PublicationPendingReview::acknowledged($provider,$payload,$receipt);
                if($gateway instanceof HepsiburadaListingPublication&&$receipt===''&&isset($payload['_hbConnection'])){
                    $receipt=$gateway->recoverReceipt($config,$payload,(int)$row['created'],$deadline)
                        ??throw new MarketplaceStockFailure(retryable:true,retryAfter:90);
                }
                if($gateway instanceof HepsiburadaListingPublication&&$row['state']!=='shipping_waiting'){
                    $catalog=$gateway->reviewCatalog($config,$receipt,$barcode,$deadline,$payload);
                    $state=$catalog['state'];
                    if(isset($catalog['catalogSku'])){
                        $resultPayload=[...$payload,'catalogSku'=>$catalog['catalogSku'],'_hbStaged'=>false];
                        $confirmedReview=$receiptKnown&&$state==='waiting';
                    }elseif($state==='waiting'&&$receiptKnown)$confirmedReview=true;
                    if(($catalog['acceptedReceipt']??null)===$receipt&&$receipt!==''){
                        $confirmedReview=true;
                        $resultPayload=[...($resultPayload??$payload),'_hbAcceptedReceipt'=>$receipt,'_hbStaged'=>$catalog['staged']??false];
                        if(isset($catalog['validationImages']))$resultPayload['_hbValidationImages']=$catalog['validationImages'];
                    }
                }elseif($gateway instanceof N11ListingPublication){
                    $catalog=$gateway->reviewCatalog($config,$receipt,$barcode,$deadline,$payload);
                    $state=$catalog['state'];
                    $confirmedReview=isset($catalog['tracking']);
                    if(isset($catalog['tracking'])&&!isset($payload['_n11Review']))
                        $resultPayload=$payload+['_n11Review'=>$catalog['tracking']];
                }else $state=match(true){
                    $gateway instanceof HepsiburadaListingPublication=>$gateway->reviewShipping($config,$payload,$deadline),
                    $gateway instanceof IdefixListingPublication&&$row['state']==='stock_waiting'=>$gateway->reviewStock($config,$receipt,$payload,$deadline),
                    $gateway instanceof TrendyolListingPublication=>$gateway->review($config,$receipt,$barcode,$deadline,$payload),
                    default=>$gateway->review($config,$receipt,$barcode,$deadline,$payload),
                };
                if($gateway instanceof PazaramaListingPublication&&$state==='waiting'){
                    $identity=PublicationPendingReview::pazaramaReviewIdentity($payload,$receipt);
                    $confirmedReview=$gateway->pendingApproval()&&$identity!==null;
                    if($confirmedReview)$resultPayload=[...$payload,'_pzPendingIdentity'=>$identity];
                    elseif($receiptKnown){
                        $resultPayload=$payload;
                        unset($resultPayload['_pzPendingReceipt'],$resultPayload['_pzPendingIdentity']);
                    }
                }
                if($gateway instanceof PttavmListingPublication&&$gateway->issue()!==null)
                    $resultPayload=[...$payload,'_pttIssue'=>$gateway->issue()];
                if($state==='rejected'&&$gateway instanceof HepsiburadaListingPublication&&$gateway->issue()!==null)
                    $resultPayload=[...$payload,'_hbIssue'=>$gateway->issue()];
                if($row['state']==='match_waiting'&&in_array($state,['waiting','action_required'],true))$state='match_waiting';
                if(in_array($state,['waiting','action_required','match_waiting','stock_waiting','shipping_waiting'],true))$due=$now+180;
                if(in_array($state,['stock_required','shipping_required'],true))$due=$now+10;
            }
        }catch(MarketplaceStockFailure $failure){
            if($provider==='hepsiburada'&&!$reviewing&&isset($payload['_hbConnection'])&&in_array($failure->httpStatus,[401,403],true))
                $resultPayload=[...$payload,'_hbDenied'=>$failure->httpStatus];
            if($receiptKnown&&$row['state']==='waiting'&&!$failure->uncertain&&
                ($failure->retryable||in_array($failure->httpStatus,[404,408,429,500,502,503,504],true))&&
                !in_array($failure->httpStatus,[401,403],true))$confirmedReview=true;
            if($failure->uncertain&&$row['state']==='queued'&&$provider==='hepsiburada'&&isset($payload['_hbConnection'])){
                $state='waiting';
                $due=$now+30;
            }
            elseif($failure->uncertain){
                $state=$shippingWork?'shipping_waiting':'uncertain';
                $due=$shippingWork?$now+60:0;
            }
            elseif($reviewing||$failure->retryable){
                $state=$row['state'];$due=$now+max(60,$failure->retryAfter);
            }
        }catch(\Throwable $failure){
            if($reviewing){$state=$shippingWork?'shipping_waiting':'uncertain';$due=$shippingWork?$now+180:0;}
            error_log('Omnigo ilan aktarımı: '.get_class($failure));
        }
        if(in_array($state,['waiting','match_waiting','stock_waiting'],true)&&$now-(int)$row['created']>$this->reviewLimit($provider)){
            // Keep polling confirmed receipts, including after a transient read failure.
            // Never extend the authorization window for a write.
            if($state==='waiting'&&$confirmedReview&&(new UpcomingPayoutStore($this->db))->fiesta()===$company)$due=max($due,$now+1800);
            else{$state='uncertain';$due=0;}
        }
        if($state==='shipping_waiting'&&$now-(int)$row['created']>$this->reviewLimit($provider)){$state='shipping_unknown';$due=0;}
        if($state==='action_required'&&$now-(int)$row['created']>$this->reviewLimit($provider))$due=PHP_INT_MAX;
        $this->db->run('UPDATE '.self::TABLE.' SET state=?,receipt=?,due=?,payload=COALESCE(?,payload) WHERE company_id=? AND provider=? AND barcode=? AND state=? AND due=?',
            [$state,$receipt,$due,$resultPayload===null?null:json_encode($resultPayload,JSON_THROW_ON_ERROR),$company,$provider,$barcode,$row['lease'],$now+90]);
        return true;
    }

    private function tickDirect(array $row,int $deadline,int $now):bool
    {
        $company=(int)$row['company_id'];$provider=$row['provider'];$receipt=$row['receipt'];
        $offer=$row['state']==='stock_required';$resultPayload=null;
        $sending=$row['state']==='queued'||$offer;$state='rejected';$due=0;$postpone=null;
        try{
            [$config,$version]=DirectListingRoutes::connection($this->db,$company,$provider);
            $payload=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
            if($version!==(int)$row['connection_version']||!$this->directApproved($company,$provider,(int)$row['actor_id'],$version,$payload,
                $row['product_key'],true,$sending))
                throw new \DomainException('Pazaryeri yayın yetkisi değişti.');
            $gateway=new DirectListingPublication($provider,$config,$deadline);
            if($sending){
                $actor=(int)$row['actor_id'];
                $this->requireSender($company,$actor,$now-(int)$row['created'],($offer?604800:self::SEND_WINDOW));
                (new InventoryVisibility($this->db))->requireVisible($company,$row['product_key']);
                $card=InventoryProductContent::product($this->db,$company,$row['product_key']);
                if(!self::directIdentityMatches($card,$payload))
                    throw new \DomainException('Stok kodu veya barkod değişti.');
                $receipt=$offer?$gateway->offer($payload):$gateway->submit($payload);
                if($offer&&in_array($provider,['mediamarkt','teknosa'],true)&&$row['receipt']!==''&&
                    (new UpcomingPayoutStore($this->db))->fiesta()===$company)
                    $resultPayload=[...$payload,'_catalogReceipt'=>$row['receipt']];
                $state=$offer?'stock_waiting':'waiting';$due=$now+60;
            }elseif($provider==='ciceksepeti'&&$row['state']==='waiting'&&(new UpcomingPayoutStore($this->db))->fiesta()===$company){
                $postpone=(new PublicationPendingReview($this->db))->retryAt($company,$row,$payload,$now);
                if($postpone!==null){
                    $state='waiting';
                    $due=$postpone;
                }else{
                    // Batch status and seller product lookup are read-only. Both share the catalogue request slot.
                    $gate=MarketplaceProviderWrites::gate($this->db,$company,$provider);
                    $state=$gate($deadline,false,static fn()=>$gateway->review($receipt,$payload));
                    if($state==='waiting')$due=$now+610;
                }
            }else{
                $state=$row['state']==='stock_waiting'?$gateway->reviewOffer($receipt,$payload):$gateway->review($receipt,$payload);
                if(in_array($state,['waiting','stock_waiting'],true))$due=$now+180;
                if($state==='stock_required')$due=$now+10;
            }
        }catch(MarketplaceStockFailure $failure){
            if($failure->uncertain)$state='uncertain';
            elseif(!$sending||$failure->retryable){$state=$row['state'];$due=$now+max(60,$failure->retryAfter);}
        }catch(\Throwable $failure){
            if(!$sending)$state='uncertain';
            error_log('Omnigo doğrudan ilan aktarımı: '.get_class($failure));
        }
        if(!$sending&&$postpone===null&&$now-(int)$row['created']>604800&&in_array($state,['waiting','stock_waiting'],true)){$state='uncertain';$due=0;}
        if($state==='action_required')$due=PHP_INT_MAX;
        $this->db->run('UPDATE '.self::TABLE.' SET state=?,receipt=?,due=?,payload=COALESCE(?,payload) WHERE company_id=? AND provider=? AND barcode=? AND state=? AND due=?',
            [$state,$receipt,$due,$resultPayload===null?null:json_encode($resultPayload,JSON_THROW_ON_ERROR),$company,$provider,$row['barcode'],$row['lease'],$now+90]);
        return true;
    }

    private static function directIdentityMatches(array $card,array $payload):bool
    {
        return $card['sku']===$payload['sku']&&($card['barcode']??'')===($payload['cardBarcode']??$payload['barcode']);
    }

    private function configuration(int $company,string $provider,bool $resolveSeller=false):array
    {
        if($this->connection)return ($this->connection)($company,$provider);
        $vault=new IntegrationVault($this->db,dirname(__DIR__).'/storage/backup.key');
        if($resolveSeller&&in_array($provider,['n11','pttavm'],true))
            return MarketplaceStockJob::configuration($this->db,$vault,$company,$provider)??[];
        return $vault->get($company,$provider)??[];
    }

    private function record(array $row,string $state,string $receipt,int $due):void
    {
        $this->db->run('UPDATE '.self::TABLE.' SET state=?,receipt=?,due=? WHERE company_id=? AND provider=? AND barcode=?',
            [$state,$receipt,$due,$row['company_id'],$row['provider'],$row['barcode']]);
    }
}

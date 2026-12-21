<?php
declare(strict_types=1);
namespace Omnigo;

/** A single-use Amazon preview. Never widens the store's existing publication grant. */
final class AmazonListingConfirmation
{
    private const LIFETIME=600;
    private const PROVIDER='amazontr';

    public static function available(Database $db,int $company,int $actorId):bool
    {
        try{return self::context($db,$company,$actorId)!==null;}
        catch(\Throwable){return false;}
    }

    private static function context(Database $db,int $company,int $actor):?array
    {
        if($company<1||$actor<1||(new UpcomingPayoutStore($db))->fiesta()!==$company
            ||!IntegrationImportSchema::tableAvailable($db,'application_preferences','preference_value')
            ||!IntegrationImportSchema::tableAvailable($db,'marketplace_publications','state'))return null;
        $user=$db->one('SELECT id,role FROM users WHERE id=?',[$actor]);
        if(($user['role']??null)!=='admin'||!(new Security($db,[]))->active($actor)
            ||!(new CustomerPermissions($db,$company))->allows($user,'inventory'))return null;
        [$config,$version]=DirectListingRoutes::connection($db,$company,self::PROVIDER);
        $seller=$config['sellerId']??null;
        $grant=MarketplacePublicationAccess::read($db,$company,self::PROVIDER);
        if(!is_string($seller)||!preg_match('/^[A-Z0-9]{1,40}$/D',$seller)||!is_int($version)||$version<1
            ||($grant['approved']??null)!==true||($grant['integrator']??null)!=='omnigo_dev'
            ||($grant['companyId']??null)!==$company||($grant['actorId']??null)!==$actor
            ||($grant['sellerId']??null)!==$seller||($grant['connectionVersion']??null)!==$version)return null;
        // An offer-only grant identifies this seller connection, not a reusable LISTING authorization.
        if(($grant['scope']??null)==='LISTING_OFFER_ONLY'){
            if(($grant['basis']??null)!=='amazon_validation_preview'||empty($grant['offers'])||!is_array($grant['offers']))return null;
            foreach($grant['offers'] as $hash)if(!is_string($hash)||!preg_match('/^[a-f0-9]{64}$/D',$hash))return null;
        }elseif(($grant['scope']??null)!=='LISTING'||($grant['stageVerified']??null)!==true)return null;
        return ['company'=>$company,'actor'=>$actor,'seller'=>$seller,'connectionVersion'=>$version,'scope'=>$grant['scope']];
    }

    private static function key(int $company,int $actor,string $product):string
    {
        return 'amazon-preview:'.substr(hash('sha256',$company.':'.$actor.':'.$product),0,48);
    }

    /** Called only after the server-side VALID response from prepareAmazonOffer or previewNewAmazonProduct. */
    public static function issue(Database $db,int $company,int $actorId,string $productKey,int $version,array $payload,string $submissionId,
        ?int $connectionVersion=null,?string $sellerId=null):string
    {
        if(!preg_match('/^[a-zA-Z0-9_-]{1,100}$/D',$submissionId)||array_key_exists('_amazonConfirmation',$payload))
            throw new \DomainException('Amazon önizleme kimliği doğrulanamadı.');
        return TransactionRetry::run($db,static function()use($db,$company,$actorId,$productKey,$version,$payload,$submissionId,$connectionVersion,$sellerId){
            $db->one('SELECT id FROM companies WHERE id=?'.$db->lock(),[$company]);
            $context=self::context($db,$company,$actorId);
            if(!$context||($connectionVersion!==null&&$connectionVersion!==$context['connectionVersion'])
                ||($sellerId!==null&&$sellerId!==$context['seller']))
                throw new \DomainException('Amazon satıcısı veya bağlantı yetkisi değişti.');
            self::requireCurrent($db,$company,$productKey,$version,$payload,$submissionId);
            if($db->one("SELECT 1 FROM marketplace_publications WHERE company_id=? AND provider='amazontr' AND (product_key=? OR barcode=?)",
                [$company,$productKey,$payload['barcode']]))throw new \DomainException('Amazon ilan başvurusu zaten var.');
            $key=self::key($company,$actorId,$productKey);
            $now=time();
            $proof=[...$context,'product'=>$productKey,'version'=>$version,'submissionId'=>$submissionId,'issuedAt'=>$now,
                'fingerprint'=>bin2hex(random_bytes(32)),'digest'=>hash('sha256',json_encode($payload,JSON_THROW_ON_ERROR))];
            $value=json_encode(['proof'=>$proof,'payload'=>$payload],JSON_THROW_ON_ERROR);
            if($db->one('SELECT version FROM application_preferences WHERE preference_key=?'.$db->lock(),[$key])){
                $db->run('UPDATE application_preferences SET preference_value=?,version=version+1,updated=? WHERE preference_key=?',[$value,$now,$key]);
            }else{
                $db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,?)',[$key,$value,$now]);
            }
            return $proof['fingerprint'];
        });
    }

    /** Resolve the server payload. No Amazon fields are assembled from the confirmation request. */
    public static function confirmed(Database $db,int $company,int $actor,string $product,array $input):array
    {
        $action=$input['action']??null;
        $offer=$action==='amazon-offer-submit';
        $allowed=['provider','action','confirmed','version','submissionId','fingerprint',...($offer?['asin','quantity','priceCents','brand']:[])];
        if((!$offer&&$action!=='submit')||($input['confirmed']??null)!==true||($input['provider']??self::PROVIDER)!==self::PROVIDER
            ||array_diff_key($input,array_flip($allowed))||!is_int($input['version']??null)||!is_string($input['fingerprint']??null))
            throw new \InvalidArgumentException('Amazon gönderimi için doğrulanmış ürün ve açık onay gerekiyor.');
        $saved=self::saved($db,$company,$actor,$product);
        $proof=$saved['proof']??null;
        $payload=$saved['payload']??null;
        if(!is_array($proof)||!is_array($payload)||!is_string($proof['fingerprint']??null)||!hash_equals($proof['fingerprint'],$input['fingerprint'])
            ||$input['version']!==($proof['version']??null)||$offer!==isset($payload['expectedAsin'])
            ||((!$offer||array_key_exists('submissionId',$input))&&($input['submissionId']??null)!==($proof['submissionId']??null)))
            throw new \DomainException('Amazon önizlemesi değişti veya kullanıldı. Yeniden doğrulayın.');
        if($offer&&(($input['asin']??null)!==$payload['expectedAsin']||($input['brand']??null)!==($payload['offerBrand']??null)
            ||($input['quantity']??null)!==self::quantity($payload)||($input['priceCents']??null)!==self::price($payload)))
            throw new \DomainException('Amazon teklifinin ASIN, marka, stok veya fiyatı değişti. Yeniden doğrulayın.');
        return [...$payload,'_amazonConfirmation'=>$proof];
    }

    private static function saved(Database $db,int $company,int $actor,string $product):array
    {
        $row=$db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',
            [self::key($company,$actor,$product)]);
        $saved=json_decode($row['preference_value']??'{}',true,64,JSON_THROW_ON_ERROR);
        return is_array($saved)?$saved:[];
    }

    /** Atomically consume the pending preview in the same transaction that inserts the outbox row. */
    public static function consume(Database $db,int $company,int $actor,string $product,array $proof):void
    {
        if(!$db->pdo->inTransaction())throw new \LogicException('Amazon onay işlemi başlatılamadı.');
        $key=self::key($company,$actor,$product);
        $row=$db->one('SELECT preference_value,version FROM application_preferences WHERE preference_key=?'.$db->lock(),[$key]);
        $saved=json_decode($row['preference_value']??'{}',true,64,JSON_THROW_ON_ERROR);
        if(($saved['proof']??null)!==$proof||!isset($saved['payload']))throw new \DomainException('Amazon onayı artık geçerli değil.');
        $now=time();
        $changed=$db->run('UPDATE application_preferences SET preference_value=?,version=version+1,updated=? WHERE preference_key=? AND version=?',
            [json_encode(['proof'=>$proof,'confirmedAt'=>$now],JSON_THROW_ON_ERROR),$now,$key,$row['version']]);
        if($changed->rowCount()!==1)throw new \DomainException('Amazon onayı işlem sırasında değişti.');
    }

    public static function matches(Database $db,int $company,int $actor,string $product,int $connectionVersion,array $payload,
        bool $queued,bool $sending):bool
    {
        $proof=$payload['_amazonConfirmation']??null;
        unset($payload['_amazonConfirmation']);
        if(!is_array($proof)||($proof['product']??null)!==$product||($proof['connectionVersion']??null)!==$connectionVersion
            ||!is_int($proof['issuedAt']??null)||!is_int($proof['version']??null)||!is_string($proof['submissionId']??null)
            ||($proof['digest']??null)!==hash('sha256',json_encode($payload,JSON_THROW_ON_ERROR)))return false;
        $context=self::context($db,$company,$actor);
        if(!$context||array_intersect_key($proof,$context)!==$context)return false;
        $saved=self::saved($db,$company,$actor,$product);
        $confirmedAt=$saved['confirmedAt']??null;
        if(($saved['proof']??null)!==$proof||$proof['issuedAt']>time())return false;
        if($queued){
            if(!is_int($confirmedAt)||$confirmedAt<$proof['issuedAt']||$confirmedAt>$proof['issuedAt']+self::LIFETIME)return false;
        }elseif(!isset($saved['payload'])||$confirmedAt!==null)return false;
        // Polling is read-only and must keep working after the short preview window expires.
        if($sending){
            if(time()>$proof['issuedAt']+self::LIFETIME)return false;
            self::requireCurrent($db,$company,$product,$proof['version'],$payload,$proof['submissionId']);
        }
        return true;
    }

    private static function quantity(array $payload):mixed
    {
        return $payload['data']['attributes']['fulfillment_availability'][0]['quantity']??null;
    }

    private static function price(array $payload):?int
    {
        return MarketplacePrice::cents($payload['data']['attributes']['purchasable_offer'][0]['our_price'][0]['schedule'][0]['value_with_tax']??null);
    }

    private static function requireCurrent(Database $db,int $company,string $product,int $version,array $payload,string $submissionId):void
    {
        (new InventoryVisibility($db))->requireVisible($company,$product);
        $card=InventoryProductContent::product($db,$company,$product);
        $sku=StockGatewayReceipt::code($payload['sku']??null);
        $ean=$payload['barcode']??null;
        $attrs=$payload['data']['attributes']??[];
        $quantity=self::quantity($payload);$price=self::price($payload);
        $market=DirectMarketplaceReadClient::AMAZON_TURKEY;
        if($card['product_key']!==$product||$sku!==$card['sku']||!is_string($ean)||$ean!==$card['barcode']||strlen($ean)!==13
            ||!InventoryCatalog::validGtin($ean)||array_key_exists('cardBarcode',$payload)||!is_int($quantity)||$quantity<1||$quantity>100000000
            ||!$price||$price>100000000000||($attrs['fulfillment_availability'][0]['fulfillment_channel_code']??null)!=='DEFAULT'
            ||($attrs['purchasable_offer'][0]['marketplace_id']??null)!==$market||($attrs['purchasable_offer'][0]['currency']??null)!=='TRY')
            throw new \DomainException('Amazon ilanı kartın satıcı kodu, barkodu, stok ve fiyatıyla doğrulanamadı.');
        $row=$db->one('SELECT version,payload FROM inventory_product_content WHERE company_id=? AND product_key=?'.$db->lock(),[$company,$product]);
        $content=json_decode($row['payload']??'{}',true,64,JSON_THROW_ON_ERROR);
        if((int)($row['version']??0)!==$version||!empty($content['variants']))
            throw new \DomainException('Ürün veya taslak değişti. Amazon önizlemesini yenileyin.');
        InventoryPublicationProfile::requireChannel($content['publication']??null,self::PROVIDER,['quantity'=>$quantity,'priceCents'=>$price]);
        if(isset($payload['expectedAsin'])){
            AmazonCatalogOfferGrant::fingerprint($payload);
            if(($payload['previewId']??null)!==$submissionId)throw new \DomainException('Amazon teklif kimliği değişti.');
        }else{
            $draft=$content['listingDrafts'][self::PROVIDER]??null;
            $identifier=$attrs['externally_assigned_product_identifier'][0]??[];
            if(!$draft||($payload['data']['requirements']??null)!=='LISTING'||isset($payload['previewId'])
                ||($identifier['value']??null)!==$ean||($identifier['marketplace_id']??null)!==$market||($identifier['type']??null)!=='ean'
                ||($draft['categoryId']??null)!==($payload['data']['productType']??null)
                ||($draft['quantity']??null)!==$quantity||($draft['priceCents']??null)!==$price)
                throw new \DomainException('Amazon yeni ürün taslağı, fiyatı veya EAN bilgisi değişti.');
        }
        if($db->one("SELECT 1 FROM inventory_listings WHERE company_id=? AND provider='Amazon Türkiye'
            AND (product_key=? OR sku=?) AND remote_id NOT LIKE 'order-sku:%' LIMIT 1",[$company,$product,$sku]))
            throw new \DomainException('Bu ürünün Amazon ilanı zaten var.');
    }
}

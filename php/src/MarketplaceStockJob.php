<?php
declare(strict_types=1);
namespace Omnigo;

/** Legacy client IDs cannot contain a colon. A pilot request permanently records its destination. */
final class MarketplaceStockJob
{
    public const DIRECT_WRITES=['ciceksepeti'=>'Çiçeksepeti','mediamarkt'=>'MediaMarkt Türkiye','amazontr'=>'Amazon Türkiye','teknosa'=>'Teknosa'];

    public static function writeScope(Database $db,int $company,string $provider):bool
    {
        return match($provider){
            'shopify'=>false,
            'teknosa'=>(new UpcomingPayoutStore($db))->fiesta()===$company,
            default=>true,
        };
    }
    public const CHANNELS=['hepsiburada'=>'Hepsiburada','n11'=>'n11','trendyol'=>'Trendyol','pazarama'=>'Pazarama','pttavm'=>'PTT AVM','koctas'=>'Koçtaş','idefix'=>'idefix',...self::DIRECT_WRITES,'shopify'=>'Shopify'];

    public static function connectionVersion(Database $db,int $company,string $provider):?int
    {
        if($provider==='shopify')return null;
        if(isset(self::DIRECT_WRITES[$provider]))return (new DirectMarketplaceStore($db))->version($company,$provider);
        $row=$db->one('SELECT version FROM records WHERE company_id=? AND kind=?',[$company,'integration_'.$provider]);
        return $row?(int)$row['version']:null;
    }

    public static function directCatalog(Database $db,int $company,string $provider,int $now):array
    {
        if(!self::writeScope($db,$company,$provider))return ['state'=>'unverified','startedAt'=>null,'cutoffAt'=>null];
        $proof=self::directCatalogRead($db,$company,$provider,$now);
        unset($proof['complete']);
        return $proof;
    }

    public static function directCatalogRead(Database $db,int $company,string $provider,int $now,bool $activeProducts=false):array
    {
        $row=$db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',[
            DirectMarketplaceSyncAdapter::stateKey($company,$provider,'stock'),
        ]);
        $state=json_decode($row['preference_value']??'{}',true,64,JSON_THROW_ON_ERROR);
        $done=strtotime($state['lastCompletedAt']??'');
        $start=$state['catalogPassStartedAt']??null;
        $job=$db->one("SELECT last_success,error FROM inventory_catalog_jobs WHERE company_id=? AND provider=?",[$company,$provider]);
        $completedWindow=$provider==='amazontr'?3600:1800;
        $recoveringCatalog=false;
        // A successful retry page clears jobs.error before the complete pass clears the catalogue error.
        // Retain only the still-fresh, previously verified pass on the same connection during recovery.
        if(($provider==='amazontr'||($provider==='ciceksepeti'&&is_int($start)
                &&$start>=$now-$completedWindow&&($state['catalogFullCoverage']??false)===true))
            &&$done!==false&&($state['catalogStartedAt']??0)>$done&&!empty($job['error'])){
            $recoveringCatalog=(bool)$db->one("SELECT 1 FROM jobs WHERE company_id=? AND provider=? AND state IN ('pending','running') AND error IS NULL",
                [$company,DirectMarketplaceTransfers::jobs($provider)['stock']]);
        }
        // A rate-limited request supplies no new data. Only the read-only product list may
        // continue showing the last complete pass, with its original time and expiry.
        if($activeProducts&&$provider==='ciceksepeti'&&is_int($start)&&$start>=$now-$completedWindow
            &&($state['catalogFullCoverage']??false)===true&&($job['error']??null)===SyncQueue::FLOWER_CATALOG_RATE_LIMIT){
            $recoveringCatalog=$recoveringCatalog||(bool)$db->one("SELECT 1 FROM jobs WHERE company_id=? AND provider=?
                AND state IN ('pending','running') AND error=?",[$company,DirectMarketplaceTransfers::jobs($provider)['stock'],$job['error']]);
        }
        $sameConnection=isset($state['connectionVersion'])&&$state['connectionVersion']===self::connectionVersion($db,$company,$provider);
        $fresh=$done!==false&&$done>=$now-$completedWindow&&$done<=$now+300&&is_int($start)&&$start<=$done
            &&$done===strtotime($job['last_success']??'')&&(empty($job['error'])||$recoveringCatalog)
            &&$sameConnection;
        $complete=($state['catalogFullCoverage']??false)===true;
        $verified=$complete?$start:($state['catalogLastVerifiedStart']??null);
        // A completed Amazon pass can contain early pages read more than
        // 30 minutes before the last page. Writes still validate the exact live offer.
        $listingWindow=$provider==='amazontr'?7200:1800;
        $active=$state['catalogActiveCoverage']??null;
        $includeActive=$activeProducts&&$fresh&&$start>=$now-$listingWindow
            &&in_array($provider,['mediamarkt','teknosa'],true)&&is_array($active)&&($active['startedAt']??null)===$start;
        return ['state'=>$fresh?'verified':'unverified','startedAt'=>$fresh?$start:null,
            ...($includeActive?['activeOffers'=>$active]:[]),
            'cutoffAt'=>$fresh?max($start,$now-$listingWindow):null,
            'complete'=>$fresh&&$start>=$now-$listingWindow&&$complete,
            'lastVerifiedStart'=>$sameConnection&&$done!==false&&is_int($verified)&&$verified>0&&$verified<=$done&&$done<=$now+300?$verified:null];
    }

    public static function origin(string $request): ?string
    {
        if(!str_starts_with($request,'pilot:'))return null;
        $parts=explode(':',$request,3);
        if(count($parts)!==3||!isset(self::CHANNELS[$parts[1]]))throw new \DomainException('Stok işleminin pazaryeri doğrulanamadı.');
        return $parts[1];
    }

    public static function transferRequestId(string $id,string $kind,string $channel,string $listing,?string $stockToken=null): string
    {
        $hash=hash('sha256',$id.':'.$kind.':'.$channel.':'.$listing);
        return $kind==='stock'&&$stockToken!==null?$stockToken.'-'.substr($hash,0,16):substr($hash,0,32);
    }

    public static function allowed(Database $db,MarketplaceStockPilot $pilot,int $company):bool
    {
        $row=$db->one('SELECT id,name FROM companies WHERE id=?',[$company]);
        if(!$row||CustomerPermissions::usesEntegra($db,$company,$row['name']))return false;
        if(IntegrationImportSchema::tableAvailable($db,'marketplace_model_access','enabled')){
            $override=$db->one('SELECT enabled FROM marketplace_model_access WHERE company_id=?',[$company]);
            if($override)return (bool)$override['enabled'];
        }
        return $pilot->enabled($row);
    }

    public static function pazaramaEnabled(Database $db,MarketplaceStockPilot $pilot,int $company):bool
    {
        $row=$db->one('SELECT id,name FROM companies WHERE id=?',[$company]);
        return $row&&!CustomerPermissions::usesEntegra($db,$company,$row['name'])&&$pilot->pazaramaEnabled($row);
    }

    public static function read(object $gateway,array $config,string $sku,string $remoteId,int $deadline):array
    {
        if($gateway instanceof ShopifyStockGateway||$gateway instanceof TrendyolStockGateway||$gateway instanceof HepsiburadaStockGateway)return $gateway->read($config,$sku,$deadline,$remoteId);
        return $gateway instanceof PazaramaStockGateway||$gateway instanceof PttavmStockGateway||$gateway instanceof KoctasStockGateway||$gateway instanceof IdefixStockGateway||$gateway instanceof CiceksepetiStockGateway||$gateway instanceof MediaMarktStockGateway?$gateway->read($config,$sku,$deadline,$remoteId):$gateway->read($config,$sku,$deadline);
    }

    public static function gateway(string $provider,?Database $db=null,?int $company=null): MarketplaceStockGateway
    {
        return match($provider){
            'hepsiburada'=>new HepsiburadaStockGateway(),
            'n11'=>new N11StockGateway(),
            'trendyol'=>new TrendyolStockGateway(),
            'pazarama'=>self::pazaramaGateway($db,$company),
            'pttavm','koctas','idefix','ciceksepeti','mediamarkt','amazontr','teknosa'=>self::additionalGateway($provider,$db,$company),
            default=>throw new \DomainException('Bu pazaryerinde stok gönderimi desteklenmiyor.'),
        };
    }

    private static function additionalGateway(string $provider,?Database $db,?int $company):MarketplaceStockGateway
    {
        if(!$db||!$company)throw new \DomainException('Pazaryeri mağaza kapsamı doğrulanamadı.');
        $gate=MarketplaceProviderWrites::gate($db,$company,$provider);
        return match($provider){
            'pttavm'=>new PttavmStockGateway(barcodeResolver:fn($sku,$remote)=>MarketplaceProviderWrites::pttBarcode($db,$company,$sku,$remote),gate:$gate),
            'koctas'=>new KoctasStockGateway(gate:$gate),
            'idefix'=>new IdefixStockGateway(gate:$gate),
            'teknosa'=>new MediaMarktStockGateway(gate:MarketplaceProviderWrites::gate($db,$company,$provider,60),provider:'teknosa'),
            'mediamarkt'=>new MediaMarktStockGateway(gate:MarketplaceProviderWrites::gate($db,$company,$provider,60)),
            'ciceksepeti'=>new CiceksepetiStockGateway(gate:MarketplaceProviderWrites::gate($db,$company,$provider,5)),
            'amazontr'=>new AmazonTurkeyStockGateway(gate:MarketplaceProviderWrites::gate($db,$company,$provider,5)),
        };
    }

    private static function pazaramaGateway(?Database $db,?int $company): PazaramaStockGateway
    {
        if(!$db||!$company)throw new \DomainException('Pazarama mağaza kapsamı doğrulanamadı.');
        return new PazaramaStockGateway(writeGate:static function(int $deadline,callable $send)use($db,$company){
            $gate=new ProviderRequestGate($db);
            if(!IntegrationImportSchema::tableAvailable($db,'provider_request_gates','company_id'))throw new MarketplaceStockFailure(retryable:true);
            try{$token=$gate->acquire($company,'pazarama',$deadline);}
            catch(ProviderRequestDeferred $error){
                throw new MarketplaceStockFailure(retryable:true,retryAfter:max(10,$error->retryAt-time()),writeDeferred:true);
            }
            $cooldown=10;
            try{return $send();}
            catch(MarketplaceStockFailure $error){
                if($error->retryable)$cooldown=max($cooldown,$error->retryAfter);
                throw $error;
            }finally{$gate->release($company,'pazarama',$token,cooldown:$cooldown);}
        });
    }

    public static function configuration(Database $db,IntegrationVault $vault,int $company,string $provider): ?array
    {
        if(!self::writeScope($db,$company,$provider))return null;
        if(isset(self::DIRECT_WRITES[$provider])){
            $fields=(new DirectMarketplaceStore($db))->read($company,$provider)['fields']??[];
            return self::directWriteEnabled($provider,$fields)?$fields+['enabled'=>true]:null;
        }
        $config=$vault->get($company,$provider);
        if($provider==='pttavm'&&is_array($config)&&!empty($config['enabled'])&&empty($config['sellerId'])){
            // Access tokens are merchant scoped. Resolve the missing identity with the same
            // connection, without rotating credentials or changing the stored connection.
            $config=self::gateway($provider,$db,$company)->configuration($config,time()+12);
        }
        if($provider==='idefix'&&is_array($config)){
            unset($config['_idefixStockApproved']);
            $config['_idefixWriteApproved']=MarketplaceProviderWrites::idefixApproved($db,$company);
        }
        if($provider==='n11'&&is_array($config)){
            $record=$db->one("SELECT payload FROM records WHERE company_id=? AND kind='sync_n11'",[$company]);
            $state=json_decode($record['payload']??'{}',true,64,JSON_THROW_ON_ERROR);
            $seller=$state['sellerId']??null;
            if($seller===null&&!empty($config['enabled'])&&!empty($config['apiKey'])&&!empty($config['apiSecret'])){
                // A new merchant can list products before receiving a first order.
                $auth=N11Credentials::fromArray($config);
                $catalog=(new StockGatewayHttp(null))->request('GET','https://api.n11.com/ms/product-query?sender=SELLER&page=0&size=2',
                    ['appKey: '.$auth->apiKey,'appSecret: '.$auth->apiSecret],null,time()+6);
                $ids=[];
                foreach($catalog['content']??[] as $row){
                    if(($row['sender']??null)!=='SELLER')throw new \DomainException('n11 satıcı deposu doğrulanamadı.');
                    $ids[]=StockGatewayReceipt::seller($row['sellerId']??null);
                }
                if(count(array_unique($ids))===1)$seller=$ids[0];
            }
            try{$config['sellerId']=StockGatewayReceipt::seller($seller);}
            catch(\DomainException){throw new \DomainException('n11 satıcı kimliği henüz sipariş aktarımından doğrulanamadı. Kimlik doğrulandıktan sonra stok gönderilebilir.');}
        }
        return $config;
    }

    public static function directWriteEnabled(string $provider,array $fields):bool
    {
        if(!empty($fields['removed']))return false;
        return match($provider){
            'amazontr'=>!empty($fields['sellerId'])&&!empty($fields['clientId'])&&!empty($fields['clientSecret'])&&!empty($fields['refreshToken']),
            'ciceksepeti'=>!empty($fields['sellerId'])&&!empty($fields['apiKey'])&&($fields['environment']??null)==='production',
            'teknosa'=>!empty($fields['shopId'])&&!empty($fields['apiKey']),
            'mediamarkt'=>!empty($fields['apiHost'])&&!empty($fields['shopId'])&&!empty($fields['apiKey']),
            default=>false,
        };
    }
}

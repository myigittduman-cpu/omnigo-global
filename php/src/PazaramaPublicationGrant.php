<?php
declare(strict_types=1);
namespace Omnigo;

/**
 * Fiesta's explicit seller authorization for product/create only.
 * Never infer listing permission from a stock transfer, catalog read or a saved bearer token.
 */
final class PazaramaPublicationGrant
{
    private const BASIS='pazarama_merchant_oauth';
    private const OPERATION='product/create';
    private const REQUIRED_SCOPE='merchantgatewayapi.fullaccess';
    private const ISSUER='https://isortagimgiris.pazarama.com';
    private const AUDIENCE='merchantgatewayapi';

    /** Returns a non-secret approval record for the existing store-scoped approval store. */
    public static function issue(Database $db,IntegrationVault $vault,int $company,int $actor,int $version,
        string $expectedSeller,bool $confirmed,int $deadline,?PazaramaAuthClient $auth=null):array
    {
        if(!$confirmed||$version<1||!self::authorized($db,$company,$actor))
            throw new \DomainException('Pazarama ürün ekleme için mağaza yöneticisi onayı gerekiyor.');
        $current=static fn()=>(int)($db->one("SELECT version FROM records WHERE company_id=? AND kind='integration_pazarama'",[$company])['version']??0);
        if($current()!==$version)throw new \DomainException('Pazarama bağlantısı değişti.');
        $config=$vault->get($company,'pazarama')??[];
        $credentials=PazaramaCredentials::fromArray($config);
        if($expectedSeller!==$credentials->sellerId||!self::production($config))
            throw new \DomainException('Pazarama üretim mağazası doğrulanamadı.');
        self::connection(new PazaramaStockGateway(auth:$auth),$config,$deadline);
        if($current()!==$version)throw new \DomainException('Pazarama bağlantısı değişti.');
        return ['basis'=>self::BASIS,'scope'=>self::OPERATION,'grantedScope'=>self::REQUIRED_SCOPE,
            'issuer'=>self::ISSUER,'audience'=>self::AUDIENCE,
            'companyId'=>$company,'sellerId'=>$credentials->sellerId,'connectionVersion'=>$version,
            'clientFingerprint'=>hash('sha256',$credentials->apiKey),'actorId'=>$actor,
            'integrator'=>'omnigo_dev','approved'=>true,'verifiedAt'=>time()];
    }

    private static function authorized(Database $db,int $company,int $actor):bool
    {
        if($actor<=0||(new UpcomingPayoutStore($db))->fiesta()!==$company||!InventoryWorkflow::enabled($db,$company))return false;
        $user=$db->one("SELECT id,role FROM users WHERE id=? AND role='admin'",[$actor]);
        return $user!==null&&(new Security($db,[]))->active($actor)&&(new CustomerPermissions($db,$company))->allows($user,'inventory');
    }

    private static function production(array $config):bool
    {
        return ($config['enabled']??null)===true&&in_array($config['environment']??'production',['production','prod'],true);
    }

    public static function isMerchantGrant(array $approval):bool
    {
        return ($approval['basis']??null)===self::BASIS;
    }

    public static function matches(Database $db,int $company,int $version,array $config,array $approval):bool
    {
        if(!self::isMerchantGrant($approval)||($approval['scope']??null)!==self::OPERATION||
            ($approval['approved']??null)!==true||($approval['integrator']??null)!=='omnigo_dev'||
            ($approval['issuer']??null)!==self::ISSUER||($approval['audience']??null)!==self::AUDIENCE||
            ($approval['grantedScope']??null)!==self::REQUIRED_SCOPE||($approval['companyId']??null)!==$company||
            $version<1||($approval['connectionVersion']??null)!==$version||!self::production($config)||
            !is_int($approval['verifiedAt']??null)||$approval['verifiedAt']<=0||$approval['verifiedAt']>time()||
            !is_int($approval['actorId']??null)||!self::authorized($db,$company,$approval['actorId']))return false;
        try{$credentials=PazaramaCredentials::fromArray($config);}
        catch(\InvalidArgumentException){return false;}
        return ($approval['sellerId']??null)===$credentials->sellerId&&
            ($approval['clientFingerprint']??null)===hash('sha256',$credentials->apiKey);
    }

    /** Only examine tokens obtained from the fixed Pazarama TLS endpoint for the configured seller. */
    public static function connection(PazaramaStockGateway $gateway,array $config,int $deadline):array
    {
        if(!self::production($config))throw new \DomainException('Pazarama üretim bağlantısı gerekiyor.');
        [$seller,$headers]=$gateway->connection($config,$deadline);
        $authorization=$headers[0]??'';
        $prefix='Authorization: Bearer ';
        if(!str_starts_with($authorization,$prefix))throw new \DomainException('Pazarama oturumu doğrulanamadı.');
        $parts=explode('.',substr($authorization,strlen($prefix)));
        $decoded=base64_decode(strtr($parts[1]??'','-_','+/'),true);
        $claims=$decoded===false?null:json_decode($decoded,true,16);
        $scope=$claims['scope']??[];
        if(is_string($scope))$scope=explode(' ',$scope);
        $audience=$claims['aud']??[];
        if(is_string($audience))$audience=[$audience];
        $credentials=PazaramaCredentials::fromArray($config);
        $now=time();
        if(($claims['iss']??null)!==self::ISSUER||
            !is_array($audience)||!array_is_list($audience)||!in_array(self::AUDIENCE,$audience,true)||
            !is_array($scope)||!array_is_list($scope)||!in_array(self::REQUIRED_SCOPE,$scope,true)||
            !is_int($claims['nbf']??null)||$claims['nbf']>$now+2||
            !is_int($claims['exp']??null)||$claims['exp']<=$now+15||
            !is_string($claims['client_seller_id']??null)||strtolower($claims['client_seller_id'])!==$credentials->sellerId||
            ($claims['client_id']??null)!==$credentials->apiKey||$seller!==$credentials->sellerId)
            throw new \DomainException('Pazarama ürün ekleme kapsamı veya satıcı doğrulanamadı.');
        // Do not use a new token before its validity window, even for a catalogue read.
        if($claims['nbf']>$now){
            if($claims['nbf']>=$deadline)throw new MarketplaceStockFailure(retryable:true,writeDeferred:true);
            sleep($claims['nbf']-$now);
        }
        $checkedAt=time();
        if($checkedAt<$claims['nbf']||$checkedAt+15>=$claims['exp']||$checkedAt>=$deadline)
            throw new MarketplaceStockFailure(retryable:true,writeDeferred:true);
        return [$seller,$headers];
    }
}

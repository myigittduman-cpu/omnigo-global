<?php
declare(strict_types=1);
namespace Omnigo;

/** An explicit grant always takes precedence. A confirmed first submission is not evidence of success. */
final class HepsiburadaPublicationCheck
{
    public const OFFER='fastlisting';
    public const IMPORT='import';

    /** Normalize only Fiesta's production approval labels. The API headers and receipt identity stay unchanged. */
    public static function integratorName(Database $db,int $company,int $version,array $config,string $name):string
    {
        if($name==='vizyona_dev'&&in_array(trim((string)($config['userAgent']??'')),['vizyona_dev','omnigo_dev'],true)
            &&self::identity($db,$company,$version,$config)!==null)return 'omnigo_dev';
        return $name;
    }

    public static function identity(Database $db,int $company,int $version,array $config):?string
    {
        if($version<1||($config['enabled']??null)!==true||($config['environment']??'production')!=='production'||
            (new UpcomingPayoutStore($db))->fiesta()!==$company||!InventoryWorkflow::enabled($db,$company))return null;
        try{$credentials=HepsiburadaCredentials::fromArray($config);}
        catch(\InvalidArgumentException){return null;}
        return hash('sha256',json_encode([$company,$version,'production',$credentials->merchantId,
            $credentials->username,$credentials->userAgent],JSON_THROW_ON_ERROR));
    }

    public static function automatic(Database $db,int $company,int $version,array $config):?string
    {
        $identity=self::identity($db,$company,$version,$config);
        if($identity===null)return null;
        // Even an unreadable manual decision must not be replaced with an automatic approval.
        if($db->one("SELECT 1 FROM records WHERE company_id=? AND kind='hepsiburada_publication_access'",[$company]))return null;
        if(IntegrationImportSchema::tableAvailable($db,'application_preferences','preference_value')&&
            $db->one('SELECT 1 FROM application_preferences WHERE preference_key=?',[
                MarketplacePublicationAccess::preferenceKey($company,'hepsiburada')]))return null;
        return $identity;
    }

    public static function requireActor(Database $db,int $company,int $actor):void
    {
        $user=$db->one("SELECT id,role FROM users WHERE role='admin' AND id=?",[$actor]);
        if(!$user||!(new Security($db,[]))->active($actor))
            throw new \DomainException('İlan için etkin bir yönetici hesabı gerekiyor.');
        (new CustomerPermissions($db,$company))->require($user,'inventory');
    }

    /** Keep catalog additions and existing catalog offers independent, including after a credential change. */
    public static function evidence(Database $db,int $company,int $version,string $identity):array
    {
        $state=[self::OFFER=>'unverified',self::IMPORT=>'unverified'];
        $rows=$db->all("SELECT payload,state,receipt FROM marketplace_publications WHERE company_id=?
            AND provider='hepsiburada' AND connection_version=? ORDER BY created DESC, CASE WHEN state='rejected' THEN 0 ELSE 1 END",[$company,$version]);
        foreach($rows as $row){
            $item=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
            if(($item['_hbConnection']??null)!==$identity)continue;
            $operation=($item['fastListing']??false)===true?self::OFFER:self::IMPORT;
            if(isset($item['_hbRejectedOffer']['receipt'])&&$state[self::OFFER]==='unverified')$state[self::OFFER]='received';
            if(in_array($state[$operation],['verified','denied'],true))continue;
            if(!empty($item['_hbDenied']))$state[$operation]='denied';
            elseif($row['state']==='approved'&&$row['receipt']!=='')$state[$operation]='verified';
            elseif($operation===self::OFFER&&$state[$operation]==='unverified'&&$row['state']==='rejected'&&
                $row['receipt']!==''&&!empty($item['_hbIssue']))$state[$operation]='received';
            elseif($operation===self::IMPORT&&$row['receipt']!==''&&($item['_hbAcceptedReceipt']??null)===$row['receipt']&&
                in_array($row['state'],['waiting','action_required','match_queued','match_waiting'],true))$state[$operation]='accepted';
            elseif($state[$operation]!=='accepted'&&!in_array($row['state'],['rejected','approved'],true))$state[$operation]='pending';
        }
        return $state;
    }

    public static function bind(Database $db,int $company,int $actor,int $version,array $config,array $item):array
    {
        $identity=self::automatic($db,$company,$version,$config);
        if($identity===null)return $item;
        self::requireActor($db,$company,$actor);
        $operation=!empty($item['fastListing'])?self::OFFER:self::IMPORT;
        $status=self::evidence($db,$company,$version,$identity)[$operation];
        if($status==='pending')throw new \DomainException('Bu işlem için ilk Hepsiburada gönderiminin sonucu bekleniyor.');
        if($status==='denied')throw new \DomainException('Hepsiburada gönderim iznini reddetti. Mağaza bağlantısını kontrol edin.');
        $item['_hbConnection']=$identity;
        return $item;
    }

    public static function requireBinding(Database $db,int $company,int $version,array $config,array $item):void
    {
        $identity=self::automatic($db,$company,$version,$config);
        if($identity===null&&!isset($item['_hbConnection']))return;
        if($identity===null||($item['_hbConnection']??null)!==$identity)
            throw new \DomainException('Hepsiburada mağaza bağlantısı değişti. İlanı tekrar kontrol edin.');
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

/** External links for administrators and for companies with shortcuts enabled. */
final class WorkspaceOperationShortcuts
{
    private const SELLER_PANELS=[
        'Hepsiburada'=>'https://merchant.hepsiburada.com/',
        'n11'=>'https://so.n11.com/selleroffice/',
        'idefix'=>'https://satici.idefix.com/auth/login',
        'PTT AVM'=>'https://merchant.pttavm.com/magaza-giris',
        'Pazarama'=>'https://isortagim.pazarama.com/',
        'Koçtaş'=>'https://satisortagim.koctas.com.tr/',
        'Trendyol'=>'https://partner.trendyol.com/auth/login',
        'Amazon Türkiye'=>'https://sellercentral.amazon.com.tr/home',
        'Çiçeksepeti'=>'https://seller.ciceksepeti.com/',
        'Teknosa'=>'https://teknosatr-prod.mirakl.net/',
    ];

    public static function preferenceKey(int $user): string
    {
        return 'workspace_operation_shortcuts:'.$user;
    }

    public static function companyPreferenceKey(int $company): string
    {
        return 'workspace_operation_shortcuts_company:'.$company;
    }

    public static function read(Database $db,array $user,int $company,array $channels): ?array
    {
        $actor=(int)($user['id']??0);
        $role=$user['role']??null;
        if($actor<1||$company<1)return null;
        $admin=$role==='admin';
        if(!$admin&&($role!=='client'||(int)($user['company_id']??0)!==$company))return null;

        $companyKey=self::companyPreferenceKey($company);
        $personalKey=self::preferenceKey($actor);
        $keys=$admin?[$companyKey,$personalKey]:[$companyKey];
        $placeholders=implode(',',array_fill(0,count($keys),'?'));
        try{
            $rows=$db->all("SELECT preference_key,preference_value FROM application_preferences WHERE preference_key IN ($placeholders)",$keys);
        }catch(\PDOException $error){
            error_log('Omnigo operation shortcuts: '.get_class($error));
            return null;
        }

        $preferences=[];
        foreach($rows as $row){
            try{
                $preference=json_decode($row['preference_value'],true,8,JSON_THROW_ON_ERROR);
                if(is_array($preference))$preferences[$row['preference_key']]=$preference;
            }catch(\JsonException $error){
                error_log('Omnigo operation shortcuts: '.get_class($error));
            }
        }
        if(!$admin&&!isset($preferences[$companyKey]))return null;
        $mailboxes=[];
        $fiesta=(new UpcomingPayoutStore($db))->fiesta();
        foreach($fiesta===$company?[$personalKey,$companyKey]:[] as $key){
            $preference=$preferences[$key]??[];
            if(($preference['mailCompanyId']??null)!==$company||!is_array($preference['mailboxes']??null))continue;
            foreach($preference['mailboxes'] as $address){
                if(is_string($address)&&filter_var($address,FILTER_VALIDATE_EMAIL)!==false)$mailboxes[]=$address;
            }
            break;
        }

        $panels=[];
        foreach($channels as $channel){
            $name=$channel['name']??'';
            if(isset(self::SELLER_PANELS[$name])&&MarketplaceVisibility::visible($name)&&empty($channel['hidden'])
                &&in_array($channel['connection']??'',['connected','syncing','checking','review','error'],true)){
                $panels[$name]=self::SELLER_PANELS[$name];
            }
        }

        $store=new DirectMarketplaceStore($db);
        $providers=DirectMarketplaceConnections::PROVIDERS;
        if(ShopifyStoreScope::available($db,$company))$providers['shopify']=DirectMarketplaceConnections::SHOPIFY;
        if(MarketplaceVisibility::visible('Teknosa')&&$fiesta===$company)
            $providers['teknosa']=DirectMarketplaceConnections::TEKNOSA;
        foreach($providers as $provider=>$definition){
            $name=$definition['name'];
            if(!MarketplaceVisibility::visible($name))continue;
            try{$record=$store->read($company,$provider);}
            catch(\JsonException|\RuntimeException $error){
                error_log('Omnigo seller shortcuts: '.get_class($error));
                continue;
            }
            $fields=$record['fields']??[];
            if(!empty($fields['hidden'])||!empty($fields['removed'])||empty($fields[$definition['fields'][0][0]]))continue;
            $mediaMarktHost=$fields['apiHost']??null;
            $shopifyDomain=$fields['shopDomain']??null;
            $url=match($provider){
                'mediamarkt'=>is_string($mediaMarktHost)&&preg_match('~^https://mediamarkt[a-z0-9-]*\.mirakl\.net$~iD',$mediaMarktHost)===1?$mediaMarktHost.'/login':null,
                'shopify'=>is_string($shopifyDomain)&&preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.myshopify\.com$/D',$shopifyDomain)===1
                    ?'https://'.$shopifyDomain.'/admin':null,
                default=>self::SELLER_PANELS[$name]??null,
            };
            if($url!==null)$panels[$name]=$url;
        }

        $marketplaces=[];
        foreach($panels as $name=>$url)$marketplaces[]=['name'=>$name,'url'=>$url];
        return ['mailboxes'=>array_values(array_unique($mailboxes)),'marketplaces'=>$marketplaces];
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

/** Read-side separation only. Import jobs and stored marketplace records keep their original providers. */
final class ShopifyPageScope
{
    public static function visible(Database $db,int $company,array $user,array $access,?DirectMarketplaceConnections $connections=null):bool
    {
        if(!ShopifyStoreScope::available($db,$company))return false;
        if($user['role']==='admin')return true;
        if((int)($user['company_id']??0)!==$company)return false;
        foreach(['overview','overviewSales','analytics','orders','returns','payments','fileCenter','connections'] as $page){
            $grant=$access['grants'][$page]??[];
            if(($access['pages'][$page]??null)!=='shown'||empty($grant['view']))continue;
            if($page==='returns'&&empty($grant[CustomerTableVisibility::CANCELLATIONS])&&empty($grant[CustomerTableVisibility::RETURNS]))continue;
            if($page==='fileCenter'&&!in_array($page,$access['setupOptions']['live']??[$page],true))continue;
            try{
                $store=($connections??new DirectMarketplaceConnections($db))->status($company,'shopify');
                return $store['selected']&&!$store['hidden'];
            }catch(\Throwable $error){
                error_log('Shopify navigation unavailable for company '.$company.' ('.get_class($error).')');
                return false;
            }
        }
        return false;
    }

    public static function requireAvailable(Database $db,int $company,array $user):void
    {
        $policy=new CustomerPermissions($db,$company);
        $allowed=$user['role']==='admin'?ShopifyStoreScope::available($db,$company)
            :self::visible($db,$company,$user,$policy->access($user));
        if(!$allowed||$policy->isVizyona())Http::fail(404,'Mağaza bulunamadı.');
    }

    public static function rows(array $rows,string $field,bool $shopify):array
    {
        return array_values(array_filter($rows,static fn(array $row):bool=>
            (strcasecmp((string)($row[$field]??''),'Shopify')===0)===$shopify));
    }

    public static function names(array $names,bool $shopify):array
    {
        return array_values(array_filter($names,static fn(string $name):bool=>($name==='Shopify')===$shopify));
    }

    /** Direct stores do not have a legacy channels record. Keep completed sales after a disconnect. */
    public static function salesChannels(Database $db,int $company,array $user):array
    {
        self::requireAvailable($db,$company,$user);
        $store=(new DirectMarketplaceConnections($db))->status($company,'shopify');
        $state=ShopifySales::state($db,$company);
        if(!$store['selected']&&!$state)return [];
        return [[
            'name'=>'Shopify','storeName'=>$store['storeName'],'selected'=>$store['selected'],
            'status'=>$store['selected']?'active':'inactive','historical'=>!$store['selected'],
            'hidden'=>$store['hidden']||!$store['selected'],'lastSyncAt'=>$state['watermark']??null,
            'connection'=>!$store['configured']?'not_connected':($state?'connected':'syncing'),
        ]];
    }
}

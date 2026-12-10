<?php
declare(strict_types=1);
namespace Omnigo;

final class ShopifyStoreScope
{
    public static function available(Database $db,int $company):bool
    {
        $row=$db->one('SELECT name FROM companies WHERE id=?',[$company]);
        if(!$row || $company===1)return false;
        $name=mb_strtolower(strtr(trim($row['name']),['İ'=>'i','I'=>'i']));
        return !in_array($name,['vizyona','vizyona beyaz eşya','vizyon beyaz eşya'],true);
    }

    /** Keep both directions reserved across disconnects so historical orders stay in their tenant. */
    public static function bind(Database $db,int $company,string $domain):void
    {
        $insert=$db->mysql()?'INSERT IGNORE':'INSERT OR IGNORE';
        foreach(['shopify_domain:'.$domain=>(string)$company,'shopify_company:'.$company=>$domain] as $key=>$value){
            $db->run("$insert INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,?)",[$key,$value,time()]);
            $stored=$db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?'.$db->lock(),[$key]);
            if(($stored['preference_value']??null)!==$value)Http::fail(409,'Shopify mağazasının mevcut Omnigo bağlantısını kontrol edin.');
        }
    }
}

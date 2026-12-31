<?php
declare(strict_types=1);
namespace Omnigo;

/** The deployment allowlist is independent of domains editable by a store manager. */
final class WebsiteDomainLogin
{

    private static function configured():array
    {
        $raw=WebsiteDeploymentSettings::value('OMNIGO_WEBSITE_LOGIN_DOMAINS','loginDomains');
        $rows=[4=>['host'=>'www.fiestaankastre.com','store'=>'fiesta']];
        if($raw==='')return $rows;
        $extra=json_decode($raw,true,5,JSON_THROW_ON_ERROR);
        if(!is_array($extra))throw new \UnexpectedValueException();
        $hosts=['www.fiestaankastre.com'];$stores=['fiesta'];
        foreach($extra as $id=>$item){
            $host=$item['host']??null;$store=$item['store']??null;
            if(!is_int($id)||$id<1||isset($rows[$id])||!is_string($host)||strlen($host)>253||
                !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D',$host)||
                str_ends_with('.'.$host,'.omnigoglobal.com')||!is_string($store)||!preg_match('/^[a-z][a-z0-9-]{0,49}$/D',$store)||
                in_array($host,$hosts,true)||in_array($store,$stores,true))throw new \UnexpectedValueException();
            $hosts[]=$host;$stores[]=$store;
            $rows[$id]=['host'=>$host,'store'=>$store];
        }
        return $rows;
    }

    public static function registration(int $company):?array
    {
        return self::configured()[$company]??null;
    }

    public static function loginUrl(Database $db,int $company):?string
    {
        $host=self::registration($company)['host']??null;
        if(!$host||!$db->one('SELECT company_id FROM website_projects WHERE company_id=? AND domain=? AND published_version IS NOT NULL',[$company,$host]))return null;
        return 'https://'.$host.'/admin/login';
    }
}

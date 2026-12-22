<?php
declare(strict_types=1);
namespace Omnigo;

final class CustomerNotificationRecipients
{
    public static function accounts(Database $db,int $company): array
    {
        $controls=IntegrationImportSchema::tableAvailable($db,'account_controls','user_id')?'LEFT JOIN account_controls c ON c.user_id=u.id':'';
        $profiles=IntegrationImportSchema::tableAvailable($db,'account_profiles','user_id')?'LEFT JOIN account_profiles p ON p.user_id=u.id':'';
        $active=$controls?'AND COALESCE(c.active,1)=1':'';$present=$profiles?'AND p.deleted_at IS NULL':'';
        return $db->all("SELECT u.id,u.name,u.role FROM users u
            $controls
            $profiles
            WHERE (u.role='admin' OR (u.role='client' AND u.company_id=?)) $active $present
            ORDER BY u.role,u.name,u.id",[$company]);
    }

    public static function effective(array $policy,array $user): array
    {
        $audience=($user['role']??'')==='admin'?'admin':'client';
        $audiences=CustomerNotificationPolicy::audiences($policy);
        $overrides=(array)($policy['notificationRecipients']??[]);
        $personal=(array)($overrides[$user['id']??0]??[]);
        if($audience==='client'&&($policy['notificationClientOptIn']??false)!==true)$personal=array_diff_key($personal,array_flip(CustomerNotificationPolicy::CLIENT_OPT_INS));
        return array_replace($audiences[$audience],$personal);
    }

    public static function stored(Database $db,int $company,array $policy):object
    {
        $settings=(array)($policy['notificationRecipients']??[]);
        if(!$settings||($policy['notificationClientOptIn']??false)===true)return (object)$settings;
        $admins=array_flip(array_column($db->all("SELECT id FROM users WHERE role='admin'"),'id'));
        foreach($settings as $id=>$values){
            if(isset($admins[$id]))continue;
            $settings[$id]=array_diff_key((array)$values,array_flip(CustomerNotificationPolicy::CLIENT_OPT_INS));
            if(!$settings[$id])unset($settings[$id]);
        }
        return (object)$settings;
    }

    public static function validate(Database $db,int $company,mixed $input,object $previous): object
    {
        if(!is_array($input)&&!$input instanceof \stdClass)Http::fail(400,'Bildirim alıcılarını kontrol edin.');
        if(!(array)$input)return (object)[];
        $accounts=array_fill_keys(array_column(self::accounts($db,$company),'id'),true);
        $result=[];
        foreach((array)$input as $id=>$settings){
            if(!isset($accounts[$id])&&(array)$settings===(array)($previous->{$id}??null))continue;
            if(!isset($accounts[$id])||(!is_array($settings)&&!$settings instanceof \stdClass))Http::fail(400,'Bildirim alıcısı bu mağaza için geçerli değil.');
            foreach((array)$settings as $key=>$enabled){
                if(!array_key_exists($key,CustomerNotificationPolicy::DEFAULTS)||!is_bool($enabled))Http::fail(400,'Bildirim işlemi geçerli değil.');
                $result[$id][$key]=$enabled;
            }
            if(isset($result[$id]))ksort($result[$id]);
        }
        ksort($result);
        return (object)$result;
    }
}

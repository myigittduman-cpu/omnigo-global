<?php
declare(strict_types=1);
namespace Omnigo;

/** Resume delivery only after the current event boundary. Historical inbox rows are untouched. */
final class NotificationResumePolicy
{
    private static function enabled(array $settings,string $key):bool
    {
        return !empty($settings[$key])&&!empty($settings[CustomerNotificationPolicy::eventGroup($key)]);
    }
    public static function update(Database $db,int $company,array $before,array $after):array
    {
        $floors=$before['notificationResume']??[];$boundary=null;
        $users=$db->all("SELECT id,role,company_id FROM users WHERE role='admin' OR (role='client' AND company_id=?)",[$company]);
        $permissions=new CustomerPermissions($db,$company);
        $previous=$permissions->notificationSnapshot($before,$users);
        $current=$permissions->notificationSnapshot($after,$users);
        foreach($current as $userId=>$settings)foreach(array_keys($settings) as $key){
            if(self::enabled($previous[$userId]??[],$key)||!self::enabled($settings,$key))continue;
            if($boundary===null){
                try{$order=(int)($db->one('SELECT MAX(id) AS id FROM order_notifications WHERE company_id=?',[$company])['id']??0);}catch(\PDOException $e){if(!in_array((string)$e->getCode(),['42S02','HY000'],true))throw $e;$order=0;}
                $boundary=['order'=>$order,'audit'=>(int)($db->one('SELECT MAX(id) AS id FROM audit WHERE company_id=?',[$company])['id']??0)];
            }$floors[$userId][$key]=$boundary;
        }return $floors;
    }
    public static function afterBoundary(Database $db,int $company,int $user,string $key,int $id,string $source='order'):bool
    {
        return $id>(int)(self::forUser($db,$company,$user)[$key][$source]??-1);
    }
    public static function forUser(Database $db,int $company,int $user):array
    {
        $row=$db->one('SELECT payload FROM company_profiles WHERE company_id=?',[$company]);$profile=$row?json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR):[];
        return $profile['notificationResume'][$user]??[];
    }
    public static function mailAllowed(Database $db,int $user,string $id,array $payload):bool
    {
        if(($payload['type']??'')!=='operation')return true;
        $detail=$payload['detail']??[];$company=(int)($detail['companyId']??0);if(!$company)return true;
        $actor=$db->one('SELECT id,role,company_id FROM users WHERE id=?',[$user]);if(!$actor)return false;
        if(preg_match('/^user-notification-(\d+)$/D',$id,$source)){
            $event=$db->one('SELECT * FROM order_notifications WHERE id=? AND company_id=?',[(int)$source[1],$company]);
            return $event!==null&&CustomerNotificationPolicy::recipient($db,$actor,$event);
        }
        $events=$detail['events']??[];$key=in_array('user_change',$events,true)?'users':(in_array('new_order',$events,true)?'newOrder':ActivityNotification::key($detail));
        if(!preg_match('/^(operation|user-notification)-(\d+)$/D',$id,$match))return false;
        return (new CustomerNotificationPolicy($db,$actor,$company))->allowsActivity($key,$events,(int)$match[2],
            $match[1]==='operation'?'audit':'order');
    }
}

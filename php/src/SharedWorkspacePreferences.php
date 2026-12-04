<?php
declare(strict_types=1);
namespace Omnigo;

final class SharedWorkspacePreferences
{
    public const APPEARANCE_KEYS=['theme'=>true,'menuStyle'=>true,'shipmentLayouts'=>true];

    public function __construct(private Database $db){}

    public function account(array $user,?array $update=null): array
    {
        $owner=AdminLoginProfiles::applicationOwner($this->db);
        $canManage=$owner!==null&&$user['role']==='admin'&&(int)$owner['id']===(int)$user['id'];
        $preferences=new UserPreferences($this->db);
        $saved=$update===null?$preferences->read($user):$preferences->save($user,$update,preserveAppearance:!$canManage);
        if(!$canManage){
            $saved['preferences']=array_replace($saved['preferences'],$this->appearance($user,$owner));
        }
        return [...$saved,'canManageApplication'=>$canManage];
    }

    public function sharedAppearance(array $user): array
    {
        return $this->appearance($user,AdminLoginProfiles::applicationOwner($this->db));
    }

    private function appearance(array $user,?array $owner): array
    {
        $values=$owner===null?UserPreferences::defaults():((new UserPreferences($this->db))->read($owner))['preferences'];
        if($user['role']!=='admin'){
            $company=(int)($user['company_id']??$user['companyId']??0);
            $values['shipmentLayouts']=array_intersect_key($values['shipmentLayouts'],[$company=>true]);
        }
        return array_intersect_key($values,self::APPEARANCE_KEYS);
    }
}

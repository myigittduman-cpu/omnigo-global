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
        $isOwner=$owner!==null&&$user['role']==='admin'&&(int)$owner['id']===(int)$user['id'];
        $canManage=AdminLoginProfiles::canManageApplication($user);
        $preferences=new UserPreferences($this->db);
        if($canManage&&!$isOwner&&$owner!==null)return $this->managerAccount($preferences,$user,$owner,$update);
        $saved=$update===null?$preferences->read($user):$preferences->save($user,$update,preserveAppearance:!$isOwner);
        if(!$isOwner){
            $saved['preferences']=array_replace($saved['preferences'],$this->appearance($user,$owner,$saved['preferences']));
        }
        return [...$saved,'canManageApplication'=>$canManage];
    }

    private function managerAccount(UserPreferences $preferences,array $user,array $owner,?array $update): array
    {
        $readOrSave=function()use($preferences,$user,$owner,$update):array{
            if($update!==null)$this->db->one('SELECT id FROM users WHERE id=?'.$this->db->lock(),[$owner['id']]);
            $shared=$preferences->read($owner);
            $personal=$preferences->read($user);
            // The client returns this version unchanged, covering both preference records.
            $version=$personal['version'].':'.$shared['version'];
            if($update!==null){
                if(($update['version']??null)!==$version)Http::fail(409,'Ayarlar değişti. Pencereyi yeniden açın.');
                $personal=$preferences->save($user,[...$update,'version'=>$personal['version']],preserveAppearance:true);
                $appearance=array_intersect_key((array)($update['preferences']??[]),self::APPEARANCE_KEYS);
                $next=array_replace($shared['preferences'],$appearance);
                if($next!==$shared['preferences']){
                    $shared=$preferences->save($owner,['version'=>$shared['version'],'preferences'=>$next]);
                }
                $version=$personal['version'].':'.$shared['version'];
            }
            return ['preferences'=>array_replace($personal['preferences'],array_intersect_key($shared['preferences'],self::APPEARANCE_KEYS)),
                'version'=>$version,'canManageApplication'=>true];
        };
        return $update===null||$this->db->pdo->inTransaction()?$readOrSave():$this->db->transaction($readOrSave);
    }

    public function sharedAppearance(array $user): array
    {
        return $this->appearance($user,AdminLoginProfiles::applicationOwner($this->db));
    }

    private function appearance(array $user,?array $owner,?array $personal=null): array
    {
        $values=$owner===null?UserPreferences::defaults():((new UserPreferences($this->db))->read($owner))['preferences'];
        if($user['role']!=='admin'){
            $company=(int)($user['company_id']??$user['companyId']??0);
            $values['shipmentLayouts']=array_intersect_key($values['shipmentLayouts'],[$company=>true]);
            // Only an explicitly assigned web palette overrides the shared color scheme.
            if($user['role']==='client'&&$company>0&&empty($user['websiteOnly'])&&$values['theme']==='omnigo-web'){
                $personal??=(new UserPreferences($this->db))->read($user+['operatorName'=>$user['name']])['preferences'];
                if($personal['theme']==='omnigo-web-light')$values['theme']='omnigo-web-light';
            }
        }
        return array_intersect_key($values,self::APPEARANCE_KEYS);
    }
}

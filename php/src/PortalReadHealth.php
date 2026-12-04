<?php
declare(strict_types=1);
namespace Omnigo;

final class PortalReadHealth
{
    private const SERVICES=['workspace','overview','orders','inventory','shipments','deliveries','returns','questions','payments'];
    public const FRESH_SECONDS=180;

    public function __construct(private Database $db,private string $folder=__DIR__.'/../storage/portal-read-health'){}

    public function record(int $userId,int $company,array $input):void
    {
        $now=time();
        $readings=[];
        foreach((array)($input['readings']??[]) as $service=>$sample){
            $result=(array)$sample;
            $at=$result['at']??null;
            $status=$result['status']??null;
            $lastSuccess=$result['lastSuccess']??null;
            if(!in_array($service,self::SERVICES,true)||!is_int($at)||!is_int($status)
                ||(!in_array($status,[0,200,403,429],true)&&($status<500||$status>599))
                ||($lastSuccess!==null&&(!is_int($lastSuccess)||$lastSuccess>$at))){
                Http::fail(400,'Aktarım ölçümü geçersiz.');
            }
            if($at<$now-900||$at>$now+60)continue;
            $readings[$service]=['at'=>min($at,$now),'status'=>$status,
                'lastSuccess'=>$status===200?min($at,$now):($lastSuccess!==null&&$lastSuccess>=$now-900?min($lastSuccess,$now):null)];
        }
        if(!$readings)return;
        if(!is_dir($this->folder)&&!@mkdir($this->folder,0700,true)&&!is_dir($this->folder)){
            Http::fail(503,'Aktarım ölçümü kaydedilemedi.');
        }
        $file=$this->path($userId);
        $lock=@fopen($file.'.lock','c');
        if(!$lock)Http::fail(503,'Aktarım ölçümü kaydedilemedi.');
        $temporary=null;
        try{
            if(!flock($lock,LOCK_EX|LOCK_NB))Http::fail(429,'Aktarım ölçümü daha sonra kaydedilecek.');
            $old=$this->read($userId);
            if(($old['reportedAt']??0)>$now-10)Http::fail(429,'Aktarım ölçümü daha sonra kaydedilecek.');
            $stored=($old['company']??null)===$company?($old['readings']??[]):[];
            foreach($readings as $service=>$sample){
                $previous=$stored[$service]??[];
                if($sample['at']<($previous['at']??0))continue;
                $sample['lastSuccess']=max($sample['lastSuccess']??0,$previous['lastSuccess']??0)?:null;
                $stored[$service]=$sample;
            }
            $json=json_encode(['company'=>$company,'reportedAt'=>$now,'readings'=>$stored],JSON_THROW_ON_ERROR);
            $temporary=tempnam($this->folder,'sample-');
            if($temporary===false||file_put_contents($temporary,$json)!==strlen($json)||!@rename($temporary,$file))Http::fail(503,'Aktarım ölçümü kaydedilemedi.');
        }finally{
            if(is_string($temporary)&&is_file($temporary))unlink($temporary);
            fclose($lock);
        }
    }

    public function report(array $actor,int $page):array
    {
        Security::admin($actor);
        $now=time();
        $page=max(0,min($page,10000));
        $rows=$this->db->all(
            'SELECT u.id,u.name,u.role,u.company_id,COALESCE(c.active,1) active,
            EXISTS(SELECT 1 FROM sessions s WHERE s.user_id=u.id AND s.expires>?) has_session
            FROM users u LEFT JOIN account_controls c ON c.user_id=u.id
            LEFT JOIN account_profiles p ON p.user_id=u.id WHERE p.deleted_at IS NULL
            ORDER BY u.name,u.id LIMIT 26 OFFSET '.($page*25),[$now]);
        $companies=array_column($this->db->all('SELECT id,name FROM companies'),'name','id');
        $items=[];
        foreach(array_slice($rows,0,25) as $row){
            $record=$this->read((int)$row['id']);
            $company=$row['role']==='admin'?($record['company']??null):$row['company_id'];
            $sameCompany=$company!==null&&(int)$company===($record['company']??null);
            $items[]=['name'=>$row['name'],'role'=>$row['role'],'company'=>$companies[$company]??null,
                'active'=>(bool)$row['active'],'hasSession'=>(bool)$row['has_session'],
                'reportedAt'=>$sameCompany?$record['reportedAt']:null,
                'readings'=>$sameCompany?$record['readings']:[]];
        }
        return ['checkedAt'=>$now,'freshSeconds'=>self::FRESH_SECONDS,'page'=>$page,'hasMore'=>count($rows)>25,'items'=>$items];
    }

    private function path(int $userId):string{return $this->folder.'/'.$userId.'.json';}
    private function read(int $userId):array
    {
        $file=$this->path($userId);
        if(!is_file($file))return [];
        $raw=@file_get_contents($file,false,null,0,8192);
        return $raw===false?[]:(json_decode($raw,true)??[]);
    }
}

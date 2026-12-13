<?php
declare(strict_types=1);
namespace Omnigo;

/** Persists only display history. The transfer queues and raw results remain authoritative. */
final class ConnectionHealthGrace
{
    public const SECONDS=1800;
    private const ISSUES=['error','retry','stale','missing_queue'];
    private const PROGRESS=['waiting','running','scan_queued'];

    public function __construct(private Database $db){}

    public function observe(int $company,array $items,int $now):array
    {
        $key='connection-health-grace:'.$company;
        return TransactionRetry::run($this->db,function()use($company,$items,$now,$key):array{
            if(!$this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]))return $items;
            $row=$this->db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',[$key]);
            $previous=json_decode($row['preference_value']??'{}',true,32,JSON_THROW_ON_ERROR);
            $next=[];
            foreach($items as &$item){
                foreach(self::signals($item,$now) as $scope=>$signal){
                    $channel=$item['channel'];
                    if($signal==='healthy')$next[$channel][$scope]=0;
                    elseif(in_array($signal,['issue','progress'],true)&&isset($previous[$channel][$scope])){
                        $start=(int)$previous[$channel][$scope];
                        if($signal==='issue'&&$start===0)$start=$now;
                        $next[$channel][$scope]=$start;
                        $item['healthGrace'][$scope]=['until'=>($start?:$now)+self::SECONDS,'issue'=>$start>0];
                    }
                }
            }unset($item);
            if($next!==$previous){
                $json=json_encode($next,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
                if($row)$this->db->run('UPDATE application_preferences SET preference_value=?,version=version+1,updated=? WHERE preference_key=?',[$json,$now,$key]);
                else $this->db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,?)',[$key,$json,$now]);
            }
            return $items;
        });
    }

    private static function signals(array $item,int $now):array
    {
        if(empty($item['active'])||($item['status']??null)==='not_configured')return [];
        $scopes=[];
        $order=self::signal($item['status']??null);
        $reconciliation=$item['reconciliation']??[];
        if(($reconciliation['total']??0)>0||($reconciliation['state']??null)==='issue')$order='issue';
        elseif($order==='healthy'&&!empty($reconciliation['directCheck'])&&!in_array($reconciliation['state']??null,['healthy','empty'],true))
            $order=self::signal($reconciliation['state']??'waiting');
        $scopes['orders']=$order;
        $catalog=$item['catalogRead']??[];
        if(!empty($item['direct']))$scopes['catalog']=self::signal($item['services']['catalog']['status']??null);
        elseif(!empty($catalog['error']))$scopes['catalog']='issue';
        elseif(!empty($catalog['last_success']))$scopes['catalog']=$now-strtotime($catalog['last_success'])<900?'healthy':'issue';
        else $scopes['catalog']='progress';
        foreach(['questions','requests','payouts'] as $scope){
            $service=$item['services'][$scope]??[];
            $scopes[$scope]=($service['status']??null)==='probe'&&!empty($service['readVerified'])&&!empty($service['lastSuccessAt'])
                ?'healthy':self::signal($service['status']??null);
        }
        if(!empty($item['updatesEnabled'])&&empty($item['writeApprovalPending'])){
            $result=$item['updateResult']??null;
            $availability=$item['writeAvailability']??null;
            $emptyCatalogue=in_array($availability,['no_listing','no_open_listing'],true)&&in_array($result,[null,'price_only','price_closed'],true);
            $scopes['updates']=match(true){
                $result==='ready'||$emptyCatalogue||($availability==='zero_stock'&&$result==='price_only')=>'healthy',
                $result==='error'=>'issue',
                $result==='updating'||$availability==='catalog_running'=>'progress',
                default=>'unavailable',
            };
        }
        return $scopes;
    }

    private static function signal(?string $status):string
    {
        return match(true){
            $status==='ready'||$status==='healthy'||$status==='empty'=>'healthy',
            in_array($status,self::ISSUES,true)=>'issue',
            in_array($status,self::PROGRESS,true)=>'progress',
            default=>'unavailable',
        };
    }
}

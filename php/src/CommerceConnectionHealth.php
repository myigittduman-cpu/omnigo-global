<?php
declare(strict_types=1);
namespace Omnigo;

final class CommerceConnectionHealth
{
    public function __construct(private Database $db,private ?CommerceConnections $connections){}

    public function read(int $company,bool $enabled):array
    {
        $available=$enabled&&$this->connections!==null&&class_exists(CommerceSchema::class)&&CommerceSchema::ready($this->db);
        $items=[];
        $evidence=$company===4?(new FiestaWebHealth($this->db))->accounting($company):[];
        foreach(['parasut','paytr','iyzico'] as $provider){
            $item=['provider'=>$provider,'state'=>'disabled','liveEnabled'=>false,'lastSuccess'=>null,'operation'=>null];
            if(isset($evidence[$provider]))$item['evidence']=$evidence[$provider];
            elseif($available)$item=[...$item,...$this->provider($company,$provider)];
            $items[]=$item;
        }
        return $items;
    }

    private function provider(int $company,string $provider):array
    {
        try{$connection=$this->connections->summary($company,$provider);}
        catch(\Throwable){return ['state'=>'unreadable'];}
        if(!$connection['configured'])return ['state'=>'unconfigured'];
        $scope=[$company,$provider,$connection['version']];
        $latest=$this->db->one('SELECT operation,state FROM commerce_jobs WHERE company_id=? AND provider=? AND connection_version=? ORDER BY updated DESC,created DESC,job_key DESC LIMIT 1',$scope);
        $success=$this->db->one("SELECT operation,updated FROM commerce_jobs WHERE company_id=? AND provider=? AND connection_version=? AND state='completed' ORDER BY updated DESC,job_key DESC LIMIT 1",$scope);
        $failed=in_array($latest['state']??null,['failed','retry'],true);
        $state=$failed?'failed':($success?'verified':'configured');
        if($provider==='parasut'&&!$connection['authorized'])$state='authorization';
        return ['state'=>$state,'authorized'=>$connection['authorized'],'liveEnabled'=>$connection['liveEnabled'],
            'lastSuccess'=>$success?(int)$success['updated']:null,'operation'=>$failed?($latest['operation']??null):($success['operation']??null)];
    }
}

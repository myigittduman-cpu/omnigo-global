<?php
declare(strict_types=1);
namespace Omnigo;

/** A single bounded page per lease; detail reads are reserved for explicit review and sent replies. */
final class PttavmQuestionAdapter implements ScheduledReadAdapter
{
    private int $delay=60;
    public function __construct(private Database $db,private IntegrationVault $vault,private PttavmQuestionClient $client=new PttavmQuestionClient()){}
    public function nextDelay():int{return $this->delay;}
    public static function schedule(Database $db,IntegrationVault $vault,SyncQueue $queue):void
    {
        if(!(new InboxRepository($db))->ready()||!PazaramaCommissionStore::available($db))return;
        foreach($db->all("SELECT company_id FROM records WHERE kind='integration_pttavm'") as $row){
            $company=(int)$row['company_id'];
            if(!empty($vault->get($company,'pttavm')['enabled'])&&CustomerSetupSelection::hasLive($db,$company,'inbox'))$queue->enqueue($company,PttavmQuestionClient::JOB);
        }
    }
    public function syncReadOnly(int $companyId,int $deadline):void
    {
        $config=$this->vault->get($companyId,'pttavm');if(empty($config['enabled']))throw new SyncFailure(403);
        $store=new FinanceStore($this->db);$before=$store->state($companyId,PttavmQuestionClient::STATE_KEY);
        $state=json_decode($before['payload']??'{}',true,64,JSON_THROW_ON_ERROR);
        $revision=hash('sha256',json_encode($config,JSON_THROW_ON_ERROR));if(($state['revision']??null)!==$revision)$state=['revision'=>$revision];
        $this->delay=60;
        try{
            $answered=(bool)($state['answered']??false);$page=(int)($state['page']??1);$state['through']??=date('Y-m-d');
            $batch=$this->client->page($config,$page,$answered,$deadline,$state['through']);$threads=$batch['threads'];
            $signature=hash('sha256',json_encode(array_column($threads,'id'),JSON_THROW_ON_ERROR));
            if($threads&&in_array($signature,$state['pages']??[],true))throw new SyncFailure(422);$state['pages'][]=$signature;
            $complete=$batch['complete']&&$answered;
            if($batch['complete']){$state['page']=1;$state['answered']=!$answered;unset($state['pages']);}else $state['page']=$page+1;
            $state['phase']=$complete?'ready':'syncing';$state['lastPageAt']=gmdate('c');unset($state['failure']);
            if($complete){$state['lastSuccessAt']=gmdate('c');unset($state['through']);$this->delay=300;}
            $this->db->transaction(function()use($companyId,$store,$before,$config,$state,$threads){
                $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$companyId]);$current=$store->state($companyId,PttavmQuestionClient::STATE_KEY);
                if(($current['version']??0)!==($before['version']??0)||$this->vault->get($companyId,'pttavm')!==$config)throw new SyncFailure(409);
                $repo=new InboxRepository($this->db);foreach($threads as $thread)$repo->save($companyId,$thread,'pttavm');
                $store->writeState($companyId,PttavmQuestionClient::STATE_KEY,$state,$current);
            });
            if($deadline-time()>8){
                try{PttavmQuestionReplies::poll($this->db,$this->vault,$companyId,$config,$this->client,$deadline);}
                catch(SyncFailure $e){if($e->httpStatus===429)throw $e;}
            }
        }catch(SyncFailure $e){
            if($e->httpStatus!==409)$this->db->transaction(function()use($companyId,$config,$store,$state,$e){
                $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$companyId]);if($this->vault->get($companyId,'pttavm')!==$config)return;
                $current=$store->state($companyId,PttavmQuestionClient::STATE_KEY);$failed=json_decode($current['payload']??'{}',true);$failed['revision']=$state['revision'];$failed['failure']=['code'=>$e->httpStatus];$store->writeState($companyId,PttavmQuestionClient::STATE_KEY,$failed,$current);
            });throw $e;
        }
    }
}

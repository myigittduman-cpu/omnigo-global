<?php
declare(strict_types=1);
namespace Omnigo;

final class PttavmQuestionReplies
{
    public static function observe(Database $db,int $company,int $thread,array $source):void
    {
        $job=$db->one("SELECT * FROM inbox_jobs WHERE company_id=? AND thread_id=? AND kind='reply' AND state IN ('accepted','unknown') ORDER BY created DESC,id DESC LIMIT 1",[$company,$thread]);
        if(!$job)return;$payload=json_decode($job['payload'],true,64,JSON_THROW_ON_ERROR);
        foreach($source['messages']??[] as $message){
            if($message['sender']!=='SHOP_USER'||($message['moderationStatus']??null)!=='Approved'||($message['body']??null)!==($payload['body']??null))continue;
            $payload['messageId']=$message['id'];
            $db->run("UPDATE inbox_jobs SET state='sent',error=NULL,payload=? WHERE id=? AND company_id=? AND state IN ('accepted','unknown')",[json_encode($payload,JSON_THROW_ON_ERROR),$job['id'],$company]);return;
        }
        $rejected=$source['rejectedSellerReply']??null;
        if(is_array($rejected)&&($rejected['body']??null)===($payload['body']??null))$db->run("UPDATE inbox_jobs SET state='failed',error='İşlem tamamlanamadı. Bağlantı yetkisini veya konuşmayı kontrol edin.' WHERE id=? AND company_id=? AND state IN ('accepted','unknown')",[$job['id'],$company]);
    }
    public static function poll(Database $db,IntegrationVault $vault,int $company,array $config,PttavmQuestionClient $client,int $deadline):void
    {
        $job=$db->one("SELECT j.id,t.remote_id FROM inbox_jobs j JOIN inbox_threads t ON t.id=j.thread_id AND t.company_id=j.company_id WHERE j.company_id=? AND t.provider='pttavm' AND j.kind='reply' AND j.state IN ('accepted','unknown') AND j.next_run<=? ORDER BY j.next_run LIMIT 1",[$company,time()]);
        if(!$job)return;
        $db->run('UPDATE inbox_jobs SET next_run=? WHERE id=? AND company_id=?',[time()+300,$job['id'],$company]);
        $thread=$client->detail($config,$job['remote_id'],$deadline);
        $db->transaction(function()use($db,$vault,$company,$config,$thread){
            $db->one('SELECT id FROM companies WHERE id=?'.$db->lock(),[$company]);if($vault->get($company,'pttavm')!==$config)throw new SyncFailure(409);
            (new InboxRepository($db))->save($company,$thread,'pttavm');
        });
    }
}

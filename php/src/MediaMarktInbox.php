<?php
declare(strict_types=1);
namespace Omnigo;

/** MediaMarkt customer conversations are read when the seller opens the inbox. */
final class MediaMarktInbox
{
    public const JOB = 'scan_mediamarkt';

    public static function connection(Database $db,int $company,?DirectMarketplaceStore $store=null): ?array
    {
        $record=($store??new DirectMarketplaceStore($db))->read($company,'mediamarkt');
        $fields=$record['fields']??[];
        return !empty($fields['apiKey'])&&empty($fields['hidden'])&&empty($fields['removed'])?$record:null;
    }

    public static function health(Database $db,int $company,DirectMarketplaceStore $store): array
    {
        if(!CustomerSetupSelection::hasLive($db,$company,'inbox'))return ['status'=>'inactive'];
        if(!(new InboxRepository($db))->ready())return ['status'=>'missing_queue'];
        $connection=self::connection($db,$company,$store);
        if(!$connection)return ['status'=>'not_configured'];
        $job=$db->one('SELECT state,payload,attempts,next_run FROM inbox_jobs WHERE company_id=? AND kind=? ORDER BY created DESC,id DESC LIMIT 1',[$company,self::JOB]);
        $payload=$job?json_decode($job['payload'],true):[];
        $current=($payload['connectionVersion']??null)===$connection['version'];
        $status=match($current?$job['state']:null){
            'done'=>'ready','running'=>'running','pending'=>!empty($job['attempts'])?'retry':'scan_queued',
            'failed'=>'error',default=>'inbox_open',
        };
        return ['status'=>$status,'lastSuccessAt'=>$status==='ready'?gmdate('c',(int)$job['next_run']):null,
            'message'=>$status==='error'?'MediaMarkt müşteri mesajları API erişimini veya yanıtını doğrulayamadı.':
                'Müşteri konuşmaları MediaMarkt sekmesi açıldığında okunur. Yanıtlar satıcı panelinden gönderilir.'];
    }
}

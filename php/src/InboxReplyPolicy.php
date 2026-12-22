<?php
declare(strict_types=1);
namespace Omnigo;

final class InboxReplyPolicy
{
    public static function storeAccess(Database $db,array $user,int $company): bool
    {
        return CustomerPermissions::storeOverview($db,$user,$company)
            && (new CustomerPermissions($db,$company))->allows($user,'orders','view');
    }

    /** The inline editor needs a freshness check and reply status, never the full thread. */
    public static function storeDetail(array $record): array
    {
        $inbound=[];
        foreach ($record['messages'] as $message) {
            if (($message['sender']??null)==='CUSTOMER_USER') {
                $inbound=[['sender'=>'CUSTOMER_USER','localId'=>(int)$message['localId']]];
            }
        }
        $jobs=[];
        foreach ($record['jobs'] as $job) {
            if ($job['kind']==='reply') $jobs[]=array_intersect_key($job,array_flip(['id','kind','state']));
        }
        return ['id'=>$record['id'],'companyId'=>$record['companyId'],'canReply'=>$record['canReply'],
            'data'=>['fingerprint'=>$record['data']['fingerprint']??null],'messages'=>$inbound,'jobs'=>$jobs];
    }

    public static function productQuestions(string $provider): bool
    {
        return in_array($provider, ['hepsiburada','n11','idefix','trendyol','pttavm'], true);
    }

    public static function supported(string $provider): bool
    {
        return self::productQuestions($provider) || in_array($provider, ['koctas','pazarama'], true);
    }

    public static function mayReply(string $provider, array $thread, ?int $now=null): bool
    {
        if (!self::supported($provider) || !empty($thread['partial']) || !empty($thread['archived']) || InboxStatus::value($thread)!=='waiting'
            || !InboxQuestionWindow::contains(InboxQuestionWindow::latestCustomerMessage($thread))) return false;
        if ($provider === 'koctas') return count($thread['recipients'] ?? []) === 1;
        if ($provider === 'trendyol') return ($thread['sourceStatus']??null)===TrendyolQuestionClient::WAITING;
        if ($provider === 'pttavm') return ($thread['isAnswerable']??false)===true;
        if ($provider !== 'hepsiburada') return true;

        $expiry = empty($thread['expiresAt']) ? false : strtotime($thread['expiresAt']);
        return $expiry !== false && $expiry > ($now ?? time());
    }
}

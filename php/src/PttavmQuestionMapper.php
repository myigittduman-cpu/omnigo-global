<?php
declare(strict_types=1);
namespace Omnigo;

final class PttavmQuestionMapper
{
    public static function id(mixed $id):string
    {
        if(!is_string($id)||!preg_match('/^[A-Za-z0-9_-]{1,180}$/D',$id))throw new SyncFailure(422);
        return $id;
    }
    public static function thread(array $raw):array
    {
        $id=self::id($raw['conversationId']??null);$question=self::id($raw['questionId']??null);
        $at=MarketplaceQuestionMapper::date($raw['createdAt']??null);
        foreach(['isAnswered','isAnswerable'] as $key)if(!is_bool($raw[$key]??null))throw new SyncFailure(422);
        $text=$raw['questionText']??null;if(!is_string($text))throw new SyncFailure(422);
        $messages=[MarketplaceQuestionMapper::message($question.':question',$text,$at)];
        $source=$raw['messages']??[];
        if(!is_array($source)||!array_is_list($source)||count($source)>99)throw new SyncFailure(422);
        if(!$source&&is_array($raw['lastMessage']??null))$source=[$raw['lastMessage']];
        $status=$raw['isAnswered']?1:($raw['isAnswerable']?0:4);
        if(($raw['status']??null)==='Rejected')$status=3;
        $rejected=null;foreach($source as $message){
            $sender=$message['senderType']??null;
            if(!in_array($sender,['Seller','Merchant','Supplier','Shop'],true))continue;
            $body=$message['text']??null;if(!is_string($body)||trim($body)==='')continue;
            $date=MarketplaceQuestionMapper::date($message['createdAt']??$message['date']??null);
            $state=$message['status']??($raw['isAnswered']?'Approved':'Pending');
            if($state==='Rejected'){$rejected=['body'=>$body,'created'=>$date];continue;}
            if(!in_array($state,['Approved','Pending','WaitingForApproval'],true))throw new SyncFailure(422);
            if($state!=='Approved')$status=2;
            $messages[]=MarketplaceQuestionMapper::message($question.':answer:'.hash('sha256',$date.$body),$body,$date,true,['moderationStatus'=>$state]);
        }
        $updated=MarketplaceQuestionMapper::date($raw['lastMessageDate']??$raw['updatedAt']??$raw['createdAt']);
        $thread=MarketplaceQuestionMapper::thread($id,DeliveryMapper::text($raw['product']['name']??'',500)?:'PttAVM sorusu',$messages,$status,[
            'updated'=>$updated,'questionId'=>$question,'isAnswerable'=>$raw['isAnswerable'],
            'questionIdentifiers'=>InboxQuestionFilters::metadata(sku:$raw['product']['sku']??null,productCode:$raw['product']['id']??null),
        ]);
        if($rejected)$thread['rejectedSellerReply']=$rejected;
        // Reading a detail marks it read. That side effect must not invalidate a reply's preflight.
        $thread['fingerprint']=hash('sha256',json_encode([$id,$question,$text,$updated,$raw['isAnswered'],$raw['isAnswerable']],JSON_THROW_ON_ERROR));
        return $thread;
    }
}

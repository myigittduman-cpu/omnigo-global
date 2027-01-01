<?php
declare(strict_types=1);
namespace Omnigo;

/** Maps only documented service payloads into existing portal records. */
final class DirectMarketplaceServicePage
{
    public static function parse(string $provider,string $type,array $raw,int $page):array
    {
        if($provider==='teknosa'&&$type==='orderQuestions'){
            $rows=self::rows($raw,'data');
            $next=$raw['next_page_token']??null;
            if($next!==null&&(!$rows||!is_string($next)||trim($next)===''||strlen($next)>8192))throw new SyncFailure(422);
            $threads=[];
            foreach($rows as $row){
                $thread=InboxMapping::thread($row);
                if($thread)$threads[]=[...$thread,'sourceReadOnly'=>true,'recipients'=>[]];
            }
            return ['items'=>$threads,'next'=>$next,'pageKeys'=>array_column($rows,'id')];
        }
        if($type==='requests'){
            if($provider==='shopify')return self::shopifyRequests($raw);
            if($provider==='amazontr')return self::amazonCancellations($raw);
            $rows=self::rows($raw,$provider==='ciceksepeti'?'orderItemList':'data');
            $next=$provider==='ciceksepeti'?(count($rows)===DirectMarketplaceReadClient::PAGE_SIZE?$page+1:null):($raw['next_page_token']??null);
            if(in_array($provider,['teknosa','mediamarkt'],true)&&$next!==null&&(!$rows||!is_string($next)||$next===''||strlen($next)>8192))throw new SyncFailure(422);
            $items=$provider==='ciceksepeti'?array_map(self::flowerClaim(...),$rows):array_merge(...array_map(self::miraklClaims(...),$rows));
            return ['items'=>$items,'next'=>$next];
        }
        $rows=self::rows($raw,'items');
        if(!is_bool($raw['hasNextPage']??null)||($raw['hasNextPage']&&!$rows))throw new SyncFailure(422);
        $map=$type==='productQuestions'?self::flowerQuestion(...):self::flowerChat(...);
        return ['items'=>array_values(array_filter(array_map($map,$rows))),'next'=>$raw['hasNextPage']?$page+1:null];
    }

    private static function shopifyRequests(array $raw):array
    {
        $orders=self::rows($raw,'nodes');
        $next=ShopifyRead::next($raw);
        if($next!==null&&!$orders)throw new SyncFailure(422);
        $items=[];
        foreach($orders as $order){
            if(!is_bool($order['test']??null))throw new SyncFailure(422);
            if($order['test'])continue;
            $id=self::identity($order['id']??null);
            $status=self::identity($order['returnStatus']??null);
            $base=['orderNumber'=>self::identity($order['name']??null),'lineId'=>null,
                'updatedAt'=>ReturnRequestMapper::date($order['updatedAt']??null),
                'amountCents'=>null,'quantity'=>null,'skus'=>[],'product'=>'','reason'=>''];
            if(!empty($order['cancelledAt'])){
                $items[]=$base+['id'=>$id.':cancel','kind'=>'cancellation','status'=>'CANCELLED',
                    'createdAt'=>ReturnRequestMapper::date($order['cancelledAt'])];
            }
            if(($raw['returnDetails']??false)===true){
                if(!is_array($order['returns']??null)||(!$order['returns']&&$status!=='NO_RETURN'))throw new SyncFailure(502);
                foreach($order['returns'] as $return){
                    $header=['id'=>self::identity($return['id']??null),'kind'=>'return',
                        'status'=>self::identity($return['status']??null),'createdAt'=>ReturnRequestMapper::date($return['createdAt']??null)];
                    if(!is_array($return['lines']??null))throw new SyncFailure(502);
                    if(!$return['lines'])$items[]=$header+$base;
                    foreach($return['lines'] as $line){
                        $lineId=self::identity($line['id']??null);
                        if(!is_int($line['quantity']??null)||$line['quantity']<1)throw new SyncFailure(422);
                        $product=$line['fulfillmentLineItem']['lineItem']??[];
                        $sku=ReturnRequestMapper::text($product['sku']??null);
                        $reasons=array_map(static fn($key)=>ReturnRequestMapper::text($line[$key]??null),
                            ['returnReason','returnReasonNote','customerNote']);
                        $items[]=['id'=>$header['id'].':'.$lineId,'lineId'=>$lineId,'quantity'=>$line['quantity'],
                            'skus'=>$sku===''?[]:[$sku],'product'=>ReturnRequestMapper::text($product['title']??null),
                            'reason'=>implode(' · ',array_unique(array_filter($reasons)))] + $header + $base;
                    }
                }
            }elseif($status!=='NO_RETURN'){
                $items[]=$base+['id'=>$id.':return','kind'=>'return','status'=>$status,'createdAt'=>null];
            }
        }
        return ['items'=>$items,'next'=>$next,'pageKeys'=>array_column($orders,'id')];
    }

    private static function amazonCancellations(array $raw): array
    {
        $items=[];$orderIds=[];$seen=[];
        $next=$raw['pagination']['nextToken']??null;
        if($next!==null&&(!is_string($next)||trim($next)===''||strlen($next)>4096))throw new SyncFailure(422);
        $orders=self::rows($raw,'orders');
        if($next!==null&&!$orders)throw new SyncFailure(422);
        foreach($orders as $order){
            if(($order['salesChannel']['marketplaceId']??null)!==DirectMarketplaceReadClient::AMAZON_TURKEY)throw new SyncFailure(422);
            $orderId=self::identity($order['orderId']??null);
            $orderIds[]=$orderId;
            foreach(self::rows($order,'orderItems') as $line){
                $cancel=$line['cancellation']??[];
                $request=$cancel['cancellationRequest']??[];
                $execution=$cancel['cancellationExecution']??[];
                $executed=!empty($execution['cancelledBy']);
                if(!$executed&&empty($request['requester']))continue;
                $lineId=self::identity($line['orderItemId']??null);
                $sku=ReturnRequestMapper::text($line['product']['sellerSku']??null);
                // Store only whitelisted actor codes. Never retain the raw cancellation payload.
                $actor=$execution['cancelledBy']??null;
                $requester=$request['requester']??null;
                $actors=['BUYER','MERCHANT','AMAZON'];
                $decision=in_array($actor,$actors,true)&&($requester===null||in_array($requester,$actors,true))
                    ?['_decision'=>compact('actor','requester')]:[];
                $id=$orderId.':'.$lineId;
                if(isset($seen[$id])&&($items[$seen[$id]]['_decision']??null)!==($decision['_decision']??null)){
                    unset($items[$seen[$id]]['_decision']);
                    $decision=[];
                }
                $seen[$id]=count($items);
                $items[]=['id'=>$id,'orderNumber'=>$orderId,'lineId'=>$lineId,...$decision,
                    'kind'=>'cancellation','status'=>$executed?'executed':'requested',
                    'createdAt'=>null,'updatedAt'=>ReturnRequestMapper::date($order['lastUpdatedTime']??null),
                    'amountCents'=>null,'quantity'=>null,'skus'=>$sku!==''?[$sku]:[],
                    'product'=>ReturnRequestMapper::text($line['product']['title']??null,500),
                    'reason'=>ReturnRequestMapper::text($execution['cancelReason']??$request['cancelReason']??null,300)];
            }
        }
        return ['items'=>$items,'next'=>$next,'pageKeys'=>$orderIds];
    }

    private static function rows(array $raw,string $key):array
    {
        $list=$raw[$key]??null;
        if(!is_array($list)||!array_is_list($list)||count($list)>250)throw new SyncFailure(422);
        foreach($list as $row)if(!is_array($row))throw new SyncFailure(422);
        return $list;
    }

    private static function identity(mixed $value):string
    {
        $value=ReturnRequestMapper::text($value,160);
        if($value==='')throw new SyncFailure(422);
        return $value;
    }

    private static function message(string $sender,mixed $text,mixed $date):?array
    {
        $text=ReturnRequestMapper::text($text,10000);
        $date=ReturnRequestMapper::date($date);
        if($text===''||$date===null)return null;
        $created=gmdate('c',strtotime($date));
        return ['id'=>hash('sha256',$sender."\0".$created."\0".$text),'sender'=>$sender,'body'=>$text,'created'=>$created,'attachments'=>[]];
    }

    private static function flowerQuestion(array $row):array
    {
        $id=self::identity($row['id']??null);
        if(!is_bool($row['answered']??null))throw new SyncFailure(422);
        $question=self::message('CUSTOMER_USER',$row['question']??null,$row['questionDate']??null);
        if($question===null)throw new SyncFailure(422);
        $answer=self::message('SHOP_USER',$row['answer']??null,$row['answerDate']??null);
        $messages=$answer?[$question,$answer]:[$question];
        $sku=$row['product']['code']??null;
        $title=ReturnRequestMapper::text($row['product']['name']??'')?:'Ürün sorusu';
        return self::thread('product:'.$id,$title,InboxQuestionFilters::metadata(productCode:$sku),$messages,!$row['answered']);
    }

    private static function flowerChat(array $row):?array
    {
        if((int)($row['chatType']??0)!==1)return null;
        $id=self::identity($row['chatId']??null);
        $messages=[];
        foreach(self::rows($row,'messages') as $message){
            $role=match((int)($message['senderType']??0)){1=>'CUSTOMER_USER',2=>'SHOP_USER',default=>null};
            if($role&&($mapped=self::message($role,$message['message']??null,$message['createdOn']??null)))$messages[]=$mapped;
        }
        if(!$messages)return null;
        usort($messages,static fn($a,$b)=>strcmp($a['created'],$b['created']));
        $number=ReturnRequestMapper::text($row['extra']['orderItem']['orderId']??$row['orderItemId']??'');
        $pending=!empty($row['isActive'])&&!empty($row['canSendMessage'])&&end($messages)['sender']==='CUSTOMER_USER';
        return self::thread('order:'.$id,'Sipariş sorusu',InboxQuestionFilters::metadata(orderNumber:$number),$messages,$pending);
    }

    private static function thread(string $id,string $title,array $identifiers,array $messages,bool $pending):array
    {
        return ['id'=>$id,'title'=>$title,'messages'=>$messages,'questionIdentifiers'=>$identifiers,
            'updated'=>max(array_column($messages,'created')),'recipients'=>[],'entities'=>[],
            'replyNeeded'=>$pending,'questionStatus'=>$pending?0:1,'sourceReadOnly'=>true,
            'fingerprint'=>hash('sha256',json_encode($messages,JSON_THROW_ON_ERROR))];
    }

    private static function flowerClaim(array $row):array
    {
        $order=self::identity($row['orderId']??null);$line=self::identity($row['orderItemId']??null);
        $status=self::identity(($row['orderItemCancelStatus']??'')?:($row['orderItemStatus']??null));
        $sku=ReturnRequestMapper::text(($row['supplierProductVariantCode']??'')?:($row['supplierProductCode']??''));
        return ['id'=>$order.':'.$line,'orderNumber'=>$order,'lineId'=>$line,'status'=>$status,
            'kind'=>(int)($row['cancelType']??0)===1?'cancellation':'return',
            'createdAt'=>ReturnRequestMapper::date($row['cancellationDate']??null),
            'amountCents'=>null,'quantity'=>null,'skus'=>$sku!==''?[$sku]:[],
            'product'=>ReturnRequestMapper::text($row['productName']??'',500),
            'reason'=>ReturnRequestMapper::text($row['subCancelReason']??'',300)];
    }

    private static function miraklClaims(array $row):array
    {
        $id=self::identity($row['id']??null);
        $order=self::identity(($row['order_id']??'')?:($row['order_commercial_id']??null));
        $status=self::identity($row['state']??null);
        return array_map(static function(array $line)use($row,$id,$order,$status):array{
            $lineId=self::identity($line['order_line_id']??null);
            $quantity=$line['quantity']??null;
            return ['id'=>$id.':'.hash('sha256',$lineId),'claimId'=>$id,'orderNumber'=>$order,'lineId'=>$lineId,'status'=>$status,
                'kind'=>'return','createdAt'=>ReturnRequestMapper::date($row['date_created']??null),
                'updatedAt'=>ReturnRequestMapper::date($row['last_updated']??null),
                'quantity'=>is_int($quantity)&&$quantity>0?$quantity:null,'amountCents'=>null,
                'skus'=>[],'product'=>'','reason'=>ReturnRequestMapper::text($line['reason_code']??'',300)];
        },self::rows($row,'return_lines'));
    }
}

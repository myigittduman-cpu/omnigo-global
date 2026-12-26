<?php
declare(strict_types=1);
namespace Omnigo;

/** Order-line return statuses, isolated from the financial and delivery mappings. */
final class PazaramaReturnProjection
{
    public static function append(array &$scan,array $orders): void
    {
        if(!empty($scan['returnProjectionInvalid']))return;
        try{
            foreach($orders as $order)foreach($order['items'] as $line){
                $status=$line['orderItemStatus'];if(!in_array($status,[7,8,9,10],true))continue;
                $orderId=PazaramaSalesMapper::id($order['orderId']);$lineId=PazaramaSalesMapper::id($line['orderItemId']);
                $scan['returnItems'][]=['id'=>$orderId.':'.$lineId,'orderNumber'=>$orderId,'lineId'=>$lineId,'status'=>(string)$status,
                    'createdAt'=>null,'updatedAt'=>self::statusTime($order,$line),'quantity'=>null,'amountCents'=>null,'recordType'=>'order_line',
                    'product'=>ReturnRequestMapper::text($line['product']['name']??'',500),'reason'=>''];
                // Keep the reconciliation key and price outside customer-facing claim rows.
                if(in_array($status,[8,10],true)&&count($order['items'])===1&&($line['quantity']??null)===1){
                    $proof=self::candidate($order,$line);
                    if($proof!==null)$scan['returnEvidence'][$orderId.':'.$lineId]=$proof;
                }
                // The API's order date, quantity and price are not a return request date/amount.
                if(count($scan['returnItems'])>20000)throw new \RuntimeException('capacity');
            }
        }catch(\Throwable){$scan['returnProjectionInvalid']=true;unset($scan['returnItems']);}
    }
    private static function statusTime(array $order,array $line): ?string
    {
        $history=$line['orderItemStatusHistory']??null;
        $date=$order['orderDate']??null;
        if(!is_array($history)||!$history||!array_is_list($history)||!is_string($date)
            ||!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/D',$date))return null;
        $created=\DateTimeImmutable::createFromFormat('!Y-m-d H:i',$date,new \DateTimeZone('Europe/Istanbul'));
        if(!$created||$created->format('Y-m-d H:i')!==$date)return null;
        $previous=$created->getTimestamp();
        foreach($history as $event){
            $at=ReturnRequestMapper::date($event['historyCreatedDate']??null);
            if(!$at||strtotime($at)<$previous||strtotime($at)>time())return null;
            $previous=strtotime($at);
        }
        return ($event['historyStatus']??null)===$line['orderItemStatus']?$at:null;
    }
    private static function candidate(array $order,array $line):?array
    {
        $number=$order['orderNumber']??null;
        $date=$order['orderDate']??null;
        if((!is_int($number)&&!is_string($number))||!preg_match('/^[1-9][0-9]{0,15}$/D',(string)$number)
            ||!is_string($date)||!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/D',$date)
            ||!in_array($order['currency']??null,['TL','TRY'],true))return null;
        $created=\DateTimeImmutable::createFromFormat('!Y-m-d H:i',$date,new \DateTimeZone('Europe/Istanbul'));
        if(!$created||$created->format('Y-m-d H:i')!==$date)return null;
        try{
            $amount=PazaramaSalesMapper::money($line['totalPrice']??null);
            if($amount<=0||$amount!==KoctasOrderMapper::cents($order['orderAmount']??null))return null;
        }catch(SyncFailure){return null;}
        return ['key'=>hash('sha256',(string)$number),'grossCents'=>$amount,'orderedDay'=>$created->format('Y-m-d')];
    }
    public static function complete(array &$state): void
    {
        $scan=$state['scan']??[];if(($scan['returnVersion']??0)!==1)return;
        if(!empty($scan['returnProjectionInvalid']))$state['returnRequestError']=['at'=>gmdate('c'),'message'=>'İade satırları doğrulanamadı; son doğrulanan liste korunuyor.'];
        else{
            ReturnRequestSnapshot::publish($state,$scan['returnItems']??[],$scan['from'],$scan['through']);
            if(empty($state['returnRequestError']))$state['returnEvidence']=$scan['returnEvidence']??[];
        }
    }
}

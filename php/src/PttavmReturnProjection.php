<?php
declare(strict_types=1);
namespace Omnigo;

/** Source order statuses only; no invented claim date or bank-refund confirmation. */
final class PttavmReturnProjection
{
    public static function orders(array $orders,bool $includeCancellations=false): array
    {
        $items=[];
        foreach($orders as $order)foreach($order['products']??[] as $line){
            // Only an explicit cancellation is evidence. Failed payment is not a cancellation request.
            $cancelled=$includeCancellations&&($line['status']??null)==='iptal';
            if(!$cancelled&&!in_array($line['status']??'',['iade','gondericisine_teslim_edildi'],true))continue;
            $items[]=['id'=>($cancelled?'cancel:':'line:').$order['externalId'].':'.$line['lineId'],'orderNumber'=>$order['externalId'],'lineId'=>$line['lineId'],
                'status'=>$line['status'],'createdAt'=>null,'orderedAt'=>$order['createdAt'],'recordType'=>'order_line',
                'quantity'=>$line['quantity'],'amountCents'=>$line[$cancelled?'cancelCents':'returnCents']??null,'product'=>$line['title'],'skus'=>ReturnRequestMapper::skus([$line]),'reason'=>''];
        }
        return $items;
    }
}

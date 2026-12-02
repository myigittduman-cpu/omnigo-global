<?php
declare(strict_types=1);
namespace Omnigo;

final class DeliveryTrackingStatus
{
    public static function describe(array $orders): array
    {
        $states=[];
        foreach($orders as $order){
            if(!empty($order['fulfillmentNeedsReview'])||!empty($order['returnIssues']))return self::value('review');
            $status=$order['fulfillmentStatus']??'review';
            if($status==='cancelled'){
                $source=$order['shippingState']??OrderShipping::state($order['provider']??'',$order['details']['status']??'');
                $status=match(true){
                    !empty($order['approvedReturnLines'])=>'returned',
                    $source==='undelivered'=>'undelivered',
                    $source==='cancelled',!empty($order['cancellation']['cancelledQuantity'])=>'cancelled',
                    default=>'review',
                };
            }
            $states[]=$status;
        }
        $states=array_values(array_unique($states));
        return self::value(count($states)===1?$states[0]:($states?'mixed':'review'));
    }

    private static function value(string $status): array
    {
        $labels=['pending'=>'Sevkiyat bekliyor','shipped'=>'Yolda','delivered'=>'Teslim edildi',
            'cancelled'=>'Teslimat iptal edildi','returned'=>'İade edildi','undelivered'=>'Teslim edilemedi',
            'mixed'=>'Kısmi sevkiyat / teslimat',
            'review'=>'Teslimat bilgisi kontrol ediliyor'];
        if(!isset($labels[$status]))$status='review';
        return ['status'=>$status,'statusLabel'=>$labels[$status]];
    }
}

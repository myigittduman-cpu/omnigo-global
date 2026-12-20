<?php
declare(strict_types=1);
namespace Omnigo;

/** Resolve only after the notification's original audience and company checks. */
final class ShopifyNotification
{
    public static function destination(Database $db,array $user,int $company,array $event):?array
    {
        if((int)$event['company_id']!==$company)Http::fail(403,'Bu bildirime erişemezsiniz.');
        $detail=json_decode($event['payload']??'{}',true,32,JSON_THROW_ON_ERROR);
        $payment=in_array('payment_updated',$detail['events']??[],true)||UpcomingPayoutNotice::isEvent($detail);
        if(!$payment&&$event['event_type']!=='order'&&CustomerOrderNotifications::event($detail)===null
            &&!array_intersect(['new_order','cancelled','cancellation_requested','delivery_added','shipment_added'],$detail['events']??[]))return null;
        $source=$detail['payoutChannel']??$event['provider']??'';
        if($payment&&!isset($detail['payoutChannel'])&&$source==='portal'&&isset($detail['targetId'])){
            $source=self::historicalChannel($db,$company,(int)$detail['targetId'],$event['order_key']);
        }
        if(strcasecmp(trim((string)$source),'Shopify')!==0)return null;
        $section=$payment?'payments':'orders';
        (new CustomerPermissions($db,$company))->require($user,$section);
        ShopifyPageScope::requireAvailable($db,$company,$user);
        return ['view'=>'shopify','shopifySection'=>$section,'type'=>$payment?'operation':'order'];
    }

    /** Older edits only recorded the payment id and the hash of its audit reference. */
    private static function historicalChannel(Database $db,int $company,int $record,string $key):string
    {
        $history=$db->run("SELECT id,before_value,after_value FROM audit WHERE company_id=? AND record_id=? AND action IN ('Eklendi','Güncellendi','Hakediş silindi') ORDER BY id DESC",[$company,$record]);
        while($row=$history->fetch()){
            if(!in_array($key,[hash('sha256','payment:'.$row['id']),hash('sha256','admin-payment:'.$row['id'])],true))continue;
            $value=json_decode($row['after_value']??$row['before_value']??'{}',true,32,JSON_THROW_ON_ERROR);
            return (string)($value['channel']??'');
        }
        return '';
    }
}

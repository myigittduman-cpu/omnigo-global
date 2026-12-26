<?php
declare(strict_types=1);
namespace Omnigo;

/** Only these constant descriptions may cross from a source event to a store account. */
final class ClientNotice
{
    private const RULES=[
        'order'=>['newOrder','orders','Yeni sipariş geldi.'],
        'shipment'=>['shipment','shipments','Sevkiyat kaydı değişti.'],
        'user'=>['users','support','Destek talebinde yeni bir işlem yapıldı.'],
        'marketplace_import_started'=>['imports','inventory','Pazaryeri aktarımı başladı.'],
        'marketplace_import_completed'=>['imports','inventory','Pazaryeri aktarımı tamamlandı.'],
        'marketplace_import_failed'=>['imports','inventory','Pazaryeri aktarımı tamamlanamadı.'],
        'inventory_low'=>['stockDepleted','inventory','Stok tükendi.'],
        'inventory_restocked'=>['stockRestocked','inventory','Ürün yeniden stokta.'],
        'inventory_adjusted'=>['stockAdjusted','inventory','Stok güncellendi.'],
        MarketplaceChangeNotice::EVENT=>['stockAdjusted','inventory','Pazaryeri ürün bilgileri değişti.','viewMarketplaceStocks'],
        'purchase_price_updated'=>['stockPurchasePrice','inventory','Alış fiyatı güncellendi.'],
        InventoryPurchaseImport::EVENT=>['stockPurchasePrice','inventory','Alış fiyatı aktarımı tamamlandı.'],
        'cancellation_requested'=>['orderCancellationRequests','orders','Yeni iptal talebi geldi.'],
        'cancelled'=>['orderCancelled','orders','Sipariş iptal edildi.'],
        'return_updated'=>['returns','returns','İade talebi güncellendi.'],
        'delivery_added'=>['transfer','deliveries','Sipariş teslimat listesine eklendi.'],
        'shipment_added'=>['transfer','shipments','Sipariş sevkiyat listesine eklendi.'],
        'dispatched'=>['shipment','shipments','Sevkiyat onaylandı.'],
        'document'=>['documents','orders','Sipariş evrakı güncellendi.'],
        'shipment_document'=>['shipment','shipments','Sevkiyat evrakı güncellendi.','documents'],
    ];

    public static function code(string $type,array $detail):?string
    {
        if(($detail['audience']??'')==='client'||isset($detail['recipientId']))return null;
        if($type==='user'&&!in_array($detail['operation']??null,['reply','reopened'],true))return null;
        if($type!=='operation')return in_array($type,['order','shipment','user'],true)?$type:null;
        $event=$detail['events'][0]??null;
        if(in_array($event,['document_uploaded','document_deleted'],true))return ($detail['section']??'')==='orders'?'document':'shipment_document';
        return is_string($event)&&isset(self::RULES[$event])&&!in_array($event,['order','shipment','user','document','shipment_document'],true)?$event:null;
    }

    public static function summary(string $type,array $detail,int $company):?array
    {
        $code=self::code($type,$detail);
        if(!$code)return null;
        [, $view,$message]=self::RULES[$code];
        if($code===MarketplaceChangeNotice::EVENT&&!isset($detail['saleStock']))$message=MarketplaceChangeNotice::saleDescription($detail['marketplaceChange']??[])??$message;
        if($type==='operation'&&($reason=ActivityNotification::stockReason($detail))!==null){
            $message=rtrim($message,'.').' · '.$reason;
        }
        return ['clientSummary'=>true,'category'=>NotificationCategory::forEvent($type,$detail),'companyId'=>$company,'message'=>$message,'view'=>$view];
    }

    public static function permits(CustomerNotificationPolicy $policy,string $code,int $id,array $floors,string $source='order'):bool
    {
        [$key,$page,,$action]=self::RULES[$code]+[3=>'view'];
        $group=CustomerNotificationPolicy::eventGroup($key);
        return $policy->enabled($key)&&$policy->enabled($group)&&$policy->canView($page,$action)
            &&$id>max((int)($floors[$key][$source]??-1),(int)($floors[$group][$source]??-1));
    }

    public static function predicate(CustomerNotificationPolicy $policy,string $type,string $payload,string $id,array $floors,int $company,string $shipmentSource='audit'):string
    {
        $parts=[];
        foreach(self::RULES as $code=>[$key]){
            $source=$code==='shipment'?$shipmentSource:'order';
            if(!self::permits($policy,$code,PHP_INT_MAX,$floors,$source))continue;
            $group=CustomerNotificationPolicy::eventGroup($key);
            $floor=max((int)($floors[$key][$source]??-1),(int)($floors[$group][$source]??-1));
            $operation="JSON_EXTRACT($payload,'$.events[0]')";
            $document="$operation IN ('document_uploaded','document_deleted')";
            $condition=match($code){
                'order','shipment'=>"$type='$code'",
                'user'=>"$type='user' AND JSON_EXTRACT($payload,'$.operation') IN ('reply','reopened')",
                'document'=>"$type='operation' AND $document AND JSON_EXTRACT($payload,'$.section')='orders'",
                'shipment_document'=>"$type='operation' AND $document AND COALESCE(JSON_EXTRACT($payload,'$.section'),'')<>'orders'",
                MarketplaceChangeNotice::EVENT=>"$type='operation' AND $operation='$code' AND JSON_EXTRACT($payload,'$.marketplaceChange.companyId')=$company",
                default=>"$type='operation' AND $operation='$code'",
            };
            $parts[]="($id>$floor AND $condition)";
        }
        if(!$parts)return '1=0';
        return "(COALESCE($payload,'{}') NOT LIKE '%\"audience\":\"client\"%' AND COALESCE($payload,'{}') NOT LIKE '%\"recipientId\"%' AND (".implode(' OR ',$parts).'))';
    }
}

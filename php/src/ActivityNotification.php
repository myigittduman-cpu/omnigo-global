<?php
declare(strict_types=1);
namespace Omnigo;

/** Shared text for the inbox, web push and native clients. */
final class ActivityNotification
{
    public static function clean(mixed $value): string
    {
        return mb_substr(trim(preg_replace('/[\p{C}\p{Z}]+/u',' ',(string)$value)??''),0,120);
    }
    /** Only fixed labels may appear in customer summaries. Never infer a sale from a negative delta. */
    public static function stockReason(array $detail): ?string
    {
        $event=$detail['events'][0]??null;
        if($event===MarketplaceChangeNotice::EVENT){
            $change=$detail['marketplaceChange']??[];
            if(($change['status']??'')!=='changed'||!in_array('Stok adedi',$change['fields']??[],true))return null;
            $before=$change['beforeQuantity']??null;
            $after=$change['afterQuantity']??null;
            if(!is_int($before)||!is_int($after))return 'Pazaryerinde stok değişti, işlem nedeni bildirilmedi';
            $reason=match($change['stockEvidence']??null){
                'sale'=>'Siparişle eşleşti',
                'sync'=>'Ortak stok eşitlemesi doğrulandı',
                'write'=>'Omnigo stok gönderimi doğrulandı',
                'order'=>'Siparişle eşleşti · Ortak stok kontrolü bekliyor',
                'cancel'=>'İptalle eşleşti · Ortak stok kontrolü bekliyor',
                'return'=>'İadeyle eşleşti · Ortak stok kontrolü bekliyor',
                'movement'=>'Sipariş hareketleriyle eşleşti · Ortak stok kontrolü bekliyor',
                default=>'Pazaryerinde stok değişti, işlem nedeni bildirilmedi',
            };
            $label=MarketplaceChangeNotice::saleDescription($change);
            $sale=$label&&isset($detail['saleStock'])?' · '.$label:'';
            return "$before → $after adet$sale · $reason";
        }
        if(!in_array($event,['inventory_adjusted','inventory_low','inventory_restocked','inventory_restock_delayed'],true))return null;
        return match($detail['movementKind']??null){
            'online_cancel'=>'Sipariş iptali',
            'online_return'=>'Sipariş iadesi',
            'online_cancel_return'=>'Sipariş iptali ve iade',
            'online_correction'=>'Sipariş miktarı düzeltmesi',
            'market_edit'=>'Omnigo üzerinden elle stok güncellemesi',
            'store_sale','horoz_sale'=>'Mağaza satışı',
            'store_return','horoz_return'=>'Mağaza satış iadesi',
            'add','horoz_add'=>'Elle stok girişi',
            'subtract','horoz_subtract'=>'Elle stok düşümü',
            'set','horoz_set'=>'Elle stok düzeltmesi',
            'initialize','horoz_initialize','manual_create'=>'Başlangıç stoğu elle girildi',
            default=>'Değişiklik nedeni kaydedilmemiş',
        };
    }

    public static function message(array $detail): ?string
    {
        if(isset($detail['saleStock'])){
            $sale=$detail['saleStock'];
            return ($sale['status']??null)==='failed'?'Güncellenemeyen pazaryeri var.':
                'Satış nedeniyle stok '.(int)$sale['count'].' adet azaldı. '.self::stockReason($detail).'. Diğer pazaryerlerinde aktarım sorunu olursa ayrıca bildirilecek.';
        }
        $message=self::description($detail);
        $reason=self::stockReason($detail);
        if(($detail['events'][0]??null)==='inventory_adjusted'){
            $provider=self::clean($detail['stockProvider']??'');
            $order=self::clean($detail['stockOrderNumber']??'');
            $actor=self::clean($detail['actorName']??'');
            if($provider!=='')$reason.=' · '.$provider;
            if($order!=='')$reason.=' · Sipariş #'.$order;
            if($actor!==''&&$actor!=='Sistem')$reason.=' · '.$actor;
        }
        return $message!==null&&$reason!==null?rtrim($message,'.').' · '.$reason:$message;
    }

    private static function description(array $detail): ?string
    {
        $events=$detail['events']??[];$actor=self::clean($detail['actorName']??'Kullanıcı');
        if(in_array('inventory_restock_delayed',$events,true)){
            return self::clean($detail['stockProvider']??'').' · '.self::clean($detail['productTitle']??'Ürün')
                .' · '.(int)$detail['expectedQuantity'].' adet ürünün stoğa dönüşü doğrulanamadı.';
        }
        if(in_array('inventory_review',$events,true))return self::clean($detail['productTitle']??'Ürün').' · '.(!empty($detail['negative'])?'Hesaplanan stok eksiye düştü.':'Stok hareketleri doğrulanamadı.').' Ortak stoğu kontrol edin.';
        if(in_array(MarketplaceChangeNotice::EVENT,$events,true))return MarketplaceChangeNotice::message($detail);
        if(in_array(InventoryOrderCatalogueMatch::EVENT,$events,true))
            return self::clean($detail['productTitle']??'Ürün').' · '.self::clean($detail['fromSku']??'').' → '.self::clean($detail['toSku']??'').' (Stok Kartı eşleştirildi)';
        if(in_array('inventory_restocked',$events,true))return self::clean($detail['productTitle']??'Ürün').' yeniden stokta · '.(int)($detail['quantity']??0).' adet.';
        if(in_array('purchase_price_updated',$events,true))return self::clean($detail['productTitle']??'Ürün').' ürününün alış fiyatı güncellendi.';
        if(in_array(InventoryPurchaseImport::EVENT,$events,true))
            return 'Alış fiyatı aktarımı · '.(int)($detail['counts']['applied']??0).' tamamlandı, '.(int)($detail['counts']['review']??0).' onay bekliyor.';
        if(in_array('inventory_adjusted',$events,true)&&isset($detail['stockDifference'])&&$detail['stockDifference']!==0)return self::clean($detail['productTitle']??'Ürün').' · Stok farkı: pazaryeri '.(int)$detail['marketplaceQuantity'].', Omnigo '.(int)$detail['quantity'].' adet.';
        if(in_array('inventory_adjusted',$events,true)&&($detail['stockMode']??null)==='common')
            return self::clean($detail['productTitle']??'Ürün').' · Ortak stok hareketi '.sprintf('%+d',(int)$detail['delta']).' adet';
        if(in_array('inventory_adjusted',$events,true)&&in_array($detail['stockMode']??null,['store','marketplace'],true))
            return self::clean($detail['productTitle']??'Ürün').' · Stok güncellendi: '.(int)$detail['quantity'].' adet.';
        if(in_array('inventory_adjusted',$events,true))return self::clean($detail['productTitle']??'Ürün').' · Ortak stok güncellendi: '.(int)($detail['quantity']??0).' adet.';
        if(in_array('inventory_low',$events,true))return 'Stok tükendi: '.self::clean($detail['productTitle']??'Ürün').' · '.(($detail['stockMode']??'')==='horoz'?'Ortak stok':'Toplam stok').': '.(int)($detail['quantity']??0).' adet.';
        if(in_array('dispatched',$events,true))return self::clean($detail['city']??'Seçili şehir')." için ".(int)($detail['orderCount']??0).' sipariş, '.(int)($detail['pieceCount']??0).' parça sevk edildi.';
        if(in_array('return_updated',$events,true))return ($detail['isNewReturn']??false)===true?'Yeni iade talebi geldi.':'İade durumu: '.self::clean($detail['statusLabel']??'Güncellendi').'.';
        if(in_array('document_uploaded',$events,true))return $actor.', bir '.(($detail['documentKind']??'')==='invoice'?'fatura':'teslimat evrağı').' yükledi.';
        if(in_array('document_deleted',$events,true))return $actor.', bir '.(($detail['documentKind']??'')==='invoice'?'faturayı':'teslimat evrağını').' kaldırdı.';
        return null;
    }
    public static function shipment(array $detail): string
    {
        $actor=self::clean($detail['actorName']??'Müşteri kullanıcısı');
        if(($detail['operation']??'')==='document'){
            $name=self::clean($detail['documentSubject']??'');
            $invoice=in_array('invoiceDocument',$detail['fields']??[],true);
            if(!$invoice)return $name===''?'Teslimat evrağı sisteme yüklendi':$name.' teslimat evrağı sisteme yüklendi';
            $uploader=self::clean($detail['actorName']??'');
            $subject=$name===''?'Fatura':$name.' faturası';
            return $subject.($uploader===''?'':' '.$uploader.' tarafından').' sisteme yüklendi';
        }
        return $actor.', Sevkiyatlar listesinde '.match($detail['operation']??''){'create'=>'bir ekleme yaptı','delete','undo'=>'bir kaydı kaldırdı','restore'=>'bir kaydı geri aldı','status'=>'sipariş durumunu güncelledi',default=>'bir kaydı düzenledi'}.'.';
    }
    public static function key(array $detail): string
    {
        $events=$detail['events']??[];
        if(array_intersect(['inventory_low','inventory_restocked','inventory_restock_delayed','inventory_adjusted','inventory_review','purchase_price_updated',InventoryOrderCatalogueMatch::EVENT,InventoryPurchaseImport::EVENT,MarketplaceChangeNotice::EVENT],$events))return 'stock';
        if(array_intersect(['cancelled','cancellation_requested'],$events))return 'cancellation';
        if(in_array('return_updated',$events,true))return 'returns';
        if(in_array('dispatched',$events,true))return 'shipment';
        if(array_intersect(['document_uploaded','document_deleted'],$events))return ($detail['section']??'shipments')==='orders'?'documents':'shipment';
        return 'transfer';
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

/** Operational delivery records for the Fiesta Amazon seller, separate from sales and stock. */
final class AmazonOrderDelivery
{
    public const PROVIDER='Amazon Türkiye';

    public function __construct(private Database $db,private DeliveryCipher $cipher){}

    public static function enabled(Database $db,int $company): bool
    {
        return (new UpcomingPayoutStore($db))->fiesta()===$company;
    }

    public static function evidence(array $raw): ?array
    {
        $address=$raw['recipient']['deliveryAddress']??[];
        if(($raw['salesChannel']['marketplaceId']??null)!==DirectMarketplaceReadClient::AMAZON_TURKEY
            ||($raw['fulfillment']['fulfilledBy']??null)!=='MERCHANT'
            ||($address['countryCode']??'TR')!=='TR')return null;
        $state=match($raw['fulfillment']['fulfillmentStatus']??null){
            'UNSHIPPED'=>'pending','SHIPPED'=>'shipped','DELIVERED'=>'delivered','CANCELED','CANCELLED'=>'cancelled',
            'PARTIALLY_SHIPPED'=>'partial',default=>null,
        };
        if($state===null)return null;
        $number=(string)($raw['orderId']??'');
        if(!preg_match('/^\d{3}-\d{7}-\d{7}$/D',$number))return null;
        $city=DeliveryMapper::city($address['stateOrRegion']??'');
        if($city==='Diğer / Kontrol')$city=DeliveryMapper::city($address['city']??'');
        $street=self::contact($address['addressLine1']??'',1500);
        if($street!=='')$street=implode(', ',array_filter([$street,self::contact($address['addressLine2']??'',1500),self::contact($address['addressLine3']??'',1500)]));
        $district=DeliveryDistrict::verified($city,[$address['districtOrCounty']??'',$address['city']??''],$street);
        return ['orderNumber'=>$number,'state'=>$state,'updatedAt'=>DeliveryMapper::text($raw['lastUpdatedTime']??'',40),
            'buyerName'=>self::contact($raw['buyer']['buyerName']??'',240),
            'recipientName'=>self::contact($address['name']??'',240),
            'address'=>$street,'city'=>$city,'district'=>$district,'postalCode'=>DeliveryMapper::text($address['postalCode']??'',25)];
    }

    private static function contact(mixed $value,int $limit): string
    {
        $text=DeliveryMapper::text($value,$limit);
        return preg_match('/[\p{L}\p{N}]/u',$text)&&!preg_match('/\*{2,}/u',$text)?$text:'';
    }

    /** Must run with the existing company lock. The API and a verified correction use the same line keys. */
    public function store(int $company,array $order,array $source,array $corrections=[]): void
    {
        $ref=$order['externalId']??'';
        if($ref!==$source['orderNumber']||!self::enabled($this->db,$company))return;
        $repo=new DeliveryRepository($this->db,$this->cipher);
        $record=$this->db->one('SELECT * FROM delivery_orders WHERE company_id=? AND provider=? AND external_id=?',[$company,self::PROVIDER,$ref]);
        $old=$record?$repo->decode($record):[];
        $sourceTime=strtotime($source['updatedAt']);
        if($old&&$sourceTime!==false&&strtotime($old['details']['sourceUpdatedAt']??'')>$sourceTime)return;
        if(($old['shippingState']??'')==='cancelled'&&$source['state']!=='cancelled')return;
        if(($old['shippingState']??'')==='delivered'&&in_array($source['state'],['pending','partial','shipped'],true))return;
        if(!$old&&!in_array($source['state'],['pending','shipped'],true))return;
        $created=$order['createdAt']??'';
        if(strtotime($created)===false)throw new SyncFailure(422);
        $state=$source['state'];
        $status=match($state){
            'pending'=>'Sevk bekliyor','shipped'=>'Kargolandı','delivered'=>'Teslim edildi','cancelled'=>'İptal edildi',default=>'Kısmi sevkiyat',
        };
        $active=in_array($state,['pending','shipped'],true);
        $products=[];$cancelled=[];$shipmentItems=[];$cancellation=[];
        $buyer=$source['buyerName']?:($old['buyerName']??'');
        $recipient=$source['recipientName']?:($old['details']['recipientName']??'');
        $city=$source['city']==='Diğer / Kontrol'?($old['city']??$source['city']):$source['city'];
        $sameLocality=$city===($old['city']??null)
            &&($source['district']===''||$source['district']===($old['district']??''));
        $address=$source['address']?:($sameLocality?($old['address']??''):'');
        $district=$source['district']?:($sameLocality?($old['district']??''):'');
        foreach($order['products']??[] as $product){
            $quantity=(int)($product['quantity']??0);$lineId=(string)($product['lineId']??'');
            if($quantity<1||$lineId==='')continue;
            $removed=$state==='cancelled'?$quantity:0;
            $products[]=[...$product,'status'=>$status,'shippingState'=>$state,'cancelledQuantity'=>$removed];
            $cancellation[$lineId]=['quantity'=>$quantity,'cancelledQuantity'=>$removed];
            if($removed)$cancelled[]=['lineId'=>$lineId,'title'=>$product['title'],'quantity'=>$removed];
            $shipmentItems[]=['key'=>hash('sha256',json_encode([$ref,$lineId],JSON_THROW_ON_ERROR)),
                'payload'=>['orderedAt'=>$created,'customerName'=>$buyer,'recipientName'=>$recipient,'phone'=>'','deliveryAddress'=>$address,
                    'province'=>$city,'district'=>$district,'productName'=>$product['title'],'sellerStockCode'=>$product['sku']??'',
                    'quantity'=>$quantity,'packageStatus'=>$status,'marketplaceShipping'=>$state==='partial'?'review':$state,
                    'marketplaceCancellation'=>['quantity'=>$quantity,'cancelledQuantity'=>$removed,'partial'=>false]]];
        }
        if(!$products)return;
        $fields=['provider'=>self::PROVIDER,'externalId'=>$ref,'orderNumber'=>$ref,'createdAt'=>$created,'buyerName'=>$buyer,'phone'=>'',
            'address'=>$address,'city'=>$city,'district'=>$district,'status'=>$status,'deliveryStatus'=>$status,'shippingState'=>$state,
            'active'=>$active,'products'=>$active?$products:[],'cancelledProducts'=>$cancelled,'shipmentItems'=>$shipmentItems,
            'details'=>['recipientName'=>$recipient,'postalCode'=>$source['postalCode']?:($sameLocality?($old['details']['postalCode']??''):''),
                'sourceUpdatedAt'=>$sourceTime===false?($old['details']['sourceUpdatedAt']??''):$source['updatedAt'],'products'=>$products],
            'cancellation'=>['quantity'=>array_sum(array_column($products,'quantity')),'cancelledQuantity'=>array_sum(array_column($cancelled,'quantity')),
                'partial'=>false,'lines'=>$cancellation]];
        if($corrections){
            $fields['manualCorrections']=[...($old['manualCorrections']??[]),...$corrections];
            $fields['details']['postalCode']=$corrections['postalCode']??$fields['details']['postalCode'];
        }
        unset($fields['manualCorrections']['postalCode']);
        $repo->ingest($company,DeliveryMapper::finish($fields),false);
    }
}

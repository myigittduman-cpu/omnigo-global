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
        // Terminal orders need a status update only. Do not collect new contact or tracking data.
        if (in_array($state, ['delivered', 'cancelled'], true)) {
            return [
                'orderNumber'=>$number, 'state'=>$state, 'updatedAt'=>DeliveryMapper::text($raw['lastUpdatedTime']??'',40),
                'buyerName'=>'', 'recipientName'=>'', 'amazonLabels'=>null, 'address'=>'',
                'city'=>'Diğer / Kontrol', 'district'=>'', 'postalCode'=>''
            ];
        }
        $city=DeliveryMapper::city($address['stateOrRegion']??'');
        if($city==='Diğer / Kontrol')$city=DeliveryMapper::city($address['city']??'');
        $street=self::contact($address['addressLine1']??'',1500);
        if($street!=='')$street=implode(', ',array_filter([$street,self::contact($address['addressLine2']??'',1500),self::contact($address['addressLine3']??'',1500)]));
        $district=DeliveryDistrict::verified($city,[$address['districtOrCounty']??'',$address['municipality']??'',$address['city']??''],$street);
        return ['orderNumber'=>$number,'state'=>$state,'updatedAt'=>DeliveryMapper::text($raw['lastUpdatedTime']??'',40),
            // The purchaser can differ from the addressee. Only collect the shipping recipient.
            'buyerName'=>'',
            'recipientName'=>self::contact($address['name']??'',240),
            'amazonLabels'=>self::packageLabels($raw),
            'address'=>$street,'city'=>$city,'district'=>$district,'postalCode'=>DeliveryMapper::text($address['postalCode']??'',25)];
    }

    /** Packages may split a line. Never print one package's tracking number for another. */
    private static function packageLabels(array $raw): ?array
    {
        if(!isset($raw['packages']))return null;
        $quantities=[];$labels=[];$seen=[];
        foreach($raw['orderItems']??[] as $item){
            $quantities[$item['orderItemId']??'']=$item['quantityOrdered']??0;
        }
        if(!is_array($raw['packages']))return [];
        foreach($raw['packages'] as $package){
            if(($package['packageStatus']['status']??'')==='CANCELLED'
                ||($package['packageStatus']['detailedStatus']??'')==='LABEL_CANCELLED')continue;
            if(!is_array($package['packageItems']??null))return [];
            $code=DeliveryShippingLabels::code($package['trackingNumber']??null);
            foreach($package['packageItems'] as $part){
                $id=DeliveryMapper::text($part['orderItemId']??'',100);
                if($id===''||!isset($quantities[$id]))continue;
                if(isset($seen[$id])){unset($labels[$id]);continue;}
                $seen[$id]=true;
                if(!$code||$quantities[$id]<1||($part['quantity']??null)!==$quantities[$id]
                    ||!in_array($package['packageStatus']['status']??'',['SHIPPED','DELIVERED','IN_TRANSIT'],true))continue;
                $labels[$id]=['packageId'=>DeliveryMapper::text($package['packageReferenceId']??'',100),
                    'value'=>$code,'carrier'=>DeliveryShippingLabels::carrier($package['carrier']??'')];
            }
        }
        return $labels;
    }

    /** Rotate through recent complete addresses separately so missing labels cannot starve address retries. */
    public function labelCandidate(int $company,array $current,int &$cursor):array
    {
        if(!self::enabled($this->db,$company))return [];
        $rows=$this->db->all('SELECT id,external_id,version,payload FROM delivery_orders WHERE company_id=? AND provider=? AND active=1 AND city<>? AND updated>=? AND id>? ORDER BY id LIMIT 20',
            [$company,self::PROVIDER,'Diğer / Kontrol',gmdate('c',time()-30*86400),$cursor]);
        foreach($rows as $row){
            $cursor=(int)$row['id'];
            $ref=$row['external_id'];
            if(isset($current[$ref]))continue;
            $old=$this->cipher->open($company,'order:'.self::PROVIDER.':'.$ref,$row['payload']);
            if(($old['shippingState']??null)!=='shipped'||!empty($old['details']['amazonLabels'])
                ||strtotime($old['createdAt']??'')<time()-30*86400)continue;
            return [$ref=>['retryId'=>$cursor,'retryVersion'=>(int)$row['version'],'labelOnly'=>true]];
        }
        if(count($rows)<20)$cursor=0;
        return [];
    }

    /** Under the company lock, only attach fully verified package labels to the unchanged encrypted snapshot. */
    private function attachLabels(int $company,array $row,array $source):void
    {
        if(!$this->db->pdo->inTransaction()||!self::enabled($this->db,$company)
            ||$source['state']!=='shipped'||empty($source['amazonLabels']))return;
        $scope='order:'.self::PROVIDER.':'.$row['external_id'];
        $value=$this->cipher->open($company,$scope,$row['payload']);
        $items=$value['details']['products']??[];
        if(!$items||!empty($value['details']['amazonLabels'])||count($items)!==count($source['reportLines']??[])
            ||count($items)!==count($source['amazonLabels']))return;
        foreach($items as $item){
            $line=$item['lineId'];
            if(empty($source['amazonLabels'][$line]['value'])||empty($source['amazonLabels'][$line]['carrier'])
                ||!in_array([$line,$item['sku']??'',$item['quantity']],$source['reportLines'],true))return;
        }
        $value['details']['amazonLabels']=$source['amazonLabels'];
        $hash=hash('sha256',json_encode($value,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
        $this->db->run('UPDATE delivery_orders SET payload=?,source_hash=?,version=version+1,updated=? WHERE company_id=? AND id=? AND version=?',
            [$this->cipher->seal($company,$scope,$value),$hash,gmdate('c'),$company,$row['id'],$row['version']]);
    }

    /** Retry incomplete deliveries even after the order watermark advances. Only the cursor is checkpointed. */
    public static function retryCandidates(Database $db,int $company,array $current,int &$cursor): array
    {
        $rows=$db->all('SELECT id,external_id,version FROM delivery_orders WHERE company_id=? AND provider=? AND active=1 AND city=? AND updated>=? AND id>? ORDER BY id LIMIT 3',
            [$company,self::PROVIDER,'Diğer / Kontrol',gmdate('c',time()-30*86400),$cursor]);
        $retry=[];
        foreach($rows as $row){
            $ref=$row['external_id'];
            if(!isset($current[$ref]))$retry[$ref]=['retryVersion'=>(int)$row['version'],'retryId'=>(int)$row['id']];
        }
        if(!$rows)$cursor=0;
        elseif(!$retry)$cursor=(int)end($rows)['id'];
        return $retry;
    }

    /** Bound optional calls so an unavailable detail endpoint never holds up order intake. */
    public static function completePage(array $deliveries,DirectMarketplaceReadClient $client,array $config,int $deadline,?int &$cursor=null): array
    {
        $until=min($deadline-2,time()+8);$remaining=3;
        foreach($deliveries as $ref=>$source){
            if($remaining===0||time()>=$until)break;
            if(!isset($source['retryId'])){
                if(!in_array($source['state'],['pending','shipped'],true))continue;
                if($source['address']!==''&&$source['recipientName']!==''&&($source['state']==='pending'||$source['amazonLabels']))continue;
            }
            --$remaining;
            if(isset($source['retryId'])&&empty($source['labelOnly']))$cursor=$source['retryId'];
            try{
                $detail=$client->amazonDeliveryDetail($config,$ref,$until);
            }catch(SyncFailure $failure){
                if($failure->httpStatus===404)continue;
                break;
            }
            if(isset($source['retryId'])){
                if($detail)$deliveries[$ref]=$source+$detail;
                continue;
            }
            if(!$detail||$detail['state']!==$source['state']||$detail['updatedAt']!==$source['updatedAt'])continue;
            foreach(['city','district','postalCode','address','recipientName'] as $key){
                $missing=$key==='city'?'Diğer / Kontrol':'';
                if($source[$key]!==$missing&&$detail[$key]!==$missing&&$source[$key]!==$detail[$key])continue 2;
                if($source[$key]===$missing)$source[$key]=$detail[$key];
            }
            $source['amazonLabels']??=$detail['amazonLabels'];
            $deliveries[$ref]=$source;
        }
        return $deliveries;
    }

    /** Recheck the snapshot under the company lock and only fill the unchanged delivery. */
    public function recover(int $company,array $source): void
    {
        if(!isset($source['retryId'],$source['orderNumber']))return;
        $row=$this->db->one('SELECT * FROM delivery_orders WHERE company_id=? AND provider=? AND external_id=? AND id=? AND version=? AND active=1',
            [$company,self::PROVIDER,$source['orderNumber'],$source['retryId'],$source['retryVersion']]);
        if(!$row)return;
        $old=(new DeliveryRepository($this->db,$this->cipher))->decode($row);
        if($old['shippingState']!==$source['state']||empty($source['updatedAt'])||($old['details']['sourceUpdatedAt']??'')!==$source['updatedAt']
            ||(!empty($old['details']['postalCode'])&&$source['postalCode']!==''&&$old['details']['postalCode']!==$source['postalCode'])
            ||(!empty($old['details']['recipientName'])&&$source['recipientName']!==''&&$old['details']['recipientName']!==$source['recipientName'])
            ||(!empty($old['district'])&&$source['district']!==''&&$old['district']!==$source['district'])
            ||($old['city']!=='Diğer / Kontrol'&&$old['city']!==$source['city'])
            ||($old['address']!==''&&$source['address']!==''&&$old['address']!==$source['address']))return;
        if(!empty($source['labelOnly'])){
            $this->attachLabels($company,$row,$source);
            return;
        }
        if(($old['address']!==''||$source['address']==='')&&(!empty($old['details']['recipientName'])||$source['recipientName']===''))return;
        if(isset($source['reportMatched'])){
            $products=$old['details']['products']??[];
            if(!$products||count($products)!==count($source['reportLines']))return;
            foreach($products as $product){
                if(!in_array([$product['lineId'],$product['sku']??'',$product['quantity']],$source['reportLines'],true))return;
            }
        }
        $order=['externalId'=>$old['externalId'],'createdAt'=>$old['createdAt'],'products'=>$old['details']['products']];
        $this->store($company,$order,$source);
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
        $priorRecipient=$old['details']['recipientName']??'';
        $city=$source['city']==='Diğer / Kontrol'?($old['city']??$source['city']):$source['city'];
        $sameLocality=$city===($old['city']??null)
            &&($source['district']===''||empty($old['district'])||$source['district']===$old['district'])
            &&($source['postalCode']===''||empty($old['details']['postalCode'])||$source['postalCode']===$old['details']['postalCode']);
        $sameRecipient=$source['recipientName']===''||$priorRecipient===''||$source['recipientName']===$priorRecipient;
        $sameAddress=$source['address']===''||empty($old['address'])||$source['address']===$old['address'];
        $recipient=$source['recipientName']?:($sameLocality&&$sameAddress?$priorRecipient:'');
        $address=$source['address']?:($sameLocality&&$sameRecipient?($old['address']??''):'');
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
        if(in_array($state,['shipped','delivered'],true)){
            $labels=$source['amazonLabels']??null;
            if($labels===null&&array_column($products,'quantity','lineId')===array_column($old['details']['products']??[],'quantity','lineId')){
                $labels=$old['details']['amazonLabels']??[];
            }
        }
        $fields=['provider'=>self::PROVIDER,'externalId'=>$ref,'orderNumber'=>$ref,'createdAt'=>$created,'buyerName'=>$buyer,'phone'=>'',
            'address'=>$address,'city'=>$city,'district'=>$district,'status'=>$status,'deliveryStatus'=>$status,'shippingState'=>$state,
            'active'=>$active,'products'=>$active?$products:[],'cancelledProducts'=>$cancelled,'shipmentItems'=>$shipmentItems,
            'details'=>['recipientName'=>$recipient,'postalCode'=>$source['postalCode']?:($sameLocality?($old['details']['postalCode']??''):''),
                'sourceUpdatedAt'=>$sourceTime===false?($old['details']['sourceUpdatedAt']??''):$source['updatedAt'],'products'=>$products],
            'cancellation'=>['quantity'=>array_sum(array_column($products,'quantity')),'cancelledQuantity'=>array_sum(array_column($cancelled,'quantity')),
                'partial'=>false,'lines'=>$cancellation]];
        if(!empty($labels))$fields['details']['amazonLabels']=$labels;
        if($corrections){
            $fields['manualCorrections']=[...($old['manualCorrections']??[]),...$corrections];
            $fields['details']['postalCode']=$corrections['postalCode']??$fields['details']['postalCode'];
        }
        unset($fields['manualCorrections']['postalCode']);
        $repo->ingest($company,DeliveryMapper::finish($fields),false);
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

final class DirectMarketplacePages
{
    public const AMAZON_LISTINGS_LIMIT=1000;

    public static function orders(string $provider,array $data,int $page,bool $amazonDelivery=false): array
    {
        if($provider==='shopify'){
            $items=[];
            foreach(self::rows($data['nodes']??null) as $row){
                $lines=[];
                foreach($row['lineItems']['nodes'] as $line)$lines[]=self::line($line['id'],$line['sku'],$line['title'],$line['quantity']);
                $money=$row['currentTotalPriceSet']['shopMoney']??[];
                $order=self::order($row['id'],$row['createdAt'],$row['cancelledAt']?'CANCELLED':$row['displayFulfillmentStatus'],
                    $lines,self::money($money['amount']??null,$money['currencyCode']??null));
                if(!empty($row['name']))$order['orderNumbers']=[self::identity($row['name'])];
                $order['shopifyTest']=$row['test']??null;
                $received=$row['totalReceivedSet']['shopMoney']??[];
                $refunded=$row['totalRefundedSet']['shopMoney']??[];
                $gross=self::money($received['amount']??null,$received['currencyCode']??null);
                $refund=self::money($refunded['amount']??null,$refunded['currencyCode']??null);
                if($order['shopifyTest']===false && $gross!==null && $refund!==null && $gross>0){
                    $cancelled=$order['state']==='CANCELLED';
                    $order['shopifySale']=['grossCents'=>$gross,'cancelCents'=>$cancelled?$gross:0,'returnCents'=>$cancelled?0:$refund];
                }
                $items[]=$order;
            }
            return ['items'=>$items,'next'=>ShopifyRead::next($data)];
        }
        $items=self::rows(match($provider){
            'amazontr'=>$data['orders']??null,
            'ciceksepeti'=>$data['supplierOrderListWithBranch']??null,
            'teknosa','mediamarkt'=>$data['orders']??null,
        });
        $next=$provider==='ciceksepeti'
            ?(count($items)===DirectMarketplaceReadClient::PAGE_SIZE?$page+1:null)
            :self::next($provider,$data,$page,count($items),'total_count');
        $rows=[];$deliveries=[];
        foreach($items as $item){
            $rows[]=match($provider){
                'amazontr'=>self::amazonOrder($item),
                'ciceksepeti'=>self::flowersOrder($item),
                'teknosa','mediamarkt'=>self::miraklOrder($item),
            };
            if($amazonDelivery&&$provider==='amazontr'){
                $delivery=AmazonOrderDelivery::evidence($item);
                if($delivery!==null)$deliveries[$delivery['orderNumber']]=$delivery;
            }
        }
        return ['items'=>$rows,'next'=>$next,...($deliveries?['deliveries'=>$deliveries]:[])];
    }

    public static function catalog(string $provider,array $data,int $page): array
    {
        if($provider==='shopify'){
            $items=[];
            foreach(self::rows($data['nodes']??null) as $row){
                $qty=$row['inventoryItem']['inventoryLevel']['quantities'][0]['quantity']??null;
                $items[]=['id'=>self::identity($row['id']),'title'=>self::identity($row['displayName'],500),
                    'sku'=>$row['sku']??'','barcode'=>$row['barcode']??'','quantity'=>is_int($qty)&&$qty>=0?$qty:null,
                    'offerPriceCents'=>self::money($row['price'],$data['currency']),
                    'saleActive'=>isset($row['product']['status'])?$row['product']['status']==='ACTIVE'&&!empty($row['product']['onlineStoreUrl']):null];
            }
            $next=ShopifyRead::next($data);
            return ['items'=>$items,'next'=>$next!==null,'cursor'=>$next,'totalPages'=>null,
                'reportedOfferCount'=>null,'expectedOfferCount'=>null];
        }
        [$key,$total]=match($provider){
            'amazontr'=>['items','numberOfResults'],
            'ciceksepeti'=>['products','totalCount'],
            'teknosa','mediamarkt'=>['offers','total_count'],
        };
        $rows=self::rows($data[$key]??null);
        $items=[];$pending=[];
        foreach($rows as $row){
            // Çiçeksepeti counts pending submissions before assigning a catalogue ID.
            // Keep the seller identifiers out of the inventory ID namespace.
            if($provider==='ciceksepeti'&&array_key_exists('productCode',$row)&&$row['productCode']===null
                &&($row['isActive']??null)===false&&in_array($row['productStatusType']??null,[2,'2','ONAY BEKLİYOR'],true)){
                $pending[]=['sku'=>self::identity($row['stockCode']??$row['StockCode']??null),
                    'barcode'=>self::identity($row['barcode']??null)];
                continue;
            }
            $item=match($provider){
                'amazontr'=>self::amazonListing($row),
                'ciceksepeti'=>self::flowersListing($row),
                'teknosa','mediamarkt'=>[
                    'id'=>$row['offer_id']??null,'title'=>$row['product_title']??null,'sku'=>$row['shop_sku']??'',
                    'displayIdentifiers'=>InventoryMarketplaceIdentifiers::mirakl($row),
                    'quantity'=>$row['quantity']??null,'saleActive'=>$row['active']??null,
                    'offerPriceCents'=>InventoryCatalogOfferPrice::extract('mediamarkt',$row),
                ],
            };
            $item['sourceContent']=InventoryListingContent::fromSource($row);
            $item['id']=self::identity($item['id']);
            $item['title']=self::identity($item['title'],500);
            if($item['quantity']!==null)$item['quantity']=self::number($item['quantity']);
            $items[]=$item;
        }
        if(!is_int($data[$total]??null)&&!is_string($data[$total]??null))throw new SyncFailure(422);
        $totalItems=self::number($data[$total]);
        $next=self::next($provider,$data,$page,count($rows),$total);
        if($provider==='amazontr'){
            // Listings Items can only page through the first 1,000 results of one query.
            $totalPages=$totalItems>0&&$totalItems<=self::AMAZON_LISTINGS_LIMIT
                ?(int)ceil($totalItems/DirectMarketplaceReadClient::AMAZON_LISTINGS_PAGE_SIZE):null;
        }else{
            $totalPages=(int)ceil($totalItems/DirectMarketplaceReadClient::PAGE_SIZE);
        }
        // The Mirakl feed omits previously unseen inactive offers at intake.
        // An explicitly empty seller catalogue is still conclusive.
        $completeScope=$totalItems===0||$provider==='ciceksepeti'
            ||($provider==='amazontr'&&$totalItems<self::AMAZON_LISTINGS_LIMIT);
        return ['items'=>$items,'next'=>$next!==null,'cursor'=>is_string($next)?$next:null,'totalPages'=>$totalPages,
            ...($pending?['pending'=>$pending,'pageKeys'=>[...array_column($items,'id'),...$pending]]:[]),
            'reportedOfferCount'=>$totalItems,'expectedOfferCount'=>$completeScope?$totalItems:null];
    }

    private static function rows(mixed $value): array
    {
        if(!is_array($value)||!array_is_list($value)||count($value)>100||array_filter($value,static fn($row)=>!is_array($row)))throw new SyncFailure(422);
        return $value;
    }

    private static function flowersListing(array $row):array
    {
        $status=$row['productStatusType']??null;
        $state=match($status){
            3,'3','YAYINDA'=>'active',
            5,'5','PASİF','PASIF'=>'closed',
            8,'8','STOĞU BİTENLER'=>'depleted',
            1,'1',2,'2',4,'4','TASLAK','ONAY BEKLİYOR','RET EDİLMİŞ'=>'closed',
            default=>null,
        };
        if(($row['isActive']??null)===false&&($state==='active'||$state===null))$state='closed';
        return [
            'id'=>$row['productCode']??null,'title'=>$row['productName']??null,'sku'=>$row['stockCode']??$row['StockCode']??'',
            'quantity'=>($row['isUseStockQuantity']??true)===true?($row['StockQuantity']??$row['stockQuantity']??$row['stock']??null):null,
            'barcode'=>$row['barcode']??'','saleActive'=>$state===null?null:$state==='active','saleState'=>$state,
            ...($status==='RET EDİLMİŞ'?['saleRestriction'=>'rejected']:[]),
            'offerPriceCents'=>InventoryCatalogOfferPrice::extract('ciceksepeti',$row),
            'imageCandidates'=>InventoryImageCandidates::extract($row),
        ];
    }

    private static function next(string $provider,array $data,int $page,int $count,string $total): int|string|null
    {
        if($provider==='amazontr'){
            $cursor=$data['pagination']['nextToken']??null;
            return $cursor===null?null:self::identity($cursor,4096);
        }
        $remaining=self::number($data[$total]??null)>$page*DirectMarketplaceReadClient::PAGE_SIZE+$count;
        if($remaining&&$count!==DirectMarketplaceReadClient::PAGE_SIZE)throw new SyncFailure(422);
        return $remaining?$page+1:null;
    }

    private static function amazonListing(array $row): array
    {
        $summary=null;
        foreach($row['summaries']??[] as $entry){
            if(($entry['marketplaceId']??null)===DirectMarketplaceReadClient::AMAZON_TURKEY){$summary=$entry;break;}
        }
        if(!$summary)throw new SyncFailure(422);
        $quantity=$row['fbaSellableQuantity']??null;
        foreach($row['fulfillmentAvailability']??[] as $stock){
            if(($stock['fulfillmentChannelCode']??null)==='DEFAULT'){$quantity=$stock['quantity']??null;break;}
        }
        return [
            'id'=>$row['sku']??null,'sku'=>$row['sku']??'',
            'displayIdentifiers'=>['catalogId'=>$summary['asin']??null],
            'title'=>$summary['itemName']??$row['sku']??null,'quantity'=>$quantity,
            'saleActive'=>in_array('BUYABLE',$summary['status']??[],true),
            'stockWriteEligible'=>empty($summary['fnSku'])&&AmazonTurkeyStockGateway::sellerStock($row)!==null,
            'offerPriceCents'=>AmazonTurkeyStockGateway::retailPrice($row),
        ];
    }

    private static function amazonOrder(array $row): array
    {
        if(($row['salesChannel']['marketplaceId']??null)!==DirectMarketplaceReadClient::AMAZON_TURKEY)throw new SyncFailure(422);
        $items=[];
        $zeroUnits=true;
        foreach(self::rows($row['orderItems']??null) as $item){
            $line=self::line($item['orderItemId']??null,$item['product']['sellerSku']??'',$item['product']['title']??'',$item['quantityOrdered']??null);
            $price=$item['product']['price']['unitPrice']??[];
            $unitPrice=self::money($price['amount']??null,$price['currencyCode']??null);
            if($unitPrice!==null)$line['unitPriceCents']=$unitPrice;
            $items[]=$line;
            $zeroUnits=$zeroUnits&&$item['quantityOrdered']===0&&($item['fulfillment']['quantityFulfilled']??null)===0
                &&($item['fulfillment']['quantityUnfulfilled']??null)===0&&empty($item['proceeds']);
        }
        $state=match($row['fulfillment']['fulfillmentStatus']??null){
            'PENDING','PENDING_AVAILABILITY'=>'WAITING_DEBIT_PAYMENT','UNSHIPPED'=>'SHIPPING',
            'SHIPPED','PARTIALLY_SHIPPED'=>'SHIPPED','DELIVERED'=>'RECEIVED','CANCELLED','CANCELED'=>'CANCELED',default=>'MIXED',
        };
        $order=self::order($row['orderId']??null,$row['createdTime']??null,$state,$items,self::money($row['proceeds']['grandTotal']['amount']??null,$row['proceeds']['grandTotal']['currencyCode']??null));
        $order['stockFulfillment']=$row['fulfillment']['fulfilledBy']??null;
        // An unfulfilled cancellation has no sale. Its original checkout total can still be unknown.
        if($state==='CANCELED'&&$items&&$zeroUnits&&empty($row['proceeds']))$order['amazonRemainingCents']=0;
        return $order;
    }

    private static function flowersOrder(array $row): array
    {
        $raw=($row['orderCreateDate']??'').' '.($row['orderCreateTime']??'');
        $date=\DateTimeImmutable::createFromFormat('!d/m/Y H:i',$raw,new \DateTimeZone('Europe/Istanbul'));
        if(!$date||$date->format('d/m/Y H:i')!==$raw)throw new SyncFailure(422);
        $label=str_replace("i\u{0307}",'i',mb_strtolower(trim((string)($row['orderProductStatus']??''))));
        $state=match($label){
            'iptal edildi','sipariş iptal edildi'=>'CANCELED',
            'iade edildi'=>'RETURNED',
            default=>match((int)($row['orderItemStatusId']??0)){
                1,2=>'STAGING',5=>'SHIPPED',7=>'RECEIVED',11=>'SHIPPING',
                default=>'MIXED',
            },
        };
        $item=self::line($row['orderItemId']??null,$row['stockCode']??$row['code']??'',$row['name']??'',$row['quantity']??null);
        // GetOrders returns a line total, including all units. The order may span pages.
        $amount=self::money($row['totalPrice']??null,'TRY');
        if($amount!==null)$item['flowerTotalCents']=$amount;
        $order=self::order($row['orderId']??null,$date->format(DATE_ATOM),$state,[$item],null)+['directLineStates'=>[$item['lineId']=>$state]];
        // Optional allowance metadata must never block the order import or reach product details.
        $rate=$row['allowanceRate']??null;
        if($state==='RECEIVED'&&$amount>0&&is_numeric($rate)&&(float)$rate>0&&(float)$rate<=1
            &&is_numeric($row['itemPrice']??null)&&$row['itemPrice']>0&&$row['itemPrice']<=1000000000
            &&(int)round((float)$row['itemPrice']*100)*$item['quantity']===$amount
            &&empty($row['cancellationResult'])&&empty($row['branchDiscountPart'])&&empty($row['csDiscountPart'])){
            $order['flowerEstimates']=[$item['lineId']=>(int)round($amount*(float)$rate)];
        }
        return $order;
    }

    /** Match the adapter's last observation per order item. Never report partial totals. */
    public static function flowerTotal(array $lines):?int
    {
        if(!$lines)return null;
        $amounts=[];
        foreach($lines as $line){
            $id=$line['lineId']??null;
            if((!is_string($id)&&!is_int($id))||trim((string)$id)==='')return null;
            $amounts[trim((string)$id)]=$line['flowerTotalCents']??null;
        }
        $total=0;
        foreach($amounts as $amount){
            if(!is_int($amount)||$amount<0||$amount>PHP_INT_MAX-$total)return null;
            $total+=$amount;
        }
        return $total;
    }

    private static function miraklOrder(array $row): array
    {
        $items=[];$states=[];
        foreach(self::rows($row['order_lines']??null) as $item){
            $line=self::line($item['order_line_id']??null,$item['offer_sku']??'',$item['product_title']??'',$item['quantity']??null);
            $items[]=$line;
            if(is_string($item['order_line_state']??null))$states[$line['lineId']]=strtoupper($item['order_line_state']);
        }
        $state=strtoupper((string)($row['order_state']??'MIXED'));
        $order=self::order($row['order_id']??null,$row['created_date']??null,$state,$items,self::money($row['total_price']??null,$row['currency_iso_code']??null))
            +['directLineStates'=>$states];
        // Keep operational quantities intact. Mirakl stores fully cancelled prices separately.
        try{
            foreach($row['order_lines'] as $line){
                if(!is_array($line['cancelations']??null)||!is_array($line['refunds']??null))return $order;
            }
            $sale=KoctasOrderMapper::map($row);
            if($sale['orders']!==1||$sale['grossCents']<=0||!isset($order['grossCents'])
                ||$sale['grossCents']-$sale['cancelCents']!==$order['grossCents'])return $order;
            foreach($sale['products'] as $i=>&$product){
                if($states[$items[$i]['lineId']]==='REFUNDED'&&!$product['returnCents'])return $order;
                $product['lineId']=$items[$i]['lineId'];
                unset($product['orderPricing'],$product['imageUrl']);
            }
            unset($product);
            $sale['createdAt']=$order['createdAt'];
            $order['miraklSale']=$sale;
        }catch(\Throwable $error){
            error_log('Mirakl financial lines unavailable');
        }
        return $order;
    }

    private static function line(mixed $id,mixed $sku,mixed $title,mixed $quantity): array
    {
        return ['lineId'=>self::identity($id),'sku'=>trim((string)$sku),'title'=>mb_substr(trim((string)$title),0,500),'quantity'=>self::number($quantity)];
    }

    private static function order(mixed $id,mixed $rawDate,string $state,array $items,?int $gross): array
    {
        $date=is_string($rawDate)?strtotime($rawDate):false;
        if($date===false||strlen($state)>48)throw new SyncFailure(422);
        $order=['externalId'=>self::identity($id),'createdAt'=>gmdate('c',$date),'state'=>$state,'orders'=>1,'products'=>$items,'refundsVerified'=>false];
        if($gross!==null)$order['grossCents']=$gross;
        return $order;
    }

    private static function money(mixed $value,mixed $currency): ?int
    {
        if($currency!=='TRY'||!is_numeric($value))return null;
        $amount=(float)$value;
        if(!is_finite($amount)||$amount<0||$amount>1000000000)throw new SyncFailure(422);
        return (int)round($amount*100);
    }

    private static function identity(mixed $value,int $max=180): string
    {
        if(!is_string($value)&&!is_int($value))throw new SyncFailure(422);
        $id=trim((string)$value);
        if($id===''||mb_strlen($id)>$max)throw new SyncFailure(422);
        return $id;
    }

    private static function number(mixed $value): int
    {
        $number=filter_var($value,FILTER_VALIDATE_INT);
        if($number===false||$number<0||$number>100000000)throw new SyncFailure(422);
        return $number;
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

/** Transport for marketplace reads, including providers' read-only POST operations. */
final class DirectMarketplaceReadClient
{
    public const PAGE_SIZE=50;
    public const AMAZON_LISTINGS_PAGE_SIZE=20;
    public const AMAZON_TURKEY='A33AVAJ2PDY3EV';
    private const AMAZON_EU='https://sellingpartnerapi-eu.amazon.com';
    private ?string $amazonToken=null;

    public function __construct(private ?\Closure $transport=null){}

    public function orders(string $provider,array $config,int $from,int $to,int $page,?string $cursor,int $deadline,bool $byCreation=false,bool $amazonDelivery=false): array
    {
        $this->amazonToken=null;
        $start=gmdate('Y-m-d\TH:i:s\Z',$from);
        $end=gmdate('Y-m-d\TH:i:s\Z',$to);
        $size=self::PAGE_SIZE;
        return match($provider){
            'shopify'=>$this->shopify($config,$deadline)->orders($cursor,$start,$end,$byCreation),
            'amazontr'=>$this->amazon('/orders/2026-01-01/orders',[
                'marketplaceIds'=>self::AMAZON_TURKEY,($byCreation?'createdAfter':'lastUpdatedAfter')=>$start,
                ($byCreation?'createdBefore':'lastUpdatedBefore')=>$end,
                'maxResultsPerPage'=>$size,'includedData'=>$amazonDelivery?'FULFILLMENT,PROCEEDS,RECIPIENT,PACKAGES':'FULFILLMENT,PROCEEDS',
                'paginationToken'=>$cursor,
            ],$config,$deadline),
            'ciceksepeti'=>$this->flowers('/Order/GetOrders',[],$config,$deadline,[
                'startDate'=>$start,'endDate'=>$end,'pageSize'=>$size,'page'=>$page,
            ]),
            'teknosa','mediamarkt'=>$this->mirakl('/api/orders',[
                ($byCreation?'start_date':'start_update_date')=>$start,
                ($byCreation?'end_date':'end_update_date')=>$end,'order_tax_mode'=>'TAX_INCLUDED',
                'max'=>$size,'offset'=>$size*$page,
            ],$config,$deadline,$provider),
            default=>throw new SyncFailure(422),
        };
    }

    public function catalog(string $provider,array $config,int $page,?string $cursor,int $deadline): array
    {
        $this->amazonToken=null;
        $size=self::PAGE_SIZE;
        return match($provider){
            'shopify'=>$this->shopify($config,$deadline)->catalog($cursor),
            'amazontr'=>$this->amazonCatalog($config,$cursor,$deadline),
            'ciceksepeti'=>$this->flowers('/Products',['Page'=>$page+1,'PageSize'=>$size,'SortMethod'=>7],$config,$deadline),
            'teknosa','mediamarkt'=>$this->mirakl('/api/offers',['max'=>$size,'offset'=>$size*$page],$config,$deadline,$provider),
            default=>throw new SyncFailure(422),
        };
    }

    public function service(string $provider,string $type,array $config,int $from,int $through,int $page,?string $cursor,int $deadline):array
    {
        return match($provider.':'.$type){
            'shopify:finance'=>$this->shopify($config,$deadline)->finance($cursor,gmdate('c',$from),gmdate('c',$through)),
            'shopify:requests'=>$this->shopify($config,$deadline)->requests($cursor,gmdate('c',$from),gmdate('c',$through)),
            'amazontr:finance'=>$this->amazon('/finances/2024-06-19/transactions',[
                'marketplaceId'=>self::AMAZON_TURKEY,'postedAfter'=>gmdate('Y-m-d\TH:i:s\Z',$from),
                'postedBefore'=>gmdate('Y-m-d\TH:i:s\Z',$through),'nextToken'=>$cursor,
            ],$config,$deadline),
            'teknosa:finance','mediamarkt:finance'=>$this->mirakl('/api/seller-billing-cycles',[
                'start_date'=>gmdate('Y-m-d\TH:i:s\Z',$from),'limit'=>100,'page_token'=>$cursor,
            ],$config,$deadline,$provider),
            'teknosa:orderQuestions','mediamarkt:questions'=>$this->mirakl('/api/inbox/threads',[
                'updated_since'=>gmdate('c',$from),'with_messages'=>'true','limit'=>self::PAGE_SIZE,'page_token'=>$cursor,
            ],$config,$deadline,$provider),
            'amazontr:requests'=>$this->amazon('/orders/2026-01-01/orders',[
                'marketplaceIds'=>self::AMAZON_TURKEY,'lastUpdatedAfter'=>gmdate('c',$from),
                'lastUpdatedBefore'=>gmdate('c',$through),'maxResultsPerPage'=>self::PAGE_SIZE,
                'includedData'=>'CANCELLATION','paginationToken'=>$cursor,
            ],$config,$deadline),
            'ciceksepeti:productQuestions'=>$this->flowers('/sellerquestions',[
                'CreateStartDate'=>self::flowerDay($from),'CreateEndDate'=>self::flowerDay($through),'Page'=>$page+1,
            ],$config,$deadline),
            'ciceksepeti:orderQuestions'=>$this->flowers('/chats',[
                'ChatType'=>1,'StartDate'=>gmdate('c',$from),'EndDate'=>gmdate('c',$through),'Page'=>$page+1,
            ],$config,$deadline),
            'ciceksepeti:requests'=>$this->flowers('/Order/getcanceledorders',[],$config,$deadline,[
                'cancellationStartDate'=>self::flowerDay($from),'cancellationEndDate'=>self::flowerDay($through),
                'pageSize'=>self::PAGE_SIZE,'page'=>$page,
            ]),
            'teknosa:requests','mediamarkt:requests'=>$this->mirakl('/api/returns',[
                'return_last_updated_from'=>gmdate('c',$from),'return_last_updated_to'=>gmdate('c',$through),
                'limit'=>self::PAGE_SIZE,'page_token'=>$cursor,
            ],$config,$deadline,$provider),
            default=>throw new SyncFailure(422),
        };
    }

    private static function flowerDay(int $timestamp):string
    {
        return (new \DateTimeImmutable('@'.$timestamp))
            ->setTimezone(new \DateTimeZone('Europe/Istanbul'))->format('Y-m-d');
    }

    /** An incomplete inventory response cannot establish absence of warehouse stock. */
    public function amazonWarehouseEmpty(array $config,int $deadline):bool
    {
        if($deadline<=time()+2)return false;
        try{
            $result=$this->amazon('/fba/inventory/v1/summaries',[
                'details'=>'true','granularityType'=>'Marketplace','granularityId'=>self::AMAZON_TURKEY,
                'marketplaceIds'=>self::AMAZON_TURKEY,
            ],$config,min($deadline,time()+6));
        }catch(SyncFailure){
            // An optional warehouse check must not interrupt the listing refresh.
            return false;
        }
        $rows=$result['payload']['inventorySummaries']??null;
        if(!is_array($rows)||!array_is_list($rows)||isset($result['pagination']['nextToken'])||!empty($result['errors']))return false;
        foreach($rows as $row){
            if(($row['totalQuantity']??null)!==0||!is_array($row['inventoryDetails']??null))return false;
            $details=$row['inventoryDetails'];
            if(($details['fulfillableQuantity']??null)!==0)return false;
            $positive=false;
            array_walk_recursive($details,static function($value,$key)use(&$positive){
                if(str_ends_with(strtolower((string)$key),'quantity')&&$value!==0)$positive=true;
            });
            if($positive)return false;
        }
        return true;
    }

    private function amazonCatalog(array $config,?string $cursor,int $deadline): array
    {
        $list=$this->amazon('/listings/2021-08-01/items/'.$this->amazonSeller($config),[
            'marketplaceIds'=>self::AMAZON_TURKEY,'includedData'=>'summaries,offers,fulfillmentAvailability',
            'pageSize'=>self::AMAZON_LISTINGS_PAGE_SIZE,'pageToken'=>$cursor,
        ],$config,$deadline);
        $fba=[];
        foreach($list['items']??[] as $index=>$item){
            $merchant=false;$amazon=false;
            foreach($item['fulfillmentAvailability']??[] as $channel){
                $code=$channel['fulfillmentChannelCode']??'';
                $merchant=$merchant||($code==='DEFAULT'&&isset($channel['quantity']));
                $amazon=$amazon||str_starts_with($code,'AMAZON');
            }
            foreach($item['summaries']??[] as $summary)$amazon=$amazon||!empty($summary['fnSku']);
            if(!$merchant&&$amazon&&is_string($item['sku']??null))$fba[$item['sku']]=$index;
        }
        if(!$fba)return $list;
        $next=null;$seen=[];
        do{
            $stock=$this->amazon('/fba/inventory/v1/summaries',[
                'details'=>'true','granularityType'=>'Marketplace','granularityId'=>self::AMAZON_TURKEY,
                'marketplaceIds'=>self::AMAZON_TURKEY,'sellerSkus'=>implode(',',array_keys($fba)),'nextToken'=>$next,
            ],$config,$deadline);
            $rows=$stock['payload']['inventorySummaries']??null;
            if(!is_array($rows)||!array_is_list($rows))throw new SyncFailure(422);
            foreach($rows as $row){
                $sku=$row['sellerSku']??null;
                if(is_string($sku)&&isset($fba[$sku]))$list['items'][$fba[$sku]]['fbaSellableQuantity']=$row['inventoryDetails']['fulfillableQuantity']??null;
            }
            $next=$stock['pagination']['nextToken']??null;
            if($next!==null){
                if(!is_string($next)||isset($seen[$next])||count($seen)>=10)throw new SyncFailure(422);
                $seen[$next]=true;
            }
        }while($next!==null);
        return $list;
    }

    public function shopify(array $config,int $deadline): ShopifyRead
    {
        return new ShopifyRead($config['locationId']??'', $this->shopifyGraphql($config,$deadline));
    }

    public function shopifyGraphql(array $config,int $deadline):\Closure
    {
        $config=DirectMarketplaceConnections::validate('shopify',$config);
        $origin='https://'.$config['shopDomain'];
        $token=$this->request($origin.'/admin/oauth/access_token',['Content-Type: application/x-www-form-urlencoded'],$deadline,
            http_build_query(['grant_type'=>'client_credentials','client_id'=>$config['clientId'],'client_secret'=>$config['clientSecret']]))['access_token']??null;
        if(!is_string($token)||!preg_match('/^[A-Za-z0-9_-]{1,8192}$/D',$token))throw new SyncFailure(401);
        return function(string $query,array $variables)use($origin,$token,$deadline):array{
            $result=$this->request($origin.'/admin/api/2026-10/graphql.json',['Content-Type: application/json','X-Shopify-Access-Token: '.$token],
                $deadline,json_encode(['query'=>$query,'variables'=>(object)$variables],JSON_THROW_ON_ERROR));
            if(!empty($result['errors'])||!is_array($result['data']??null)){
                $code=$result['errors'][0]['extensions']['code']??'';
                throw new SyncFailure(match($code){'THROTTLED'=>429,'ACCESS_DENIED'=>403,default=>502});
            }
            return $result['data'];
        };
    }

    private function amazonSeller(array $config): string
    {
        $id=$config['sellerId']??'';
        if(!is_string($id)||!preg_match('/^[A-Z0-9]{5,32}$/D',$id))throw new SyncFailure(422);
        return $id;
    }

    public function amazonPayoutGroups(array $config,int $from,int $through,?string $cursor,int $deadline):array
    {
        return $this->amazon('/finances/v0/financialEventGroups',$cursor!==null?['NextToken'=>$cursor]:[
            'FinancialEventGroupStartedAfter'=>gmdate('Y-m-d\TH:i:s\Z',$from),
            'FinancialEventGroupStartedBefore'=>gmdate('Y-m-d\TH:i:s\Z',$through),'MaxResultsPerPage'=>100,
        ],$config,$deadline);
    }

    public function amazonPayoutTransactions(array $config,string $group,?string $cursor,int $deadline):array
    {
        return $this->amazon('/finances/2024-06-19/transactions',[
            'relatedIdentifierName'=>'FINANCIAL_EVENT_GROUP_ID','relatedIdentifierValue'=>$group,'nextToken'=>$cursor,
        ],$config,$deadline);
    }

    public function amazonReturnReport(array $config,int $from,int $through,?string $id,int $deadline,string $type=AmazonReturnReport::TYPE): array
    {
        $path='/reports/2021-06-30/reports';
        if($id!==null)return $this->amazon($path.'/'.rawurlencode($id),[],$config,$deadline);
        return $this->amazon($path,[],$config,$deadline,[
            'reportType'=>$type,'marketplaceIds'=>[self::AMAZON_TURKEY],
            'dataStartTime'=>gmdate('c',$from),'dataEndTime'=>gmdate('c',$through),
        ]);
    }

    public function amazonReturnDocument(array $config,string $id,int $deadline): array
    {
        return $this->amazon('/reports/2021-06-30/documents/'.rawurlencode($id),[],$config,$deadline);
    }

    /** Read only missing operational data, never replace the financial order from the list. */
    public function amazonDeliveryDetail(array $config,string $ref,int $deadline): ?array
    {
        if(!preg_match('/^\d{3}-\d{7}-\d{7}$/D',$ref))return null;
        $result=$this->amazon('/orders/2026-01-01/orders/'.$ref,['includedData'=>'FULFILLMENT,RECIPIENT,PACKAGES'],$config,$deadline);
        $order=$result['order']??null;
        if(!is_array($order)||($order['orderId']??null)!==$ref)return null;
        $source=AmazonOrderDelivery::evidence($order);
        if(!$source)return null;
        $source['reportLines']=[];
        $source['orderedAt']=$order['createdTime']??'';
        foreach($order['orderItems']??[] as $item){
            $source['reportLines'][]=[$item['orderItemId']??'',$item['product']['sellerSku']??'',$item['quantityOrdered']??0];
        }
        return $source;
    }

    public function shippingReport(array $config,int $deadline,int $from,?string $id):array
    {
        $path='/reports/2021-06-30/reports';
        if($id!==null)return $this->amazon($path.'/'.rawurlencode($id),[],$config,$deadline);
        return $this->amazon($path,[],$config,$deadline,[
            'reportType'=>AmazonShippingReport::TYPE,'marketplaceIds'=>[self::AMAZON_TURKEY],
            'dataStartTime'=>gmdate('c',$from),'dataEndTime'=>gmdate('c',time()-60),
        ]);
    }

    public function shippingDocument(array $config,string $id,int $deadline):array
    {
        if(!preg_match('/^[a-zA-Z0-9._:-]{1,250}$/D',$id))throw new SyncFailure(502);
        $path='/reports/2021-06-30/documents/'.rawurlencode($id);
        $response=$this->amazon('/tokens/2021-03-01/restrictedDataToken',[],$config,$deadline,
            ['restrictedResources'=>[['method'=>'GET','path'=>$path]]],200);
        $token=$response['restrictedDataToken']??null;
        if(!is_string($token)||!preg_match('/^[!-~]{1,8192}$/D',$token))throw new SyncFailure(403);
        return $this->request(self::AMAZON_EU.$path,['x-amz-access-token: '.$token,
            'x-amz-date: '.gmdate('Ymd\THis\Z'),'User-Agent: OmnigoGlobal/1.0 (Language=PHP)'],$deadline);
    }

    private function amazon(string $path,array $query,array $config,int $deadline,?array $body=null,int $postStatus=202): array
    {
        $access=$this->amazonToken??$this->request('https://api.amazon.com/auth/o2/token',[
            'Content-Type: application/x-www-form-urlencoded',
        ],$deadline,http_build_query([
            'grant_type'=>'refresh_token','client_id'=>$config['clientId'],'client_secret'=>$config['clientSecret'],
            'refresh_token'=>$config['refreshToken'],
        ]))['access_token']??null;
        if(!is_string($access)||!preg_match('/^[\x21-\x7e]{1,8192}$/D',$access))throw new SyncFailure(502);
        $this->amazonToken=$access;
        $headers=['x-amz-access-token: '.$access,'x-amz-date: '.gmdate('Ymd\THis\Z'),'User-Agent: OmnigoGlobal/1.0 (Language=PHP)'];
        if($body!==null)$headers[]='Content-Type: application/json';
        return $this->request(self::AMAZON_EU.$path.($query?'?'.http_build_query($query,'','&',PHP_QUERY_RFC3986):''),
            $headers,$deadline,$body===null?null:json_encode($body,JSON_THROW_ON_ERROR),$body===null?200:$postStatus);
    }

    private function flowers(string $path,array $query,array $config,int $deadline,?array $json=null): array
    {
        $host=match($config['environment']??null){
            'sandbox'=>'sandbox-apis.ciceksepeti.com',
            'production'=>'apis.ciceksepeti.com',
            default=>throw new SyncFailure(422),
        };
        $headers=['x-api-key: '.$config['apiKey'],'User-Agent: '.$config['sellerId']];
        if($json!==null)$headers[]='Content-Type: application/json';
        return $this->request('https://'.$host.'/api/v1'.$path.($query?'?'.http_build_query($query):''),
            $headers,$deadline,$json===null?null:json_encode($json,JSON_THROW_ON_ERROR));
    }

    private function mirakl(string $path,array $query,array $config,int $deadline,string $provider='mediamarkt'): array
    {
        $config=DirectMarketplaceConnections::validate($provider,$config);
        $host=$provider==='teknosa'?'https://teknosatr-prod.mirakl.net':$config['apiHost'];
        $query['shop_id']=$config['shopId'];
        return $this->request($host.$path.'?'.http_build_query($query,'','&',PHP_QUERY_RFC3986),
            ['Authorization: '.$config['apiKey']],$deadline);
    }

    private function request(string $url,array $headers,int $deadline,?string $payload=null,int $expectedStatus=200): array
    {
        $seconds=$deadline-time();
        if($seconds<1)throw new SyncFailure(408);
        $headers[]='Accept: application/json';
        if($this->transport)return ($this->transport)($url,$headers,$deadline,$payload);
        if(!function_exists('curl_init')||!($handle=curl_init($url)))throw new SyncFailure(503);
        $body='';$retry=0;
        $options=[
            CURLOPT_HTTPHEADER=>$headers,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>min(15,$seconds),
            CURLOPT_HEADERFUNCTION=>static function($handle,string $line)use(&$retry): int{
                if(str_starts_with(strtolower($line),'retry-after:')){
                    $value=trim(substr($line,12));
                    $retry=ctype_digit($value)?(int)$value:max(0,(strtotime($value)?:0)-time());
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk)use(&$body): int{
                if(strlen($body)+strlen($chunk)>8388608)return 0;
                $body.=$chunk;
                return strlen($chunk);
            },
        ];
        if($payload!==null){$options[CURLOPT_POST]=true;$options[CURLOPT_POSTFIELDS]=$payload;}
        curl_setopt_array($handle,$options);
        try{
            $ok=curl_exec($handle);$status=(int)curl_getinfo($handle,CURLINFO_RESPONSE_CODE);
        }finally{curl_close($handle);}
        if($status===400&&str_starts_with($url,'https://api.amazon.com/'))throw new SyncFailure(401);
        if(($limited=CiceksepetiRateLimit::retryAfter($url,$status,$body))!==null)throw new SyncFailure(429,max($retry,$limited));
        if($status!==$expectedStatus)throw new SyncFailure($status?:503,$retry);
        if(!$ok)throw new SyncFailure(502);
        try{$data=json_decode($body,true,64,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);}
        catch(\JsonException){throw new SyncFailure(502);}
        if(!is_array($data))throw new SyncFailure(502);
        return $data;
    }
}

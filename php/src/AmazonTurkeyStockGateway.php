<?php
declare(strict_types=1);
namespace Omnigo;

/** Update only a verified Amazon Türkiye offer fulfilled by its seller. */
final class AmazonTurkeyStockGateway implements MarketplaceStockGateway
{
    private const MARKET=DirectMarketplaceReadClient::AMAZON_TURKEY;
    private StockGatewayHttp $http;

    public function __construct(?\Closure $transport=null,?\Closure $gate=null)
    {
        $this->http=new StockGatewayHttp($transport,$gate);
    }

    public static function sellerStock(array $row):?int
    {
        $channels=$row['fulfillmentAvailability']??[];
        if(!is_array($channels)||!array_is_list($channels)||count($channels)!==1
            ||($channels[0]['fulfillmentChannelCode']??null)!=='DEFAULT')return null;
        try{return StockGatewayReceipt::quantity($channels[0]['quantity']??null);}
        catch(\DomainException){return null;}
    }

    private static function configuredStock(array $row):?int
    {
        $channels=$row['attributes']['fulfillment_availability']??[];
        if(!is_array($channels)||!array_is_list($channels)||count($channels)!==1
            ||($channels[0]['fulfillment_channel_code']??null)!=='DEFAULT')return null;
        try{return StockGatewayReceipt::quantity($channels[0]['quantity']??null);}
        catch(\DomainException){return null;}
    }

    public static function retailPrice(array $row):?int
    {
        $offers=array_values(array_filter($row['offers']??[],static fn($offer)=>
            ($offer['marketplaceId']??null)===self::MARKET&&($offer['offerType']??null)==='B2C'));
        if(count($offers)!==1||($offers[0]['price']['currency']??null)!=='TRY')return null;
        $value=$offers[0]['price']['amount']??null;
        if(!is_numeric($value)||$value<=0||$value>1000000000)return null;
        return (int)round((float)$value*100);
    }

    public function read(array $configuration,string $sku,int $deadline):array
    {
        return $this->readOffer($configuration,$sku,$deadline,false);
    }

    public function readSale(array $configuration,string $sku,int $deadline):array
    {
        return $this->readOffer($configuration,$sku,$deadline,true);
    }

    private function readOffer(array $configuration,string $sku,int $deadline,bool $sale):array
    {
        $seller=$this->seller($configuration);$sku=StockGatewayReceipt::code($sku);
        $url=$this->url($seller,$sku).'&includedData=summaries,attributes,offers,fulfillmentAvailability';
        $row=$this->http->request('GET',$url,$this->headers($configuration,$deadline),null,$deadline);
        if($sale&&(!is_array($row['summaries']??null)||!is_array($row['offers']??[])))
            throw new \DomainException('Amazon Türkiye satış durumu veya teklif bilgisi doğrulanamadı.');
        $summaries=array_values(array_filter($row['summaries']??[],static fn($entry)=>($entry['marketplaceId']??null)===self::MARKET));
        $status=$summaries[0]['status']??null;
        if($sale&&(!is_array($status)||!array_is_list($status)||array_filter($status,'is_string')!==$status))
            throw new \DomainException('Amazon Türkiye satış durumu doğrulanamadı.');
        $configuredQuantity=self::configuredStock($row);
        $active=in_array('BUYABLE',$status??[],true);
        // Amazon may omit the live offer while it is closed. Never infer a live, buyable offer from saved attributes.
        $useConfiguredStock=$sale&&!$active&&($row['fulfillmentAvailability']??[])===[];
        $quantity=self::sellerStock($row)??($useConfiguredStock?$configuredQuantity:null);
        if(($row['sku']??null)!==$sku||count($summaries)!==1||$quantity===null||!empty($summaries[0]['fnSku']))
            throw new \DomainException('Amazon Türkiye satıcının gönderdiği ilan doğrulanamadı.');
        $type=$summaries[0]['productType']??null;
        $priceAttribute=$sale?null:$this->priceAttribute($row);
        $configuredPrice=$priceAttribute['our_price'][0]['schedule'][0]['value_with_tax']??null;
        $saleTerms=$sale?$this->saleTerms($row)+['asin'=>$summaries[0]['asin']??null]:[];
        $useConfiguredPrice=$sale&&!$active&&($row['offers']??[])===[];
        return ['merchantSku'=>$sku,'sellerId'=>$seller,'remoteIds'=>[$sku],'quantity'=>$quantity,
            'configuredQuantity'=>$configuredQuantity,
            'saleActive'=>$active,'salePriceCents'=>self::retailPrice($row)??($useConfiguredPrice?($saleTerms['configuredPriceCents']??null):null),
            'productType'=>$type,'configuredPriceCents'=>$configuredPrice===null?null:(int)round((float)$configuredPrice*100),
            'priceAttribute'=>$priceAttribute,'mfn'=>true,...$saleTerms];
    }

    private function saleTerms(array $row):array
    {
        $offers=$row['attributes']['purchasable_offer']??null;
        if(!is_array($offers)||!array_is_list($offers)||count($offers)!==1)return [];
        $offer=$offers[0];
        if(!is_array($offer)||($offer['marketplace_id']??null)!==self::MARKET||($offer['currency']??null)!=='TRY'||($offer['audience']??null)!=='ALL'
            ||array_diff_key($offer,array_flip(['marketplace_id','currency','audience','our_price','start_at','end_at'])))
            return [];
        $prices=$offer['our_price']??null;
        $schedule=$prices[0]['schedule']??null;
        if(!is_array($prices)||array_keys($prices)!==[0]||!is_array($prices[0])||array_keys($prices[0])!==['schedule']
            ||!is_array($schedule)||array_keys($schedule)!==[0]||!is_array($schedule[0])||array_keys($schedule[0])!==['value_with_tax'])return [];
        foreach(['start_at','end_at'] as $field){
            if(!isset($offer[$field]))continue;
            $date=$offer[$field]['value']??null;
            if(!is_string($date)||!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$date,$parts)
                ||!checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1]))return [];
        }
        $start=$offer['start_at']['value']??null;
        if($start!==null&&$start>gmdate('Y-m-d'))return [];
        return ['saleTermsVerified'=>true,'offerStartDate'=>$start,'offerEndDate'=>$offer['end_at']['value']??null,
            'configuredPriceCents'=>MarketplacePrice::cents($schedule[0]['value_with_tax'])];
    }

    /** Only a single seller-fulfilled, fixed-price offer can be suspended and restored safely. */
    public static function saleSnapshot(array $listing):array
    {
        $type=$listing['productType']??null;
        $price=$listing['salePriceCents']??null;
        $quantity=$listing['quantity']??null;
        $asin=$listing['asin']??null;
        if(($listing['saleTermsVerified']??false)!==true||($listing['mfn']??null)!==true||!is_bool($listing['saleActive']??null)
            ||!is_string($type)||!preg_match('/^[A-Z0-9_]{1,128}$/D',$type)||!is_string($asin)||!preg_match('/^[A-Z0-9]{10}$/D',$asin))
            throw new \DomainException('Amazon Türkiye ilanı veya tek sabit fiyat planı doğrulanamadı.');
        if(!is_int($quantity)||$quantity<1||$quantity!==($listing['configuredQuantity']??null)
            ||!is_int($price)||$price<1||$price!==($listing['configuredPriceCents']??null))
            throw new \DomainException('Amazon Türkiye stok veya fiyat bilgisi eksik ya da tutarsız. Güncel ilanı kontrol edin.');
        return ['seller'=>$listing['sellerId'],'sku'=>$listing['merchantSku'],'asin'=>$asin,'type'=>$type,
            'start'=>$listing['offerStartDate']??null,'quantity'=>$quantity,'price'=>$price];
    }

    public static function closeDate():string
    {
        return gmdate('Y-m-d',time()-172800);
    }

    public function switchSale(array $configuration,array $listing,bool $active,int $deadline,?array $closure=null,?string $closeDate=null):string
    {
        $snapshot=self::saleSnapshot($listing);
        $end=$listing['offerEndDate']??null;
        if($active){
            if($listing['saleActive']||!is_string($end)||$end>=gmdate('Y-m-d')||$end!==($closure['amazonEndDate']??null)
                ||($closure['amazonBefore']??null)!==$snapshot||($closure['active']??null)!==false||!is_string($closure['receipt']??null))
                throw new \DomainException('Bu Amazon ilanı için Omnigo üzerinden doğrulanan aynı koşullarda bir kapanış bulunamadı.');
            [,,$tag]=StockGatewayReceipt::split($closure['receipt']);
            if(!hash_equals(StockGatewayReceipt::tag($snapshot['seller'],$snapshot['sku']),$tag))
                throw new \DomainException('Amazon Türkiye kapanış belgesi bu ilana ait değil.');
        }else{
            $closeDate??=self::closeDate();
            if(!$listing['saleActive']||$end!==null||$closeDate!==self::closeDate())
                throw new \DomainException('Amazon Türkiye ilanının satış tarihi bu işlem için uygun değil.');
        }
        $offer=['marketplace_id'=>self::MARKET,'currency'=>'TRY','audience'=>'ALL',
            'end_at'=>$active?null:['value'=>$closeDate]];
        return $this->patch($configuration,$listing,$snapshot['type'],'merge','purchasable_offer',[$offer],0,$deadline,false);
    }

    public function submit(array $configuration,array $listing,int $quantity,int $deadline):string
    {
        return $this->patch($configuration,$listing,'PRODUCT','merge','fulfillment_availability',
            [['fulfillment_channel_code'=>'DEFAULT','quantity'=>StockGatewayReceipt::quantity($quantity)]],$quantity,$deadline);
    }

    /** Read the authenticated seller's own new-condition consumer offer. */
    public function publishedPrice(array $configuration,string $sku,int $deadline):?int
    {
        $seller=$this->seller($configuration);
        $sku=StockGatewayReceipt::code($sku);
        if($sku==='.'||$sku==='..')throw new \DomainException('Amazon stok kodu geçersiz.');
        $url='https://sellingpartnerapi-eu.amazon.com/products/pricing/v0/listings/'.rawurlencode($sku)
            .'/offers?MarketplaceId='.self::MARKET.'&ItemCondition=New&CustomerType=Consumer';
        $row=$this->http->request('GET',$url,$this->headers($configuration,$deadline),null,$deadline);
        $own=array_values(array_filter($row['payload']['Offers']??[],static fn($offer)=>($offer['SellerId']??null)===$seller));
        if(count($own)!==1||($own[0]['ListingPrice']['CurrencyCode']??null)!=='TRY')return null;
        $price=$own[0]['ListingPrice']['Amount']??null;
        return is_numeric($price)&&$price>0&&$price<=1000000000?(int)round((float)$price*100):null;
    }

    public function submitPrice(array $configuration,array $listing,int $price,int $deadline):string
    {
        $offer=$listing['priceAttribute']??null;$type=$listing['productType']??null;
        if($price<1||$price>100000000000||!is_array($offer)||!is_string($type)||!preg_match('/^[A-Z0-9_]{1,128}$/D',$type))
            throw new \DomainException('Amazon Türkiye fiyatı veya fiyat planı doğrulanamadı.');
        $offer['our_price'][0]['schedule'][0]['value_with_tax']=$price/100;
        return $this->patch($configuration,$listing,$type,'replace','purchasable_offer',[$offer],0,$deadline);
    }

    public function status(array $configuration,string $receipt,int $deadline):string
    {
        // A PATCH receipt indicates acceptance. The worker reads the offer back before declaring success.
        StockGatewayReceipt::split($receipt);
        return 'done';
    }

    private function priceAttribute(array $row):?array
    {
        $offers=$row['attributes']['purchasable_offer']??[];
        if(!is_array($offers)||!array_is_list($offers)||count($offers)!==1||!is_array($offers[0]))return null;
        $offer=$offers[0];
        if(($offer['marketplace_id']??null)!==self::MARKET||($offer['currency']??null)!=='TRY'
            ||($offer['audience']??'ALL')!=='ALL')return null;
        $prices=$offer['our_price']??[];
        $schedule=$prices[0]['schedule']??[];
        if(!is_array($prices)||array_keys($prices)!==[0]||!is_array($prices[0])||array_keys($prices[0])!==['schedule']
            ||!is_array($schedule)||array_keys($schedule)!==[0]||!is_array($schedule[0])||array_keys($schedule[0])!==['value_with_tax']
            ||!MarketplacePrice::cents($schedule[0]['value_with_tax']))return null;
        // Amazon also represents an open-ended offer as an explicit empty end date.
        if(($offer['end_at']??null)===['value'=>null])unset($offer['end_at']);
        if(array_diff_key($offer,array_flip(['marketplace_id','currency','audience','our_price','start_at'])))return null;
        if(array_key_exists('start_at',$offer)){
            $start=$offer['start_at'];
            if(!is_array($start)||array_keys($start)!==['value']||!is_string($start['value'])
                ||!preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:T\d{2}:\d{2}:\d{2}(?:\.\d+)?Z)?$/D',$start['value'],$date)
                ||!checkdate((int)$date[2],(int)$date[3],(int)$date[1])
                ||($at=strtotime($start['value']))===false||$at>time())return null;
        }
        return $offer+['audience'=>'ALL'];
    }

    private function patch(array $configuration,array $listing,string $type,string $op,string $attribute,array $values,int $quantity,int $deadline,bool $requireActive=true):string
    {
        $seller=$this->seller($configuration);$sku=StockGatewayReceipt::code($listing['merchantSku']??null);
        if(($listing['sellerId']??null)!==$seller||($listing['remoteIds']??null)!==[$sku]
            ||($requireActive&&($listing['saleActive']??null)!==true)||($listing['mfn']??null)!==true)
            throw new \DomainException('Amazon Türkiye satışa açık gönderim hedefi doğrulanamadı.');
        $result=$this->http->request('PATCH',$this->url($seller,$sku),$this->headers($configuration,$deadline),[
            'productType'=>$type,'patches'=>[['op'=>$op,'path'=>'/attributes/'.$attribute,'value'=>$values]],
        ],$deadline,true);
        if(($result['sku']??null)!==$sku||($result['status']??null)!=='ACCEPTED'){
            throw new MarketplaceStockFailure(uncertain:!in_array($result['status']??null,['INVALID','REJECTED'],true));
        }
        return StockGatewayReceipt::make((string)($result['submissionId']??''),$seller,$sku,$quantity);
    }

    private function seller(array $configuration):string
    {
        $seller=$configuration['sellerId']??null;
        if(!is_string($seller)||!preg_match('/^[A-Z0-9]{5,32}$/D',$seller))throw new \DomainException('Amazon satıcı kimliği doğrulanamadı.');
        return $seller;
    }

    private function url(string $seller,string $sku):string
    {
        if($sku==='.'||$sku==='..')throw new \DomainException('Amazon stok kodu geçersiz.');
        return 'https://sellingpartnerapi-eu.amazon.com/listings/2021-08-01/items/'.$seller.'/'.rawurlencode($sku)
            .'?marketplaceIds='.self::MARKET;
    }

    private function headers(array $configuration,int $deadline):array
    {
        $config=DirectMarketplaceConnections::validate('amazontr',$configuration);
        $access=$this->http->amazonAccessToken([
            'grant_type'=>'refresh_token','client_id'=>$config['clientId'],'client_secret'=>$config['clientSecret'],
            'refresh_token'=>$config['refreshToken'],
        ],$deadline)['access_token']??null;
        if(!is_string($access)||!preg_match('/^[\x21-\x7e]{1,8192}$/D',$access))throw new MarketplaceStockFailure();
        return ['x-amz-access-token: '.$access,'x-amz-date: '.gmdate('Ymd\THis\Z'),'User-Agent: OmnigoGlobal/1.0 (Language=PHP)'];
    }
}

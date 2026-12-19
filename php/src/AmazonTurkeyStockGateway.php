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
        $summaries=array_values(array_filter($row['summaries']??[],static fn($entry)=>($entry['marketplaceId']??null)===self::MARKET));
        $configuredQuantity=self::configuredStock($row);
        $useConfiguredStock=$sale&&($row['fulfillmentAvailability']??[])===[];
        $quantity=self::sellerStock($row)??($useConfiguredStock?$configuredQuantity:null);
        if(($row['sku']??null)!==$sku||count($summaries)!==1||$quantity===null||!empty($summaries[0]['fnSku']))
            throw new \DomainException('Amazon Türkiye satıcının gönderdiği ilan doğrulanamadı.');
        $active=in_array('BUYABLE',$summaries[0]['status']??[],true);
        $type=$summaries[0]['productType']??null;
        $priceAttribute=$this->priceAttribute($row);
        $configuredPrice=$priceAttribute['our_price'][0]['schedule'][0]['value_with_tax']??null;
        $saleTerms=$sale?$this->saleTerms($row):[];
        return ['merchantSku'=>$sku,'sellerId'=>$seller,'remoteIds'=>[$sku],'quantity'=>$quantity,
            'configuredQuantity'=>$configuredQuantity,
            'saleActive'=>$active,'salePriceCents'=>self::retailPrice($row)??($sale?($saleTerms['configuredPriceCents']??null):null),
            'productType'=>$type,'configuredPriceCents'=>$configuredPrice===null?null:(int)round((float)$configuredPrice*100),
            'priceAttribute'=>$priceAttribute,'mfn'=>true,...$saleTerms];
    }

    private function saleTerms(array $row):array
    {
        $offers=$row['attributes']['purchasable_offer']??null;
        if(!is_array($offers)||!array_is_list($offers)||count($offers)!==1)return [];
        $offer=$offers[0];
        if(($offer['marketplace_id']??null)!==self::MARKET||($offer['currency']??null)!=='TRY'||($offer['audience']??null)!=='ALL')
            return [];
        $price=$offer['our_price'][0]['schedule'][0]['value_with_tax']??null;
        $end=$offer['end_at']??null;
        $endDate=$end['value']??null;
        if($end!==null&&(!is_string($endDate)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$endDate)))return [];
        return ['saleTermsVerified'=>true,'offerEndDate'=>$endDate,'configuredPriceCents'=>MarketplacePrice::cents($price)];
    }

    public function switchSale(array $configuration,array $listing,bool $active,int $deadline):string
    {
        $type=$listing['productType']??null;
        $end=$listing['offerEndDate']??null;
        $today=gmdate('Y-m-d');
        if(($listing['saleTermsVerified']??false)!==true||!is_string($type)||!preg_match('/^[A-Z0-9_]{1,128}$/D',$type)
            ||($active?($end===null||$end>=$today):($end!==null||($listing['saleActive']??null)!==true)))
            throw new \DomainException('Amazon Türkiye ilanının satış tarihi bu işlem için uygun değil.');
        $offer=['marketplace_id'=>self::MARKET,'currency'=>'TRY','audience'=>'ALL',
            'end_at'=>$active?null:['value'=>gmdate('Y-m-d',time()-172800)]];
        return $this->patch($configuration,$listing,$type,'merge','purchasable_offer',[$offer],0,$deadline,false);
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
        if(count($prices)!==1||count($schedule)!==1||!is_numeric($schedule[0]['value_with_tax']??null)
            ||array_diff_key($schedule[0],['value_with_tax'=>true]))return null;
        if(array_diff_key($offer,array_flip(['marketplace_id','currency','audience','our_price','start_at'])))return null;
        return ['marketplace_id'=>self::MARKET,'currency'=>'TRY','audience'=>'ALL','our_price'=>$prices];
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

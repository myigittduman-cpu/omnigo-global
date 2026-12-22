<?php
declare(strict_types=1);
namespace Omnigo;

final class MediaMarktStockGateway implements MarketplaceStockGateway,MarketplaceAsyncPriceGateway
{
    private StockGatewayHttp $http;

    public function __construct(?\Closure $transport=null,?\Closure $gate=null,private readonly string $provider='mediamarkt')
    {
        if(!in_array($provider,['mediamarkt','teknosa'],true))throw new \InvalidArgumentException();
        $this->http=new StockGatewayHttp($transport,$gate);
    }

    private function configuration(array $fields):array
    {
        $config=DirectMarketplaceConnections::validate($this->provider,$fields);
        if($this->provider==='teknosa')$config['apiHost']='https://teknosatr-prod.mirakl.net';
        return $config;
    }

    public function read(array $configuration,string $sku,int $deadline,?string $remoteId=null):array
    {
        $sku=StockGatewayReceipt::code($sku);
        $remote=StockGatewayReceipt::seller($remoteId);
        $config=$this->configuration($configuration);
        $row=$this->http->request('GET',$this->url($config,'/api/offers/'.$remote),$this->headers($config),null,$deadline);
        if(($row['shop_sku']??null)!==$sku||(string)($row['offer_id']??'')!==$remote
            ||(string)($row['shop_id']??$config['shopId'])!==$config['shopId'])
            throw new \DomainException('Satıcı teklifi stok kodu ve teklif kimliğiyle doğrulanamadı.');
        return ['merchantSku'=>$sku,'remoteIds'=>[$remote],'sellerId'=>$config['shopId'],
            'quantity'=>StockGatewayReceipt::quantity($row['quantity']??null),'saleActive'=>($row['active']??null)===true,
            'salePriceCents'=>InventoryCatalogOfferPrice::extract('mediamarkt',$row),
            'globalStock'=>($row['warehouses']??[])===[],
            'simplePricing'=>self::simplePricing($row)];
    }

    private static function simplePricing(array $row):bool
    {
        $prices=$row['all_prices']??null;
        if(!is_array($prices)||!array_is_list($prices)||count($prices)!==1||!is_array($prices[0]))return false;
        $amount=InventoryCatalogOfferPrice::extract('mediamarkt',$row);
        if(!$amount||MarketplacePrice::cents($row['price']??null)!==$amount||!empty($row['retail_prices'])||($row['discount_price']??null)!==null)return false;
        $price=$prices[0];
        $tiers=$price['volume_prices']??[];
        unset($price['volume_prices']);
        if(!self::flatAmount($price,$amount)||!is_array($tiers))return false;
        if(!$tiers)return true;
        // Mirakl may repeat the base price as a single one-unit tier.
        if(!array_is_list($tiers)||count($tiers)!==1||!is_array($tiers[0])||($tiers[0]['quantity_threshold']??null)!==1)return false;
        $tier=$tiers[0];
        unset($tier['quantity_threshold']);
        return self::flatAmount($tier,$amount);
    }

    private static function flatAmount(array $price,int $amount):bool
    {
        if(MarketplacePrice::cents($price['unit_origin_price']??null)!==$amount
            ||(isset($price['price'])&&MarketplacePrice::cents($price['price'])!==$amount))return false;
        unset($price['price'],$price['unit_origin_price']);
        // A price import replaces the schedule. Reject discounts and unknown nonempty fields.
        foreach($price as $value)if($value!==null&&$value!==[]&&$value!=='')return false;
        return true;
    }

    public function submit(array $configuration,array $listing,int $quantity,int $deadline):string
    {
        StockGatewayReceipt::quantity($quantity);
        if(($listing['globalStock']??null)!==true)throw new \DomainException('Depo bazlı stok bu işlemden güncellenemez.');
        return $this->upload($configuration,$listing,'stock',
            ['offer-sku','quantity','warehouse-code','update-delete'],[(string)$quantity,'','update'],$quantity,$deadline);
    }

    public function submitPrice(array $configuration,array $listing,int $price,int $deadline):string
    {
        if($price<1||$price>100000000000||($listing['simplePricing']??null)!==true)
            throw new \DomainException('Teklif fiyatı veya geçerli fiyat planı doğrulanamadı.');
        $amount=intdiv($price,100).'.'.str_pad((string)($price%100),2,'0',STR_PAD_LEFT);
        return $this->upload($configuration,$listing,'pricing',
            ['offer-sku','price','discount-price','discount-start-date','discount-end-date'],[$amount,'','',''],0,$deadline);
    }

    private function upload(array $configuration,array $listing,string $type,array $headers,array $values,int $quantity,int $deadline):string
    {
        $config=$this->configuration($configuration);
        $sku=StockGatewayReceipt::code($listing['merchantSku']??null);
        if(($listing['sellerId']??null)!==$config['shopId']||($listing['saleActive']??null)!==true||count($listing['remoteIds']??[])!==1)
            throw new \DomainException('Gönderim hedefi satışa açık olarak doğrulanamadı.');
        $stream=fopen('php://temp','w+');
        try{
            fputcsv($stream,$headers,';','"','');
            fputcsv($stream,[$sku,...$values],';','"','');
            rewind($stream);
            $payload=stream_get_contents($stream);
        }finally{fclose($stream);}
        $reply=$this->http->csv($this->url($config,"/api/offers/$type/imports"),$this->headers($config),$payload,$deadline);
        return StockGatewayReceipt::make((string)($reply['import_id']??''),$config['shopId'],$sku,$quantity);
    }

    public function status(array $configuration,string $receipt,int $deadline):string
    {
        [$import]=StockGatewayReceipt::split($receipt);
        $config=$this->configuration($configuration);
        $row=$this->http->request('GET',$this->url($config,'/api/offers/stock/imports/'.rawurlencode($import).'/status'),
            $this->headers($config),null,$deadline);
        return $this->importStatus($row,$import,$config['shopId'],true);
    }

    public function priceStatus(array $configuration,string $receipt,int $price,int $deadline):string
    {
        [$import]=StockGatewayReceipt::split($receipt);
        $config=$this->configuration($configuration);
        $result=$this->http->request('GET',$this->url($config,'/api/offers/pricing/imports',['import_id'=>$import]),
            $this->headers($config),null,$deadline);
        $rows=$result['data']??null;
        if(!is_array($rows)||!array_is_list($rows)||count($rows)!==1)throw new MarketplaceStockFailure();
        return $this->importStatus($rows[0],$import,$config['shopId']);
    }

    private function importStatus(array $row,string $id,string $shop,bool $stock=false):string
    {
        $observedShop=$row['shop_id']??($stock?null:$shop);
        if((string)($row['import_id']??'')!==$id||(string)$observedShop!==$shop)throw new MarketplaceStockFailure();
        $completed=($row['lines_in_error']??null)===0&&($row['lines_in_success']??null)===1;
        if(!$stock&&!array_key_exists('lines_in_success',$row)){
            // The price response may only report whether it produced an error file.
            // The worker still confirms the actual offer price before recording success.
            $completed=($row['has_error_report']??null)===false&&($row['lines_in_error']??0)===0;
        }
        return match($row['status']??null){
            'WAITING','RUNNING'=>'pending',
            'FAILED'=>'failed',
            'COMPLETE'=>$completed?'done':'failed',
            default=>throw new MarketplaceStockFailure(),
        };
    }

    private function url(array $configuration,string $path,array $query=[]):string
    {
        return $configuration['apiHost'].$path.'?'.http_build_query(['shop_id'=>$configuration['shopId']]+$query);
    }

    private function headers(array $configuration):array
    {
        return ['Authorization: '.$configuration['apiKey']];
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

final class CiceksepetiStockGateway implements MarketplaceStockGateway,MarketplaceAsyncPriceGateway
{
    private StockGatewayHttp $http;

    public function __construct(?\Closure $transport=null,?\Closure $gate=null)
    {
        $this->http=new StockGatewayHttp($transport,$gate);
    }

    public function read(array $configuration,string $sku,int $deadline,?string $remoteId=null):array
    {
        $sku=StockGatewayReceipt::code($sku);
        $remoteId=StockGatewayReceipt::code($remoteId);
        try{
            $data=$this->http->request('GET',$this->url($configuration,'?'.http_build_query([
                'StockCode'=>$sku,'Page'=>1,'PageSize'=>2,
            ],'','&',PHP_QUERY_RFC3986)),$this->headers($configuration),null,$deadline);
        }catch(MarketplaceStockFailure $error){
            if($error->httpStatus===429)throw new MarketplaceStockFailure(retryable:true,retryAfter:max(600,$error->retryAfter),httpStatus:429);
            throw $error;
        }
        $rows=DirectMarketplacePages::catalog('ciceksepeti',$data,0)['items'];
        if(count($rows)!==1||!in_array($data['totalCount']??null,[1,'1'],true)||$rows[0]['sku']!==$sku||$rows[0]['id']!==$remoteId)
            throw new \DomainException('Çiçeksepeti ilanı stok kodu ve ürün kimliğiyle doğrulanamadı.');
        $row=$rows[0];
        return ['merchantSku'=>$sku,'remoteIds'=>[$remoteId],'sellerId'=>StockGatewayReceipt::seller($configuration['sellerId']??null),
            'quantity'=>StockGatewayReceipt::quantity($row['quantity']),'saleActive'=>$row['saleActive'],
            'salePriceCents'=>$row['offerPriceCents']??null];
    }

    public function submit(array $configuration,array $listing,int $quantity,int $deadline):string
    {
        return $this->submitChange($configuration,$listing,['stockQuantity'=>StockGatewayReceipt::quantity($quantity)],$quantity,$deadline);
    }

    public function submitPrice(array $configuration,array $listing,int $price,int $deadline):string
    {
        if($price<1||$price>100000000000)throw new \DomainException('Çiçeksepeti satış fiyatı geçersiz.');
        return $this->submitChange($configuration,$listing,['salesPrice'=>$price/100],0,$deadline);
    }

    private function submitChange(array $configuration,array $listing,array $changes,int $quantity,int $deadline):string
    {
        $sku=StockGatewayReceipt::code($listing['merchantSku']??null);
        $seller=StockGatewayReceipt::seller($configuration['sellerId']??null);
        if(($listing['sellerId']??null)!==$seller||($listing['saleActive']??null)!==true||count($listing['remoteIds']??[])!==1)
            throw new \DomainException('Çiçeksepeti gönderim hedefi satışa açık olarak doğrulanamadı.');
        $reply=$this->http->request('PUT',$this->url($configuration,'/price-and-stock'),$this->headers($configuration),
            ['items'=>[['stockCode'=>$sku]+$changes]],$deadline,true);
        return StockGatewayReceipt::make(is_string($reply['batchId']??null)?$reply['batchId']:'',$seller,$sku,$quantity);
    }

    public function status(array $configuration,string $receipt,int $deadline):string
    {
        return $this->batchStatus($configuration,$receipt,$deadline);
    }

    public function priceStatus(array $configuration,string $receipt,int $price,int $deadline):string
    {
        return $this->batchStatus($configuration,$receipt,$deadline);
    }

    private function batchStatus(array $configuration,string $receipt,int $deadline):string
    {
        [$batch,,$tag]=StockGatewayReceipt::split($receipt);
        $reply=$this->http->request('GET',$this->url($configuration,'/batch-status/'.rawurlencode($batch)),
            $this->headers($configuration),null,$deadline);
        $items=$reply['items']??null;
        $item=is_array($items)&&array_is_list($items)&&count($items)===1?$items[0]:null;
        $sku=$item['data']['stockCode']??null;
        $seller=StockGatewayReceipt::seller($configuration['sellerId']??null);
        if(($reply['batchId']??null)!==$batch||($reply['itemCount']??null)!==1
            ||!is_string($sku)||!hash_equals($tag,StockGatewayReceipt::tag($seller,$sku)))
            throw new MarketplaceStockFailure();
        return match($item['status']??null){
            'Pending','Processing'=>'pending',
            'Success','Warning'=>'done',
            'Failed'=>'failed',
            default=>throw new MarketplaceStockFailure(),
        };
    }

    private function headers(array $configuration):array
    {
        $seller=StockGatewayReceipt::seller($configuration['sellerId']??null);
        $apiKey=$configuration['apiKey']??null;
        if(!is_string($apiKey)||!preg_match('/^[\x21-\x7e]{1,4096}$/D',$apiKey))
            throw new \DomainException('Çiçeksepeti API bağlantısı doğrulanamadı.');
        return ['x-api-key: '.$apiKey,'User-Agent: '.$seller];
    }

    private function url(array $configuration,string $path):string
    {
        $host=match($configuration['environment']??null){
            'production'=>'apis.ciceksepeti.com',
            'sandbox'=>'sandbox-apis.ciceksepeti.com',
            default=>throw new \DomainException('Çiçeksepeti API ortamı doğrulanamadı.'),
        };
        return 'https://'.$host.'/api/v1/Products'.$path;
    }
}

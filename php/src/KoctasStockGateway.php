<?php
declare(strict_types=1);
namespace Omnigo;

/** Dedicated stock/pricing imports leave shipping rules, descriptions and Entegra credentials intact. */
final class KoctasStockGateway implements MarketplaceStockGateway,MarketplaceAsyncPriceGateway
{
    private const BASE='https://koctas.mirakl.net/api';
    private StockGatewayHttp $http;
    public function __construct(?\Closure $transport=null,?\Closure $gate=null){$this->http=new StockGatewayHttp($transport,$gate);}
    public function read(array $configuration,string $sku,int $deadline,?string $remoteId=null):array
    {
        $sku=StockGatewayReceipt::code($sku);$id=StockGatewayReceipt::seller($remoteId);
        [$shop,$headers]=$this->connection($configuration);
        $account=$this->http->request('GET',self::BASE.'/account?shop_id='.$shop,$headers,null,$deadline);
        if((string)($account['shop_id']??'')!==$shop)throw new \DomainException('Koçtaş mağaza kimliği doğrulanamadı.');
        $offer=$this->http->request('GET',self::BASE.'/offers/'.$id.'?shop_id='.$shop,$headers,null,$deadline);
        if((string)($offer['offer_id']??'')!==$id||($offer['shop_sku']??null)!==$sku||($offer['currency_iso_code']??null)!=='TRY'||!is_bool($offer['active']??null))throw new \DomainException('Koçtaş ilanı, stok kodu veya TL fiyatı doğrulanamadı.');
        return ['merchantSku'=>$sku,'remoteIds'=>[$id],'sellerId'=>$shop,'saleActive'=>$offer['active'],'writeEligible'=>KoctasStockEligibility::canWrite($offer),
            'quantity'=>StockGatewayReceipt::quantity($offer['quantity']??null),
            'salePriceCents'=>MarketplacePrice::cents($offer['applicable_pricing']['price']??$offer['price']??null),'offer'=>$offer];
    }
    public function submit(array $configuration,array $listing,int $quantity,int $deadline):string
    {
        StockGatewayReceipt::quantity($quantity);
        if(!empty($listing['offer']['warehouses']))throw new \DomainException('Koçtaş çoklu depo adedi bu işlemde değiştirilmez.');
        $csv=KoctasOfferPricing::rows([['offer-sku','quantity','warehouse-code','update-delete'],[$listing['merchantSku'],$quantity,'','update']]);
        return $this->submitCsv($configuration,$listing,'stock',$csv,$quantity,$deadline);
    }
    public function submitPrice(array $configuration,array $listing,int $price,int $deadline):string
    {return $this->submitCsv($configuration,$listing,'pricing',KoctasOfferPricing::csv($listing,$price),0,$deadline);}
    private function submitCsv(array $configuration,array $listing,string $kind,string $csv,int $quantity,int $deadline):string
    {
        [$shop,$headers]=$this->connection($configuration);
        if(($listing['sellerId']??null)!==$shop||!KoctasStockEligibility::canWrite($listing['offer']??[])||count($listing['remoteIds']??[])!==1)throw new \DomainException('Koçtaş gönderim hedefi doğrulanamadı.');
        $reply=$this->http->csv(self::BASE.'/offers/'.$kind.'/imports?shop_id='.$shop,$headers,$csv,$deadline);
        if(!is_string($reply['import_id']??null)&&!is_int($reply['import_id']??null))throw new MarketplaceStockFailure(uncertain:true);
        return StockGatewayReceipt::make((string)$reply['import_id'],$shop,$listing['merchantSku'],$quantity);
    }
    public function status(array $configuration,string $receipt,int $deadline):string{return $this->result($configuration,$receipt,'stock',$deadline);}
    public function priceStatus(array $configuration,string $receipt,int $price,int $deadline):string{return $this->result($configuration,$receipt,'pricing',$deadline);}
    private function result(array $configuration,string $receipt,string $kind,int $deadline):string
    {
        [$id]=StockGatewayReceipt::split($receipt);[$shop,$headers]=$this->connection($configuration);
        $path=$kind==='stock'?'/offers/stock/imports/'.rawurlencode($id).'/status?shop_id='.$shop:'/offers/pricing/imports?'.http_build_query(['shop_id'=>$shop,'import_id'=>$id]);
        $reply=$this->http->request('GET',self::BASE.$path,$headers,null,$deadline);
        if($kind==='pricing'){
            $rows=$reply['data']??null;
            if(!is_array($rows)||count($rows)!==1)throw new MarketplaceStockFailure();
            $reply=$rows[0];
        }
        if((string)($reply['import_id']??'')!==$id||(string)($reply['shop_id']??'')!==$shop)throw new MarketplaceStockFailure();
        if(in_array($reply['status']??null,['WAITING','RUNNING'],true))return 'pending';
        if(($reply['status']??null)==='FAILED')return 'failed';
        if(($reply['status']??null)!=='COMPLETE'||!is_int($reply['lines_in_error']??null)||!is_int($reply['lines_in_success']??null))throw new MarketplaceStockFailure();
        return $reply['lines_in_error']===0&&$reply['lines_in_success']===1?'done':'failed';
    }
    private function connection(array $config):array
    {
        if(empty($config['enabled'])||!is_string($config['apiKey']??null)||!preg_match('/^[a-f0-9-]{36}$/iD',$config['apiKey']))throw new \DomainException('Koçtaş bağlantısı doğrulanamadı.');
        return [StockGatewayReceipt::seller($config['shopId']??null),['Authorization: '.$config['apiKey']]];
    }
}

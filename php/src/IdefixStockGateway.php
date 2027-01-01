<?php
declare(strict_types=1);
namespace Omnigo;

/** Live writes require recorded provider approval; Stage uses separate credentials and host. */
final class IdefixStockGateway implements MarketplaceStockGateway,MarketplaceAsyncPriceGateway
{
    private StockGatewayHttp $http;
    public function __construct(?\Closure $transport=null,?\Closure $gate=null){$this->http=new StockGatewayHttp($transport,$gate);}
    public function read(array $configuration,string $sku,int $deadline,?string $remoteId=null):array
    {
        [$row,$vendor,$barcode,$sku]=$this->inventoryRow($configuration,$sku,$deadline,$remoteId);
        if(isset($row['vendorId'])&&(string)$row['vendorId']!==$vendor)throw new \DomainException('İdefix satıcı kimliği uyuşmuyor.');
        if(!empty($configuration['_requireOpenListing'])){
            $flags=array_intersect_key($row,array_flip(['active','onSale','isOnSale','isActive','isSaleActive']));
            if(!$flags||array_filter($flags,static fn($value)=>$value!==true))throw new \DomainException('İdefix ilanının satışa açık olduğu doğrulanamadı.');
        }
        $price=MarketplacePrice::cents($row['price']??null);
        if(!$price)throw new \DomainException('İdefix satış fiyatı doğrulanamadı.');
        return ['merchantSku'=>$sku,'remoteIds'=>[$barcode],'sellerId'=>$vendor,'quantity'=>StockGatewayReceipt::quantity($row['inventoryQuantity']??null),
            'saleActive'=>true,'salePriceCents'=>$price];
    }
    public function inventoryQuantity(array $configuration,string $sku,int $deadline,string $barcode):int
    {
        [$row]=$this->inventoryRow($configuration,$sku,$deadline,$barcode);
        return StockGatewayReceipt::quantity($row['inventoryQuantity']??null);
    }
    /** Index a complete seller inventory by barcode, rejecting ambiguous or incomplete pages. */
    public function inventoryIndex(array $configuration,int $deadline):array
    {
        [$base,$vendor,$headers]=$this->connection($configuration);
        $index=[];$total=null;
        for($page=1;;$page++){
            $url=$base.'/catalog/'.$vendor.'/inventory/list?'.http_build_query(['page'=>$page,'limit'=>100]);
            $response=$this->http->request('GET',$url,$headers,null,$deadline);
            $items=$response['items']??null;
            $count=filter_var($response['totalCount']??null,FILTER_VALIDATE_INT);
            if(!is_array($items)||!array_is_list($items)||$count===false||$count<0||($total!==null&&$count!==$total)){
                throw new \DomainException('İdefix envanter sayfası doğrulanamadı.');
            }
            $total=$count;
            foreach($items as $item){
                $barcode=StockGatewayReceipt::code($item['barcode']??null);
                if(isset($index[$barcode]))throw new \DomainException('İdefix barkodu birden fazla kez döndü.');
                if(isset($item['vendorId'])&&(string)$item['vendorId']!==(string)$vendor)
                    throw new \DomainException('İdefix envanteri bağlı satıcıyla eşleşmedi.');
                $active=is_bool($item['active']??null)?$item['active']:null;
                foreach(['onSale','isOnSale','isActive','isSaleActive'] as $flag){
                    if(array_key_exists($flag,$item)&&$item[$flag]!==$active)$active=null;
                }
                $index[$barcode]=['active'=>$active,'sku'=>StockGatewayReceipt::code($item['stockCode']??null),
                    'quantity'=>StockGatewayReceipt::quantity($item['inventoryQuantity']??null),
                    'priceCents'=>InventoryCatalogOfferPrice::extract('idefix',$item)];
            }
            if(count($index)===$total)return $index;
            if(!$items||count($index)>$total)throw new \DomainException('İdefix envanter taraması eksik.');
        }
    }
    private function inventoryRow(array $configuration,string $sku,int $deadline,?string $remoteId):array
    {
        $sku=StockGatewayReceipt::code($sku);$barcode=StockGatewayReceipt::code($remoteId);
        [$base,$vendor,$headers]=$this->connection($configuration);
        $reply=$this->http->request('GET',$base.'/catalog/'.$vendor.'/inventory/list?'.http_build_query(['barcode'=>$barcode,'page'=>1,'limit'=>100]),$headers,null,$deadline);
        $rows=$reply['items']??null;
        if(!is_array($rows)||count($rows)!==1||($reply['totalCount']??null)!==1||($rows[0]['barcode']??null)!==$barcode||($rows[0]['stockCode']??null)!==$sku)throw new \DomainException('İdefix barkodu ve stok kodu tekil envanter kaydıyla eşleşmedi.');
        return [$rows[0],$vendor,$barcode,$sku];
    }
    public function submit(array $configuration,array $listing,int $quantity,int $deadline):string
    {return $this->submitItem($configuration,$listing,['inventoryQuantity'=>StockGatewayReceipt::quantity($quantity)],$quantity,$deadline);}
    public function submitPrice(array $configuration,array $listing,int $price,int $deadline):string
    {
        if($price<1)throw new \DomainException('İdefix satış fiyatını kontrol edin.');
        return $this->submitItem($configuration,$listing,['price'=>$price/100],0,$deadline);
    }
    private function submitItem(array $configuration,array $listing,array $change,int $quantity,int $deadline):string
    {
        [$base,$vendor,$headers]=$this->connection($configuration,true,isset($change['inventoryQuantity']));
        if(($listing['sellerId']??null)!==$vendor||count($listing['remoteIds']??[])!==1)throw new \DomainException('İdefix gönderim hedefi doğrulanamadı.');
        $barcode=StockGatewayReceipt::code($listing['remoteIds'][0]);
        $reply=$this->http->request('POST',$base.'/catalog/'.$vendor.'/inventory-upload',$headers,['items'=>[['barcode'=>$barcode]+$change]],$deadline,true);
        if(($reply['status']??null)==='FAILED')throw new \DomainException('İdefix stok/fiyat gönderimini reddetti.');
        if(!is_string($reply['batchRequestId']??null))throw new MarketplaceStockFailure(uncertain:true);
        return StockGatewayReceipt::make($reply['batchRequestId'],$vendor,$barcode,$quantity);
    }
    public function status(array $configuration,string $receipt,int $deadline):string{return $this->result($configuration,$receipt,$deadline);}
    public function priceStatus(array $configuration,string $receipt,int $price,int $deadline):string{return $this->result($configuration,$receipt,$deadline);}
    private function result(array $configuration,string $receipt,int $deadline):string
    {
        [$id,,$tag]=StockGatewayReceipt::split($receipt);[$base,$vendor,$headers]=$this->connection($configuration);
        $reply=$this->http->request('GET',$base.'/catalog/'.$vendor.'/inventory-result/'.rawurlencode($id),$headers,null,$deadline);
        if(($reply['batchRequestId']??null)!==$id)throw new MarketplaceStockFailure();
        if(($reply['status']??null)==='FAILED')return 'failed';
        if(strtoupper((string)($reply['status']??''))!=='COMPLETED')return 'pending';
        $items=$reply['items']??null;
        if(!is_array($items)||count($items)!==1||!hash_equals($tag,StockGatewayReceipt::tag($vendor,StockGatewayReceipt::code($items[0]['barcode']??null))))throw new MarketplaceStockFailure();
        if(($items[0]['status']??null)==='decline'||!empty($items[0]['failureReasons']))return 'failed';
        return ($items[0]['status']??null)==='completed'?'done':'pending';
    }
    private function connection(array $config,bool $write=false,bool $stockOnly=false):array
    {
        if(empty($config['enabled']))throw new \DomainException('İdefix bağlantısı kapalı.');
        $environment=$config['environment']??'prod';
        $stage=$environment==='stage';
        if(!$stage&&(!in_array($environment,['prod','production'],true)||StockGatewayReceipt::seller($config['vendorId']??null)==='954'))
            throw new \DomainException('İdefix bağlantı ortamı satıcıyla uyuşmuyor.');
        $stockApproved=$stockOnly&&($config['_idefixStockApproved']??false)===true&&($config['_requireOpenListing']??false)===true;
        if($write&&!$stage&&!$stockApproved&&($config['_idefixWriteApproved']??false)!==true)throw new \DomainException('İdefix için test ortamı doğrulaması ve stok/fiyat gönderim yetkisi gerekiyor.');
        foreach(['apiKey','apiSecret'] as $field)if(!is_string($config[$field]??null)||$config[$field]===''||preg_match('/[\r\n]/',$config[$field]))throw new \DomainException('İdefix bağlantı bilgileri eksik.');
        $base=$stage?'https://ide-pimapi.idefiks.net/api/connector':'https://merchantapi.idefix.com/pim';
        return [$base,StockGatewayReceipt::seller($config['vendorId']??null),['X-API-KEY: '.base64_encode($config['apiKey'].':'.$config['apiSecret'])]];
    }
}

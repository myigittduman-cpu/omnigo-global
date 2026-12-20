<?php
declare(strict_types=1);
namespace Omnigo;

/** Only the verified source barcode is used; activation, VAT and product metadata are never written. */
final class PttavmStockGateway implements MarketplaceStockGateway,MarketplaceAsyncPriceGateway
{
    private const BASE='https://integration-api.pttavm.com/api/v1/products';
    private StockGatewayHttp $http;
    public function __construct(?\Closure $transport=null,private ?\Closure $barcodeResolver=null,?\Closure $gate=null)
    {$this->http=new StockGatewayHttp($transport,$gate);}

    public function configuration(array $configuration,int $deadline):array
    {
        $rows=$this->catalogPage($configuration,0,$deadline);
        if(!array_is_list($rows)||$rows===[])throw new \DomainException('PttAVM mağaza kimliği ürün kataloğundan doğrulanamadı.');
        $sellers=[];
        foreach($rows as $row)$sellers[]=StockGatewayReceipt::seller(is_array($row)?($row['shopId']??null):null);
        $sellers=array_values(array_unique($sellers));
        if(count($sellers)!==1||(!empty($configuration['sellerId'])&&StockGatewayReceipt::seller($configuration['sellerId'])!==$sellers[0]))
            throw new \DomainException('PttAVM kataloğunun tek bir mağazaya ait olduğu doğrulanamadı.');
        return [...$configuration,'sellerId'=>$sellers[0]];
    }

    private function catalogPage(array $configuration,int $page,int $deadline):array
    {
        return $this->http->request('GET',self::BASE.'/search?'.http_build_query([
            'categoryId'=>0,'subCategoryId'=>0,'isActive'=>'false','isInStock'=>'false',
            'merchantCategoryId'=>0,'searchPage'=>$page,
        ]),$this->headers($configuration),null,$deadline);
    }

    private static function catalogueCode(string $value):string
    {
        return str_replace(['İ',"I\u{0307}"],'I',InventoryLiveSkuIdentity::normalize($value));
    }

    /** A barcode lookup alone misses offers listed under a legacy seller SKU. */
    public function requireMissingOffer(array $configuration,string $sku,string $ean,int $deadline):void
    {
        $seller=StockGatewayReceipt::seller($configuration['sellerId']??null);
        $targetSku=self::catalogueCode(StockGatewayReceipt::code($sku));
        $targets=[$targetSku,self::catalogueCode(StockGatewayReceipt::code($ean))];
        $seen=[];$total=null;
        for($page=0;$page<100&&time()<$deadline;$page++){
            $rows=$this->catalogPage($configuration,$page,$deadline);
            if(!$rows||!array_is_list($rows))break;
            $total??=$rows[0]['rowCount']??null;
            if(!is_int($total)||$total<1||count($seen)+count($rows)>$total)break;
            foreach($rows as $row){
                $id=StockGatewayReceipt::seller($row['urunId']??null);
                if((string)($row['shopId']??'')!==$seller||isset($seen[$id])||($row['rowCount']??null)!==$total)
                    throw new \DomainException('PTT AVM mağazası veya katalog kapsamı doğrulanamadı.');
                $seen[$id]=true;
                $sellerSku=self::catalogueCode((string)($row['urunKodu']??''));
                $writeBarcode=self::catalogueCode((string)($row['barkod']??''));
                foreach([$sellerSku,$writeBarcode,self::catalogueCode((string)($row['ean']??'')),self::catalogueCode((string)($row['gtin']??''))] as $code){
                    if(in_array($code,$targets,true))
                        throw new \DomainException('PTT AVM’de bu barkod veya stok koduyla bir ilan var. Mevcut ilanı kullanın.');
                }
                // InventoryChannelCodeAlignment's legacy format is a collision hint only.
                // A missing or conflicting EAN requires review, never automatic reuse.
                if(empty($row['variantListesi'])&&$sellerSku===$writeBarcode
                    &&preg_match('/^(.+)-[0-9]{1,6}$/D',$sellerSku,$parts)&&$parts[1]===$targetSku)
                    throw new \DomainException('PTT AVM’de benzer bir eski satıcı kodu bulundu. Yeni ilan açmadan önce mevcut ilanın barkodunu ve modelini doğrulayın.');
            }
            if(count($seen)===$total)return;
        }
        throw new \DomainException('PTT AVM kataloğu tamamen kontrol edilemedi. Yeni ilan gönderilmedi.');
    }

    public function read(array $configuration,string $sku,int $deadline,?string $remoteId=null):array
    {
        $sku=StockGatewayReceipt::code($sku);$remoteId=StockGatewayReceipt::seller($remoteId);
        $barcode=$this->barcodeResolver?($this->barcodeResolver)($sku,$remoteId):null;
        $barcode=StockGatewayReceipt::code($barcode);
        $row=$this->http->request('GET',self::BASE.'?barcode='.rawurlencode($barcode),$this->headers($configuration),null,$deadline);
        $seller=StockGatewayReceipt::seller($configuration['sellerId']??null);
        if((string)($row['urunId']??'')!==$remoteId||($row['urunKodu']??null)!==$sku||($row['barkod']??null)!==$barcode||(string)($row['shopId']??'')!==$seller||!empty($row['variantListesi']))
            throw new \DomainException('PttAVM mağazası, ürün kimliği veya varyantsız ilan doğrulanamadı.');
        return ['merchantSku'=>$sku,'remoteIds'=>[$remoteId],'barcode'=>$barcode,'sellerId'=>$seller,
            'ean'=>$row['ean']??null,'gtin'=>$row['gtin']??null,'available'=>$row['mevcut']??null,
            'saleActive'=>InventorySaleStatus::fromSource('pttavm',$row),'quantity'=>StockGatewayReceipt::quantity($row['miktar']??null),
            'salePriceCents'=>InventoryCatalogOfferPrice::extract('pttavm',$row),
            'netPriceVatRate'=>is_numeric($row['kdVsiz']??null)&&(float)$row['kdVsiz']>0
                && (float)($row['kdVli']??0)===0.0 && in_array((string)($row['kdvOran']??''),['0','1','10','20'],true)
                ? (int)$row['kdvOran']:null];
    }

    public function switchSale(array $configuration,array $listing,bool $active,int $deadline): ?string
    {
        $remoteId=StockGatewayReceipt::seller($listing['remoteIds'][0]??null);
        if(count($listing['remoteIds'])!==1||($listing['sellerId']??null)!==StockGatewayReceipt::seller($configuration['sellerId']??null))
            throw new \DomainException('PttAVM mağaza ve ilanı doğrulanamadı.');
        $reply=$this->http->request('PUT',self::BASE.'/'.$remoteId.'/status',$this->headers($configuration),['isActive'=>$active],$deadline,true);
        if(($reply['success']??null)===false)throw new \DomainException('PttAVM satış durumu değişikliğini reddetti.');
        if(($reply['success']??null)!==true)throw new MarketplaceStockFailure(uncertain:true);
        return null;
    }

    public function submit(array $configuration,array $listing,int $quantity,int $deadline):string
    {
        StockGatewayReceipt::quantity($quantity);
        if($quantity>9999)throw new \DomainException('PttAVM stok adedi en fazla 9.999 olabilir.');
        return $this->submitItem($configuration,$listing,['quantity'=>$quantity],$quantity,$deadline);
    }
    public function submitPrice(array $configuration,array $listing,int $price,int $deadline):string
    {
        return $this->submitItem($configuration,$listing,self::priceFields($listing,$price),0,$deadline);
    }

    /** Stage quantity only for a closed offer, binding the write to its reviewed price and stock. */
    public function prepareActivationQuantity(array $configuration,string $sku,string $remoteId,string $ean,
        int $expectedQuantity,int $expectedPrice,int $quantity,int $deadline):?string
    {
        if($quantity<1||$quantity>9999)throw new \DomainException('PTT AVM açılış stoğu 1 ile 9.999 arasında olmalıdır.');
        $current=$this->read($configuration,$sku,$deadline,$remoteId);
        if($current['saleActive']!==false||$current['ean']!==StockGatewayReceipt::code($ean)||
            !in_array($current['gtin'],[null,'',$ean],true)||$current['quantity']!==$expectedQuantity||
            $current['available']!==($expectedQuantity>0)||$expectedPrice<=100||$current['salePriceCents']!==$expectedPrice)
            throw new \DomainException('PTT AVM kapalı ilanı, barkodu, fiyatı veya mevcut adedi doğrulanamadı.');
        if($current['quantity']===$quantity)return null;
        return $this->submitItem($configuration,$current,['quantity'=>$quantity],$quantity,$deadline,false);
    }

    /** Stage an explicitly requested price while a matched offer remains off sale. */
    public function prepareActivationPrice(array $configuration,string $sku,string $remoteId,string $ean,int $quantity,int $price,int $deadline):?string
    {
        $current=$this->read($configuration,$sku,$deadline,$remoteId);
        if($current['saleActive']!==false||$current['available']!==true||$current['ean']!==StockGatewayReceipt::code($ean)||
            (!empty($current['gtin'])&&$current['gtin']!==$ean)||$quantity<1||$current['quantity']!==$quantity||
            $current['salePriceCents']===null)
            throw new \DomainException('PTT AVM kapalı ilanı, barkodu, fiyatı veya mevcut adedi doğrulanamadı.');
        if($current['salePriceCents']===$price)return null;
        return $this->submitItem($configuration,$current,self::priceFields($current,$price),0,$deadline,false);
    }

    private static function priceFields(array $listing,int $price):array
    {
        if($price<=100)throw new \DomainException('PttAVM satış fiyatı 1 TL üzerinde olmalıdır.');
        $amount=['priceWithVAT'=>$price/100];
        if(isset($listing['netPriceVatRate'])){
            $net=round($price/(100+$listing['netPriceVatRate']),3);
            if($net<=1)throw new \DomainException('PttAVM KDV hariç fiyatı 1 TL üzerinde olmalıdır.');
            $amount=['priceWithoutVAT'=>$net];
        }
        return $amount;
    }
    private function submitItem(array $configuration,array $listing,array $changes,int $quantity,int $deadline,bool $expectedActive=true):string
    {
        $seller=StockGatewayReceipt::seller($configuration['sellerId']??null);
        $barcode=StockGatewayReceipt::code($listing['barcode']??null);
        if(($listing['sellerId']??null)!==$seller||($listing['saleActive']??null)!==$expectedActive||count($listing['remoteIds']??[])!==1)throw new \DomainException('PttAVM gönderim hedefi doğrulanamadı.');
        $reply=$this->http->request('POST',self::BASE.'/stock-prices',$this->headers($configuration),['items'=>[['barcode'=>$barcode]+$changes]],$deadline,true);
        if(($reply['success']??null)===false)throw new \DomainException('PttAVM gönderimi reddetti.');
        if(($reply['success']??null)!==true||($reply['countOfProductsToBeProcessed']??null)!==1||!is_string($reply['trackingId']??null))throw new MarketplaceStockFailure(uncertain:true);
        return StockGatewayReceipt::make($reply['trackingId'],$seller,$barcode,$quantity);
    }
    public function status(array $configuration,string $receipt,int $deadline):string{return $this->result($configuration,$receipt,$deadline);}
    public function priceStatus(array $configuration,string $receipt,int $price,int $deadline):string{return $this->result($configuration,$receipt,$deadline);}
    private function result(array $configuration,string $receipt,int $deadline):string
    {
        [$batch,,$tag]=StockGatewayReceipt::split($receipt);
        $url=self::BASE.'/tracking-result/'.rawurlencode($batch);
        try{$reply=$this->http->request('GET',$url,$this->headers($configuration),null,$deadline);}
        catch(MarketplaceStockFailure $error){
            if($error->httpStatus!==405)throw $error;
            $reply=$this->http->request('POST',$url,$this->headers($configuration),null,$deadline);
        }
        if(($reply['trackingId']??null)!==$batch)throw new MarketplaceStockFailure();
        $state=strtoupper(trim((string)($reply['status']??'')));
        if(in_array($state,['WAITING','INPROGRESS'],true))return 'pending';
        if($state==='CANCELLED')return 'failed';
        $part=$reply['productsSubTrackingResult']??[];$items=$part['productBasedInfos']??null;
        if($state!=='COMPLETED'||!is_array($items)||count($items)!==1||($part['countOfTotalProducts']??null)!==1)throw new MarketplaceStockFailure();
        $item=$items[0];$seller=StockGatewayReceipt::seller($configuration['sellerId']??null);
        if(!hash_equals($tag,StockGatewayReceipt::tag($seller,StockGatewayReceipt::code($item['barcode']??null))))throw new MarketplaceStockFailure();
        $itemState=strtoupper(trim((string)($item['status']??'')));
        if($itemState==='CANCELLED'||!empty($item['failureReasons']))return 'failed';
        if($itemState!=='COMPLETED')return 'pending';
        return 'done';
    }
    private function headers(array $config):array
    {
        if(empty($config['enabled']))throw new \DomainException('PttAVM bağlantısı kapalı.');
        foreach(['apiKey','accessToken'] as $key)if(!is_string($config[$key]??null)||trim($config[$key])===''||preg_match('/[\r\n]/',$config[$key]))throw new \DomainException('PttAVM bağlantı bilgileri eksik.');
        return ['Api-Key: '.$config['apiKey'],'Access-Token: '.$config['accessToken'],'X-Correlation-Id: '.bin2hex(random_bytes(16)),'Content-Type: application/json'];
    }
}

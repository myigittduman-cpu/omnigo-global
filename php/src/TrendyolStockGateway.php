<?php
declare(strict_types=1);
namespace Omnigo;

final class TrendyolStockGateway implements MarketplaceStockGateway
{
    private const BASE='https://apigw.trendyol.com/integration/';
    private StockGatewayHttp $http;
    public function __construct(?\Closure $transport=null){$this->http=new StockGatewayHttp($transport);}

    public function read(array $configuration,string $sku,int $deadline,?string $remoteId=null):array
    {
        [$seller,$headers]=$this->connection($configuration);
        $sku=StockGatewayReceipt::code($sku);
        [$listing]=$this->approvedVariant($seller,$headers,$sku,$deadline,$remoteId);
        return $listing;
    }

    /** @return array{array,array} Normalized listing and the matching raw variant from one approved page. */
    private function approvedVariant(string $seller,array $headers,string $sku,int $deadline,?string $remoteId=null):array
    {
        $query=http_build_query(['supplierId'=>$seller,'stockCode'=>$sku,'size'=>100,'page'=>0]);
        $endpoint=self::BASE.'product/sellers/'.$seller.'/products/approved?';
        $data=$this->http->request('GET',$endpoint.$query,$headers,null,$deadline);
        $byBarcode=$remoteId!==null && ($data['content']??null)===[] && ($data['totalPages']??null)===0
            && ($data['totalElements']??null)===0 && ($data['page']??null)===0 && ($data['size']??null)===100;
        if($byBarcode){
            $query=http_build_query(['supplierId'=>$seller,'barcode'=>StockGatewayReceipt::code($remoteId),'size'=>100,'page'=>0]);
            $data=$this->http->request('GET',$endpoint.$query,$headers,null,$deadline);
        }
        if(!is_array($data['content']??null)||!array_is_list($data['content'])||($data['totalPages']??null)!==1)throw new \DomainException('Trendyol ilanı tek katalog sayfasında doğrulanamadı.');
        $match=null;
        foreach($data['content'] as $content){
            foreach($content['variants']??[] as $variant){
                if(StockGatewayReceipt::seller($variant['supplierId']??null)!==$seller)throw new \DomainException('Trendyol ilanı seçilen mağazayla eşleşmiyor.');
                // A barcode lookup may return a seller SKU padded with trailing ASCII spaces.
                // Never normalize a barcode or accept padding on an unrelated variant.
                $barcode=StockGatewayReceipt::code($variant['barcode']??null);
                $source=$variant['stockCode']??null;
                if($byBarcode && $barcode===$remoteId && is_string($source))$source=rtrim($source,' ');
                if(StockGatewayReceipt::code($source)===$sku)$match=$variant;
            }
        }
        try{$page=TrendyolCatalogPage::normalize($data,0,0);}
        catch(SyncFailure){throw new MarketplaceStockFailure();}
        $matches=array_values(array_filter($page['items'],static fn(array $item):bool=>$item['sku']===$sku));
        if(count($matches)!==1||$match===null)throw new \DomainException('Trendyol stok kodu tek bir onaylı varyantla eşleşmiyor.');
        $row=$matches[0];$barcode=StockGatewayReceipt::code($row['barcode']);
        if($remoteId!==null&&$barcode!==$remoteId)throw new \DomainException('Trendyol barkodu kayıtlı ilanla eşleşmiyor.');
        $listing=['merchantSku'=>$sku,'barcode'=>$barcode,'quantity'=>StockGatewayReceipt::quantity($row['quantity']),
            'remoteIds'=>[$barcode],'saleActive'=>$row['saleActive'],'sellerId'=>$seller,
            'listPriceCents'=>self::priceCents($match['price']['listPrice']??null),
            'salePriceCents'=>self::priceCents($match['price']['salePrice']??null)];
        return [$listing,$match];
    }

    private static function priceCents(mixed $amount):?int
    {
        if(!is_numeric($amount)||!preg_match('/^[0-9]{1,10}(?:\.[0-9]{1,2})?$/D',(string)$amount))return null;
        $parts=explode('.',(string)$amount);
        return (int)$parts[0]*100+(int)str_pad($parts[1]??'',2,'0');
    }

    public function switchSale(array $configuration,array $listing,bool $active,int $deadline): ?string
    {
        // Archive operations can reset the offer. Only allow receipt checks for legacy archive requests.
        throw new \DomainException('Trendyol’da stok ve fiyatı koruyan satış durumu değişikliği doğrulanamadı.');
    }

    public function saleReceipt(array $configuration,string $receipt,string $barcode,bool $active,int $deadline): string
    {
        [$seller,$headers]=$this->connection($configuration);
        if(!preg_match('/^[a-zA-Z0-9-]{1,64}$/D',$receipt))throw new MarketplaceStockFailure();
        $result=$this->http->request('GET',self::BASE.'product/sellers/'.$seller.'/products/batch-requests/'.$receipt,$headers,null,$deadline);
        if(($result['batchRequestId']??null)!==$receipt||($result['batchRequestType']??null)!=='ProductArchiveUpdate')throw new MarketplaceStockFailure();
        if(($result['status']??null)!=='COMPLETED')return 'pending';
        $items=$result['items']??[];
        $item=$items[0]??[];$target=$item['requestItem']??[];
        if(count($items)!==1||($target['barcode']??null)!==$barcode||($target['archived']??null)!==!$active
            ||(string)($target['supplierId']??'')!==$seller)throw new MarketplaceStockFailure();
        return ($item['status']??null)==='SUCCESS'&&empty($item['failureReasons'])?'done':'failed';
    }

    public function submitPrice(array $configuration,array $listing,int $salePriceCents,int $deadline):string
    {
        [$seller,$headers]=$this->connection($configuration);
        $barcode=StockGatewayReceipt::code($listing['barcode']??null);
        if(($listing['saleActive']??null)!==true||($listing['sellerId']??null)!==$seller||($listing['remoteIds']??null)!==[$barcode])
            throw new \DomainException('Fiyat için mağaza ve aktif varyant doğrulanamadı.');
        $listPrice=$listing['listPriceCents']??null;
        if(!is_int($listPrice)||$listPrice<0||$salePriceCents<1||$salePriceCents>999999999999)
            throw new \DomainException('Satış fiyatını veya pazaryerindeki liste fiyatını kontrol edin.');
        return $this->postPrice($seller,$headers,$barcode,$salePriceCents,max($listPrice,$salePriceCents),$deadline);
    }

    /** Stock and price batches have per-item results and may omit the top-level status. */
    public function priceReceipt(array $configuration,string $receipt,string $barcode,int $price,int $deadline):string
    {
        [$seller,$headers]=$this->connection($configuration);
        if(!preg_match('/^[a-zA-Z0-9-]{1,64}$/D',$receipt))throw new MarketplaceStockFailure();
        $result=$this->http->request('GET',self::BASE.'product/sellers/'.$seller.'/products/batch-requests/'.$receipt,$headers,null,$deadline);
        if(($result['batchRequestId']??null)!==$receipt)throw new MarketplaceStockFailure();
        if(in_array($result['status']??null,['IN_PROGRESS','CREATED','PENDING'],true))return 'pending';
        $items=$result['items']??null;
        if(($result['batchRequestType']??null)!=='ProductInventoryUpdate'||!is_array($items)||!array_is_list($items)||count($items)!==1)
            throw new MarketplaceStockFailure();
        $item=$items[0];
        $request=$item['requestItem']??[];
        if(($request['barcode']??null)!==StockGatewayReceipt::code($barcode)
            ||(isset($request['supplierId'])&&(string)$request['supplierId']!==$seller)
            ||(isset($request['salePrice'])&&MarketplacePrice::cents($request['salePrice'])!==$price))
            throw new MarketplaceStockFailure();
        if(!empty($item['failureReasons'])||!empty($result['failedItemCount']))return 'failed';
        return match($item['status']??null){
            'SUCCESS'=>'done','FAILED'=>'failed','IN_PROGRESS'=>'pending',default=>throw new MarketplaceStockFailure(),
        };
    }

    /**
     * Correct only a zeroed sale price. The caller supplies its store's live Hepsiburada read
     * with the independently verified original barcode and the time of that read (Unix seconds).
     * A receipt acknowledges submission only. Unlocking and stock changes are separate operations.
     */
    public function submitLockedSalePrice(array $configuration,array $listing,array $reference,int $salePriceCents,int $deadline):string
    {
        [$seller,$headers]=$this->connection($configuration);
        $sku=StockGatewayReceipt::code($listing['merchantSku']??null);
        $barcode=StockGatewayReceipt::code($listing['barcode']??null);
        $quantity=StockGatewayReceipt::quantity($listing['quantity']??null);
        $listPrice=$listing['listPriceCents']??null;
        if(($listing['sellerId']??null)!==$seller||($listing['remoteIds']??null)!==[$barcode]||
            !InventoryCatalog::validGtin($barcode)||($listing['saleActive']??null)!==false||
            ($listing['salePriceCents']??null)!==0||$quantity===0||!is_int($listPrice)||
            $listPrice>999999999999||$salePriceCents<1||$salePriceCents>$listPrice)
            throw new \DomainException('Trendyol ilanı, stok veya düzeltilecek satış fiyatı doğrulanamadı.');

        $hbSku=StockGatewayReceipt::code($reference['hepsiburadaSku']??null);
        $hbId=StockGatewayReceipt::code($reference['listingId']??null);
        $checkedAt=$reference['checkedAt']??null;
        if(($reference['remoteIds']??null)!==[$hbSku,$hbId]||($reference['merchantSku']??null)!==$sku||
            ($reference['barcode']??null)!==$barcode||($reference['saleActive']??null)!==true||
            ($reference['quantity']??null)!==$quantity||($reference['salePriceCents']??null)!==$salePriceCents||
            !is_int($checkedAt)||$checkedAt>time()||$checkedAt<time()-60)
            throw new \DomainException('Hepsiburada ilanı, barkodu, güncel fiyatı veya adedi eşleşmiyor.');

        [$current,$variant]=$this->approvedVariant($seller,$headers,$sku,$deadline);
        foreach($current as $key=>$value){
            if(($listing[$key]??null)!==$value)throw new \DomainException('Trendyol ilan bilgileri değişti.');
        }
        if(($variant['locked']??null)!==true||($variant['lockReason']??null)!=='HIGH_SALE_PRICING'||
            ($variant['onSale']??null)!==false||($variant['archived']??null)!==false||
            ($variant['blacklisted']??null)!==false||($variant['hasViolation']??null)!==false||
            (array_key_exists('approved',$variant)&&$variant['approved']!==true)||!empty($variant['rejected'])||
            !empty($variant['rejectionReasons'])||!empty($variant['rejectedReasons'])||
            !empty($variant['rejectionReason'])||!empty($variant['rejectedReason'])||$checkedAt<time()-60)
            throw new \DomainException('Tek satış engelinin yüksek fiyat kilidi olduğu doğrulanamadı.');
        return $this->postPrice($seller,$headers,$barcode,$salePriceCents,$listPrice,$deadline);
    }

    private function postPrice(string $seller,array $headers,string $barcode,int $salePriceCents,int $listPrice,int $deadline):string
    {
        $item=['barcode'=>$barcode,'salePrice'=>$salePriceCents/100,'listPrice'=>$listPrice/100];
        $result=$this->http->request('POST',self::BASE.'inventory/sellers/'.$seller.'/products/price-and-inventory',
            $headers,['items'=>[$item]],$deadline,true);
        $receipt=$result['batchRequestId']??null;
        if(!is_string($receipt)||!preg_match('/^[a-zA-Z0-9-]{1,64}$/D',$receipt))throw new MarketplaceStockFailure(uncertain:true);
        return $receipt;
    }

    public function submit(array $configuration,array $listing,int $quantity,int $deadline):string
    {
        [$seller,$headers]=$this->connection($configuration);
        $quantity=StockGatewayReceipt::quantity($quantity);$barcode=StockGatewayReceipt::code($listing['barcode']??null);
        if(($listing['saleActive']??null)!==true||($listing['sellerId']??null)!==$seller||($listing['remoteIds']??[])!==[$barcode])throw new \DomainException('Trendyol mağazası veya satıştaki varyant doğrulanamadı.');
        $result=$this->http->request('POST',self::BASE.'inventory/sellers/'.$seller.'/products/price-and-inventory',$headers,
            ['items'=>[['barcode'=>$barcode,'quantity'=>$quantity]]],$deadline,true);
        if(!is_string($result['batchRequestId']??null))throw new MarketplaceStockFailure(uncertain:true);
        return StockGatewayReceipt::make($result['batchRequestId'],$seller,$barcode,$quantity);
    }

    public function status(array $configuration,string $receipt,int $deadline):string
    {
        [$seller,$headers]=$this->connection($configuration);
        [$id,$quantity,$tag]=StockGatewayReceipt::split($receipt);
        $data=$this->http->request('GET',self::BASE.'product/sellers/'.$seller.'/products/batch-requests/'.$id,$headers,null,$deadline);
        if(($data['batchRequestId']??null)!==$id||($data['batchRequestType']??null)!=='ProductInventoryUpdate')throw new MarketplaceStockFailure();
        $items=$data['items']??null;
        if(!is_array($items)||!array_is_list($items)||count($items)!==1)throw new MarketplaceStockFailure();
        $item=$items[0];$request=$item['requestItem']??[];$barcode=$request['barcode']??null;
        if(!is_string($barcode)||!hash_equals($tag,StockGatewayReceipt::tag($seller,$barcode))||($request['quantity']??null)!==$quantity)throw new MarketplaceStockFailure();
        if(!empty($item['failureReasons'])||!empty($data['failedItemCount']))return 'failed';
        return match($item['status']??null){
            'SUCCESS'=>'done','FAILED'=>'failed','IN_PROGRESS'=>'pending',default=>throw new MarketplaceStockFailure(),
        };
    }

    private function connection(array $configuration):array
    {
        if(empty($configuration['enabled']))throw new \DomainException('Trendyol bağlantısı kapalı.');
        $seller=StockGatewayReceipt::seller($configuration['supplierId']??null);
        foreach(['apiKey','apiSecret'] as $key){
            if(!is_string($configuration[$key]??null)||!preg_match('/^[\x21-\x7e]{1,2048}$/D',$configuration[$key]))throw new \DomainException('Trendyol bağlantı bilgileri eksik.');
        }
        return [$seller,['User-Agent: '.$seller.' - OmnigoGlobal','Authorization: Basic '.base64_encode($configuration['apiKey'].':'.$configuration['apiSecret'])]];
    }
}

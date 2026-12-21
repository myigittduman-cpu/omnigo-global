<?php
declare(strict_types=1);
namespace Omnigo;

/** Uses the catalog upsert only when the selected seller has no matching catalog product. */
final class PttavmListingPublication
{
    private const BASE='https://integration-api.pttavm.com/api/v1/';
    private StockGatewayHttp $http;
    private PttavmStockGateway $stock;
    private ?string $issue=null;

    public function issue():?string{return $this->issue;}

    public function __construct(?\Closure $transport=null,?\Closure $gate=null)
    {
        $this->http=new StockGatewayHttp($transport,$gate);
        $this->stock=new PttavmStockGateway($transport,gate:$gate);
    }

    public static function payload(array $card,array $draft,mixed $desi,mixed $images):array
    {
        $sku=StockGatewayReceipt::code($card['sku']??null);
        $issues=[];
        $seller=$draft['sellerFields']??[];
        $channel=$seller['barcode']??'';
        $ean=$channel===''?($card['barcode']??''):$channel;
        $gtin=is_string($ean)&&InventoryCatalog::validGtin($ean);
        if(!$gtin&&(!is_string($channel)||!preg_match('/^(?=.*[A-Za-z])[A-Za-z0-9._-]{1,40}$/D',$channel)))
            $issues[]='Satıcı barkodu veya GTIN';
        $category=$draft['categoryId']??'';$title=$draft['title']??'';$description=$draft['description']??'';
        $brand=is_string($draft['brandId']??null)?trim($draft['brandId']):'';
        $quantity=$draft['quantity']??null;$price=$draft['priceCents']??null;$vat=$draft['vatRate']??null;
        if(!is_string($category)||!preg_match('/^[1-9][0-9]{0,8}$/D',$category))$issues[]='Alt kategori kodu (1–9 rakam)';
        if(!is_string($title)||trim($title)===''||mb_strlen($title)>200)$issues[]='İlan başlığı (1–200 karakter)';
        if(!is_string($description)||trim($description)==='')$issues[]='Ürün açıklaması';
        if($brand==='')$issues[]='Marka';
        if(!is_int($quantity)||$quantity<1||$quantity>9999)$issues[]='Stok adedi (1–9.999)';
        if(!is_int($price)||$price<=100)$issues[]='Satış fiyatı (1 TL üzeri)';
        if(!in_array($vat,[0,1,10,20],true))$issues[]='KDV oranı (%0, %1, %10 veya %20)';
        if(!self::validDesi($desi))$issues[]='Paket desisi (0,01–300)';
        $photos=[];
        try{$photos=TrendyolListingPayload::images($images);}
        catch(\InvalidArgumentException){$issues[]='Ürün görselleri (1–8 herkese açık HTTPS adresi)';}
        $shipping=[];
        foreach(['deliveryProfile'=>['cargoProfileId',2147483647,'Teslimat profili'],
            'dispatchDays'=>['estimatedCourierDelivery',30,'Kargoya verilme süresi (0–30 gün)'],
            'warrantyMonths'=>['warrantyDuration',24,'Garanti süresi (0–24 ay)']] as $field=>[$name,$max,$label]){
            $value=$seller[$field]??'';
            if($value==='')continue;
            if(!is_string($value)||!ctype_digit($value)||(int)$value>$max)$issues[]=$label;
            else $shipping[$name]=(int)$value;
        }
        if($issues)throw new \InvalidArgumentException('PTT AVM için şu alanları kontrol edin — '.implode(', ',$issues).'.');
        if(!empty($draft['attributes']))
            throw new \InvalidArgumentException('Bu PttAVM gönderimi ayrı kategori özelliği gerektirmeyen varyantsız ürünler içindir.');
        if(isset($seller['boxType']))$shipping['singleBox']=$seller['boxType']==='Tek Kutu';
        if(isset($seller['warrantyProvider']))$shipping['warrantySupplier']=$seller['warrantyProvider'];
        $net=round($price/(100+$vat),2);
        return ['barcode'=>$sku,'ean'=>$ean,...($gtin?['gtin'=>$ean]:[]),'productCode'=>$sku,'categoryId'=>(int)$category,'name'=>$title,'brand'=>$brand,
            'longDescription'=>$description,'priceWithoutVat'=>$net,'vatRate'=>$vat,'quantity'=>$quantity,'desi'=>$desi,
            ...($vat>0?['priceWithVat'=>$price/100]:[]),'images'=>$photos,'active'=>true,...$shipping];
    }

    private static function validDesi(mixed $value):bool
    {
        return (is_int($value)||is_float($value))&&is_finite($value)&&$value>=0.01&&$value<=300;
    }

    /** Reuse only a unique spelling from confirmed, warning-free submissions on this seller connection. */
    public static function withApprovedBrand(Database $db,int $company,int $version,array $item):array
    {
        $brand=$item['brand']??null;
        $category=$item['categoryId']??null;
        if(!is_string($brand)||trim($brand)===''||!is_int($category)||$category<1||$version<1)return $item;
        try{
            if((new UpcomingPayoutStore($db))->fiesta()!==$company)return $item;
            $field="JSON_EXTRACT(payload,'$.brand')";
            if($db->mysql())$field="JSON_UNQUOTE($field)";
            $rows=$db->run("SELECT $field AS brand FROM marketplace_publications
                WHERE company_id=? AND provider='pttavm' AND connection_version=? AND state='approved' AND receipt<>''
                AND CASE WHEN JSON_VALID(payload) THEN
                    CAST(JSON_EXTRACT(payload,'$.categoryId') AS CHAR)=? AND JSON_EXTRACT(payload,'$._pttIssue') IS NULL
                ELSE 0 END",[$company,$version,(string)$category]);
            $match=null;
            $key=mb_strtolower($brand,'UTF-8');
            foreach($rows as $row){
                $value=$row['brand']??null;
                if(!is_string($value)||mb_strtolower($value,'UTF-8')!==$key)continue;
                if($match!==null&&$match!==$value)return $item;
                $match=$value;
            }
            if($match!==null)$item['brand']=$match;
            return $item;
        }catch(\PDOException $failure){
            throw new \DomainException('PTT AVM marka geçmişi doğrulanamadı.',0,$failure);
        }
    }

    public function submit(array $configuration,array $item,int $deadline):string
    {
        $this->issue=null;
        [$seller,$headers]=$this->connection($configuration);
        // Old queued payloads may predate the current draft checks.
        if(!self::validDesi($item['desi']??null))
            throw new \DomainException('PTT AVM paket desisini 0,01–300 aralığında girin.');
        if(!is_string($item['brand']??null)||trim($item['brand'])==='')
            throw new \DomainException('PTT AVM marka bilgisini kontrol edin.');
        $this->stock->requireMissingOffer($configuration,$item['barcode'],$item['ean'],$deadline);
        $category=$this->http->request('GET',self::BASE.'categories/'.$item['categoryId'],$headers,null,$deadline);
        $node=$category['category']??[];
        if(($category['success']??null)!==true||(string)($node['id']??'')!==(string)$item['categoryId']||($node['children']??null)!==[])
            throw new \DomainException('PttAVM alt kategori kodu doğrulanamadı.');
        foreach(array_unique([$item['barcode'],$item['ean']]) as $code){
            if($this->lookup($headers,$seller,$code,$deadline)!==null)
                throw new \DomainException('Stok kodu veya barkod seçili PttAVM kataloğunda zaten kayıtlı.');
        }
        $result=$this->http->request('POST',self::BASE.'products/upsert',$headers,['items'=>[$item]],$deadline,true);
        if(($result['success']??null)===false)throw new \DomainException('PttAVM ürün gönderimini reddetti.');
        $receipt=$result['trackingId']??null;
        if(($result['success']??null)!==true||($result['countOfProductsToBeProcessed']??null)!==1||!is_string($receipt)||!self::validReceipt($receipt))
            throw new MarketplaceStockFailure(uncertain:true);
        return $receipt;
    }

    public function review(array $configuration,string $receipt,string $barcode,int $deadline,array $item):string
    {
        $this->issue=null;
        if(!self::validReceipt($receipt)||$item['ean']!==$barcode)throw new MarketplaceStockFailure();
        [$seller,$headers]=$this->connection($configuration);
        $result=$this->http->request('GET',self::BASE.'products/tracking-result/'.rawurlencode($receipt),$headers,null,$deadline);
        if(($result['trackingId']??null)!==$receipt)throw new MarketplaceStockFailure();
        $state=self::trackingState($result['status']??null);
        if(in_array($state,['WAITING','INPROGRESS','IN_PROGRESS'],true))return 'waiting';
        $summary=$result['productsSubTrackingResult']??[];$rows=$summary['productBasedInfos']??null;
        if(!in_array($state,['COMPLETED','CANCELLED'],true)||($summary['countOfTotalProducts']??null)!==1||
            !is_array($rows)||!array_is_list($rows)||count($rows)!==1||($rows[0]['barcode']??null)!==$item['barcode']){
            if($state==='CANCELLED')return 'rejected';
            throw new MarketplaceStockFailure();
        }
        $row=$rows[0];
        $productState=self::trackingState($row['status']??null);
        $reasons=$row['failureReasons']??[];
        if(is_string($reasons))$reasons=$reasons===''?[]:[$reasons];
        $reason=is_array($reasons)&&count($reasons)===1&&is_string($reasons[0]??null)?trim($reasons[0]):'';
        $brandWarning=is_string($item['brand']??null)&&trim($item['brand'])!==''&&
            preg_match('/^Geçersiz marka:\s*'.preg_quote($item['brand'],'/').'$/iuD',$reason)===1;
        if($brandWarning)$this->issue='PTT AVM gönderilen marka adını kabul etmedi. İlandaki markayı kontrol edin.';
        elseif(preg_match('/\bdesi\b/iu',$reason))$this->issue='PTT AVM paket desisini kabul etmedi. Gerçek paket desisini girin.';
        if($state==='CANCELLED'||$productState==='CANCELLED')return 'rejected';
        // A completed item with field errors may already exist. Do not unlock a second upsert.
        if($reasons!==[]&&!$brandWarning)return 'uncertain';
        if($productState!=='COMPLETED')return 'waiting';
        $listing=$this->lookup($headers,$seller,$item['barcode'],$deadline);
        if($listing===null)return 'waiting';
        $ean=$listing['ean']??'';$gtin=$listing['gtin']??'';
        if((string)($listing['urunId']??'')!==(string)($row['productId']??'')||($listing['urunKodu']??null)!==$item['productCode']||
            !empty($listing['variantListesi'])||($gtin!==''&&$gtin!==$barcode)||
            ($ean!==''?$ean!==$barcode:($gtin!==$barcode||!InventoryCatalog::validGtin($gtin))))throw new MarketplaceStockFailure();
        $expectedPrice=MarketplacePrice::cents($item['priceWithVat']??($item['vatRate']===0?$item['priceWithoutVat']:null));
        return ($listing['aktif']??null)===true&&($listing['mevcut']??null)===true&&
            ($listing['miktar']??null)===$item['quantity']&&$expectedPrice!==null&&
            InventoryCatalogOfferPrice::extract('pttavm',$listing)===$expectedPrice?'approved':'waiting';
    }

    private static function trackingState(mixed $state):string
    {
        return is_string($state)?strtoupper($state):'';
    }

    private function lookup(array $headers,string $seller,string $barcode,int $deadline):?array
    {
        try{$row=$this->http->request('GET',self::BASE.'products?barcode='.rawurlencode($barcode),$headers,null,$deadline);}
        catch(MarketplaceStockFailure $failure){if($failure->httpStatus===404)return null;throw $failure;}
        if(($row['durum']??null)==='Yeni'&&(string)($row['shopId']??'')==='0'&&(string)($row['urunId']??'')==='0'&&
            ($row['mevcut']??null)===false&&($row['aktif']??null)===false&&
            array_key_exists('barkod',$row)&&$row['barkod']===null&&($row['gtin']??null)===null&&($row['ean']??null)===null&&
            ($row['urunKodu']??null)===null&&($row['urunAdi']??null)===null)return null;
        if((string)($row['shopId']??'')!==$seller||empty($row['urunId'])||($row['barkod']??null)!==$barcode)
            throw new \DomainException('PttAVM katalog sorgusu seçili mağaza ve barkodla eşleşmedi.');
        return $row;
    }

    private function connection(array $config):array
    {
        if(empty($config['enabled'])||($config['_publicationApproved']??false)!==true)
            throw new \DomainException('PttAVM katalog yazma yetkisi doğrulanmadı.');
        foreach(['apiKey','accessToken'] as $field)
            if(!is_string($config[$field]??null)||$config[$field]===''||preg_match('/[\r\n]/',$config[$field]))
                throw new \DomainException('PttAVM Omnigo bağlantı bilgileri eksik.');
        return [StockGatewayReceipt::seller($config['sellerId']??null),['Api-Key: '.$config['apiKey'],'Access-Token: '.$config['accessToken'],
            'X-Correlation-Id: '.bin2hex(random_bytes(16))]];
    }

    private static function validReceipt(string $id):bool{return (bool)preg_match('/^[a-zA-Z0-9-]{1,100}$/D',$id);}
}

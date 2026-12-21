<?php
declare(strict_types=1);
namespace Omnigo;

/** The catalog import and the seller's inventory have separate verification steps. */
final class HepsiburadaListingPublication
{
    private StockGatewayHttp $http;
    private ?string $issue=null;

    public function issue():?string{return $this->issue;}

    private static function requestSku(array $item):string
    {
        return $item['catalogProof']['sellerCatalogSku']??$item['catalogSku'];
    }

    private static function productMissing(array $row,array $item):bool
    {
        if(empty($item['fastListing'])||($row['importStatus']??null)!=='FAILED')return false;
        foreach($row['importMessages']??[] as $error){
            if(($error['severity']??null)==='ERROR'&&
                ($error['message']??null)==='HB product not found by hbSku: '.self::requestSku($item))return true;
        }
        return false;
    }

    /** Resolve an ambiguous POST through seller history, without resubmitting it. */
    public function recoverReceipt(array $config,array $item,int $created,int $deadline):?string
    {
        if($created<=0||$created>time()||empty($item['attributes']['merchantSku']))return null;
        [$base,$merchant,$headers]=$this->connection($config);
        $history=$this->http->request('GET',$base.'/products/trackingId-history?version=2&page=0&size=12',$headers,null,$deadline);
        $matches=[];
        $start=$created-2;
        $end=$created+1800;
        $oldest=PHP_INT_MAX;
        foreach($this->rows($history) as $event){
            $id=$event['trackingId']??null;
            $date=$event['createdDate']??null;
            if(!self::validReceipt($id)||!is_string($date)||!preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?Z?$/D',$date))return null;
            $when=strtotime(rtrim($date,'Z').'Z');
            if($when===false)return null;
            $oldest=min($oldest,$when);
            if($when<$start||$when>$end)continue;
            $response=$this->http->request('GET',$base.'/products/status/'.rawurlencode($id).'?version=1&page=0&size=10',$headers,null,$deadline);
            $rows=$this->rows($response);
            if(count($rows)!==1||($response['totalElements']??1)!==1)continue;
            $row=$rows[0];
            if(($row['merchant']??null)!==$merchant||($row['merchantSku']??null)!==$item['attributes']['merchantSku'])continue;
            if(!empty($item['fastListing'])){
                if(!in_array($row['hbSku']??null,[$item['catalogSku'],self::requestSku($item)],true)&&
                    !self::productMissing($row,$item))continue;
            }elseif(empty($row['barcode'])||$row['barcode']!==$item['attributes']['Barcode'])continue;
            $matches[$id]=true;
        }
        if(($history['last']??null)!==true&&$oldest>=$start)return null;
        return count($matches)===1?(string)array_key_first($matches):null;
    }

    public function __construct(?\Closure $transport=null,?\Closure $gate=null)
    {
        $this->http=new StockGatewayHttp($transport,$gate);
    }

    public static function payload(array $card,array $draft,mixed $warranty,mixed $weight,mixed $images):array
    {
        $barcode=$card['barcode']??null;
        if(!is_string($barcode)||strlen($barcode)!==13||!InventoryCatalog::validGtin($barcode))
            throw new \InvalidArgumentException('Hepsiburada için geçerli bir ürün barkodu gerekiyor.');
        return self::build($card,$draft,$warranty,$weight,$images);
    }

    public static function afterCatalogMiss(array $previous,string $receipt,string $barcode,array $card,array $draft,array $fields):array
    {
        $source=$previous['attributes']??[];
        if(($previous['fastListing']??null)!==true||empty($previous['_hbIssue'])||!empty($previous['_hbDenied'])||
            !self::validReceipt($receipt)||!is_string($previous['catalogSku']??null)||
            ($source['merchantSku']??null)!==($card['sku']??null)||($source['Barcode']??null)!==$barcode||
            (!empty($card['barcode'])&&$card['barcode']!==$barcode)||!preg_match('/^[a-zA-Z0-9._-]{1,40}$/D',$barcode))
            throw new \DomainException('Önceki katalog yanıtı bu ürünün barkodu ve satıcı koduyla uyuşmuyor.');
        // Use the original merchant barcode. It must never be padded or advertised as a GTIN.
        $card['barcode']=$barcode;
        $item=self::build($card,$draft,$fields['warranty']??null,$fields['weight']??null,$fields['images']??null);
        foreach(['merchantSku','Barcode','UrunAdi','stock','price'] as $name){
            if(($source[$name]??null)!==$item['attributes'][$name])throw new \DomainException('İlanın kimliği, başlığı, adedi veya fiyatı değişti. Kaynağı kontrol edin.');
        }
        $item['_hbRejectedOffer']=['receipt'=>$receipt,'requestSku'=>self::requestSku($previous),
            'catalogSku'=>$previous['catalogSku'],'previous'=>$previous['_hbPrevious']??null];
        return $item;
    }

    private static function build(array $card,array $draft,mixed $warranty,mixed $weight,mixed $images):array
    {
        $sku=StockGatewayReceipt::code($card['sku']??null);
        $barcode=$card['barcode']??null;
        $category=$draft['categoryId']??null;
        $quantity=$draft['quantity']??null;
        $price=$draft['priceCents']??null;
        $vat=$draft['vatRate']??null;
        if(!preg_match('/^[A-Z0-9._-]{1,100}$/D',$sku)||
            !is_string($category)||!preg_match('/^[1-9][0-9]{0,9}$/D',$category)||!is_int($quantity)||$quantity<0||
            !is_int($price)||$price<=0||!is_int($vat)||$vat<0||$vat>100||($warranty!==null&&(!is_int($warranty)||$warranty<0||$warranty>240))||
            ($weight!==null&&(!(is_float($weight)||is_int($weight))||!is_finite((float)$weight)||$weight<=0||$weight>300)))
            throw new \InvalidArgumentException('Hepsiburada stok kodu, barkod, kategori, stok, fiyat, KDV, garanti ve desi değerini kontrol edin.');
        $attributes=[
            'merchantSku'=>$sku,'Barcode'=>$barcode,'UrunAdi'=>$draft['title']??'','UrunAciklamasi'=>$draft['description']??'',
            'Marka'=>$draft['brandId']??'',...($warranty===null?[]:['GarantiSuresi'=>$warranty]),
            ...($weight===null?[]:['kg'=>(string)$weight]),'tax_vat_rate'=>(string)$vat,
            'price'=>number_format($price/100,2,',',''),'stock'=>(string)$quantity,
        ];
        foreach(['UrunAdi','UrunAciklamasi','Marka'] as $name){
            if(!is_string($attributes[$name])||trim($attributes[$name])==='')
                throw new \InvalidArgumentException('Hepsiburada başlık, marka adı ve açıklama zorunludur.');
        }
        foreach(TrendyolListingPayload::images($images) as $index=>$image)$attributes['Image'.($index+1)]=$image['url'];
        foreach($draft['attributes']??[] as $extra){
            $name=$extra['name']??null;
            $value=$extra['value']??null;
            if(!is_string($name)||!preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,119}$/D',$name)||!is_string($value)||
                trim($value)===''||in_array(strtolower($name),['kg','garantisuresi'],true)||array_key_exists($name,$attributes)||preg_match('/^(?:Image\d+|Video\d+|VaryantGroupID)$/iD',$name))
                throw new \InvalidArgumentException('Hepsiburada kategori özellik kodlarını ve değerlerini kontrol edin.');
            $attributes[$name]=$value;
        }
        $shipping=[];
        $seller=$draft['sellerFields']??[];
        $video=$seller['videoUrl']??'';
        if($video!==''){
            if(!is_string($video)||!InventoryImageCandidates::valid($video)||str_contains($video,'\\')||
                !preg_match('/\.mp4$/iD',(string)parse_url($video,PHP_URL_PATH)))
                throw new \InvalidArgumentException('Hepsiburada için HTTPS adresli bir MP4 video girin.');
            $attributes['Video1']=$video;
        }
        $days=$seller['dispatchDays']??'';
        if($days!==''){
            if(!is_string($days)||!ctype_digit($days)||(int)$days>30)
                throw new \InvalidArgumentException('Hepsiburada kargo süresini 0 ile 30 gün arasında girin.');
            $shipping['dispatchTime']=(int)$days;
        }
        foreach(['dispatchAddress'=>'shippingAddressLabel','returnAddress'=>'claimAddressLabel','deliveryProfile'=>'shippingProfileName'] as $from=>$to){
            $value=$seller[$from]??'';
            if($value!=='')$shipping[$to]=InventoryProductConfiguration::text($value,250);
        }
        return ['categoryId'=>(int)$category,'attributes'=>$attributes,...($shipping?['shipping'=>$shipping]:[])];
    }

    public function submit(array $config,array $item,int $deadline):string
    {
        [$base,$merchant,$headers,$listingBase]=$this->connection($config);
        $attributes=$item['attributes'];
        $sku=$attributes['merchantSku'];
        $listingPath=$listingBase.'/listings/merchantid/'.$merchant;
        if(empty($item['fastListing'])&&$this->listingsBySku($listingPath,$headers,$sku,$deadline))
            throw new \DomainException('Bu stok koduyla Hepsiburada mağazasında ilan bulunuyor.');
        if(($item['fastListing']??false)===true){
            $code=$item['catalogSku']??'';
            if(!is_string($code)||!preg_match('/^HB[A-Z0-9]{6,30}$/D',$code)||
                !preg_match('/^[A-Z0-9._-]{1,100}$/D',$sku)||trim($attributes['UrunAdi']??'')===''||
                !preg_match('/^[1-9][0-9]{0,7}$/D',$attributes['stock']??'')||
                !preg_match('/^(?:0|[1-9][0-9]{0,8}),[0-9]{2}$/D',$attributes['price']??'')||$attributes['price']==='0,00')
                throw new \DomainException('Hepsiburada katalog ürünü, kod, fiyat veya stok geçersiz.');
            $requestSku=self::requestSku($item);
            if(!preg_match('/^HB[A-Z0-9]{6,30}$/D',$requestSku))throw new \DomainException('Katalog kodu geçersiz.');
            $previous=$item['_hbPrevious']??null;
            if(isset($previous['requestSku'])){
                $last=$this->result($config,$previous['receipt'],$item,$deadline);
                $attempt=['fastListing'=>true,'catalogSku'=>$previous['requestSku']];
                if($last===null||$requestSku===$previous['requestSku']||!self::productMissing($last,$attempt))
                    throw new \DomainException('Önceki katalog reddi doğrulanamadı. Yeni istek gönderilmedi.');
            }
            // A seller can already carry this variant under a different merchant SKU.
            if($this->scanListings($listingPath,$headers,$sku,$deadline,[$code,$requestSku]))
                throw new \DomainException('Bu stok veya katalog kodu Hepsiburada mağazasında zaten kayıtlı.');
            $this->requireNewCatalogItem($base,$merchant,$headers,$sku,$attributes['Barcode'],$deadline,$code,$requestSku);
            $result=$this->http->request('POST',$base.'/products/fastlisting',$headers,[[
                'merchant'=>$merchant,'merchantSku'=>$sku,'productName'=>$attributes['UrunAdi'],
                'hbSku'=>$requestSku,'stock'=>$attributes['stock'],'price'=>$attributes['price'],
            ]],$deadline,true);
        }else{
            $prior=$item['_hbRejectedOffer']??null;
            if($prior!==null){
                $last=$this->result($config,$prior['receipt'],$item,$deadline);
                if(!$last||!self::productMissing($last,['fastListing'=>true,'catalogSku'=>$prior['requestSku']]))
                    throw new \DomainException('Katalog reddi doğrulanamadı. Yeni ürün gönderilmedi.');
                if($this->scanListings($listingPath,$headers,$sku,$deadline,[$prior['catalogSku'],$prior['requestSku']]))
                    throw new \DomainException('Mağazada bu katalog koduyla bir ilan zaten var.');
            }
            $this->requireNewCatalogItem($base,$merchant,$headers,$sku,$attributes['Barcode'],$deadline,$prior['catalogSku']??null,$prior['requestSku']??null);
            $rules=$this->http->request('GET',$base.'/categories/'.$item['categoryId'].'/attributes?version=2',$headers,null,$deadline);
            $this->requireAttributes($rules,$attributes);
            $file=[['categoryId'=>$item['categoryId'],'merchant'=>$merchant,'attributes'=>$attributes]];
            $result=$this->http->jsonFile($base.'/products/import?version=1',$headers,$file,$deadline);
        }
        if(($result['success']??null)===false)throw new \DomainException('Hepsiburada ürün dosyasını reddetti.');
        $data=$result['data']??null;
        $receipt=is_string($data)?$data:($data['trackingId']??$result['trackingId']??null);
        if(is_array($data)&&array_is_list($data)&&count($data)===1)$receipt=$data[0]['trackingId']??$receipt;
        if(($result['success']??null)!==true||($result['code']??null)!==0||!self::validReceipt($receipt))
            throw new MarketplaceStockFailure(uncertain:true);
        return $receipt;
    }

    public function review(array $config,string $receipt,string $barcode,int $deadline,array $item):string
    {
        return $this->reviewCatalog($config,$receipt,$barcode,$deadline,$item)['state'];
    }

    public function reviewCatalog(array $config,string $receipt,string $barcode,int $deadline,array $item):array
    {
        $this->issue=null;
        if($barcode!==$item['attributes']['Barcode'])throw new MarketplaceStockFailure();
        $row=$this->result($config,$receipt,$item,$deadline);
        if($row===null)return ['state'=>'waiting'];
        if(self::productMissing($row,$item))
            $this->issue='Hepsiburada bu katalog koduyla ürün bulamadı. Güncel ürün kodunu kontrol edin.';
        $import=$row['importStatus']??null;
        $status=self::productStatus($row['productStatus']??null);
        if($import==='FAILED'||in_array($status,['MISSING_INFO','REJECTED'],true)){
            if(!$this->issue&&!isset($item['fastListing'])){
                $this->issue='Hepsiburada ürün başvurusunu reddetti. Kategori ve ürün bilgilerini kontrol edin.';
                foreach($row['importMessages']??[] as $error){
                    if(($error['severity']??null)!=='ERROR'||!is_string($error['message']??null))continue;
                    $message=trim(strip_tags($error['message']));
                    if($message!==''&&!preg_match('/token|key|secret|authorization|password|https?:/i',$message))
                        $this->issue=mb_substr($message,0,300);
                    break;
                }
            }
            return ['state'=>'rejected'];
        }
        if($import==='PROCESSING')return ['state'=>'waiting'];
        if($import!=='SUCCESS')throw new MarketplaceStockFailure();
        // A successful import under catalog review proves submission only. The listing still needs a live read.
        if(empty($item['fastListing'])&&in_array($status,['WAITING','MATCHED_WITH_STAGED'],true)&&
            ($row['barcode']??null)===$barcode&&$barcode!==''&&($row['importMessages']??null)===[]){
            $review=['state'=>'waiting','acceptedReceipt'=>$receipt];
            if($status==='MATCHED_WITH_STAGED')$review['staged']=true;
            $candidate=$this->validationCandidate($config,$receipt,$row['merchantSku'],$barcode,$status,$deadline);
            $images=self::imageFields($candidate['validationResults']??null);
            if($images!==null)$review['validationImages']=$images;
            if($status==='MATCHED_WITH_STAGED'&&$this->verifiedStagedSale($config,$row,$candidate,$item,$deadline))
                return ['state'=>'approved','catalogSku'=>$row['hbSku']];
            return $review;
        }
        if($status==='PRE_MATCHED')return ['state'=>'action_required'];
        if($status!=='MATCHED')return ['state'=>'waiting'];
        $hbSku=$row['hbSku']??null;
        if(!empty($item['fastListing'])){
            if(!in_array($hbSku,[$item['catalogSku'],self::requestSku($item)],true))throw new MarketplaceStockFailure();
            // Listing responses must always identify the confirmed sellable variant.
            $hbSku=$item['catalogSku'];
        }elseif(($row['barcode']??null)!==$barcode||$barcode===''||($item['catalogSku']??$hbSku)!==$hbSku)
            throw new MarketplaceStockFailure();
        if(!self::validReceipt($hbSku))throw new MarketplaceStockFailure();
        [$path,$headers]=$this->listingConnection($config);
        $attributes=$item['attributes'];
        $listing=$this->exactListing($path,$headers,$attributes['merchantSku'],$hbSku,$deadline);
        if($listing===null)return ['state'=>'waiting'];
        if(!self::matchesSale($listing,$attributes,$config))
            return ['state'=>'waiting','catalogSku'=>$hbSku];
        $shippingPending=!empty($item['shipping'])&&!self::matchesShipping($listing,$item['shipping']);
        return ['state'=>$shippingPending?'shipping_required':'approved','catalogSku'=>$hbSku];
    }

    private static function productStatus(mixed $value):string
    {
        if(!is_string($value))return '';
        $status=strtoupper(strtr(trim($value),['İ'=>'I','ı'=>'I','Ş'=>'S','ş'=>'S','Ü'=>'U','ü'=>'U','Ö'=>'O','ö'=>'O']));
        return match($status){
            'INCELENECEK'=>'WAITING',
            'ON KATALOG ESLESEN'=>'MATCHED_WITH_STAGED',
            'ESLESEN'=>'PRE_MATCHED',
            'SATISA HAZIR'=>'MATCHED',
            'URUN BILGILERI EKSIK'=>'MISSING_INFO',
            default=>$status,
        };
    }

    private static function matchesSale(array $listing,array $attributes,array $config):bool
    {
        $stock=$attributes['stock']??null;
        $price=MarketplacePrice::cents(str_replace(',','.',(string)($attributes['price']??'')));
        return is_string($stock)&&preg_match('/^[1-9][0-9]*$/D',$stock)===1&&($listing['availableStock']??null)===(int)$stock&&
            $price!==null&&$price>0&&MarketplacePrice::cents($listing['price']??null)===$price&&
            ($listing['merchantId']??$config['merchantId'])===$config['merchantId']&&
            ($listing['barcode']??$attributes['Barcode'])===$attributes['Barcode']&&
            InventorySaleStatus::fromSource('hepsiburada',$listing)===true;
    }

    /** Staging is not a sale. Read only the exact seller offer and never schedule writes on a staged match. */
    private function verifiedStagedSale(array $config,array $row,?array $candidate,array $item,int $deadline):bool
    {
        $hbSku=$row['hbSku']??null;
        if(!is_string($hbSku)||!preg_match('/^HB[A-Z0-9]{6,30}$/D',$hbSku)||($item['catalogSku']??$hbSku)!==$hbSku||
            ($candidate['hbSku']??null)!==$hbSku||($candidate['validationResults']??null)!==[])return false;
        try{
            [$path,$headers]=$this->listingConnection($config);
            $sku=$item['attributes']['merchantSku'];
            $query=http_build_query(['merchantSkuList'=>$sku,'offset'=>0,'limit'=>100]);
            $response=$this->http->request('GET',$path.'?'.$query,$headers,null,min($deadline,time()+5));
            $rows=$this->listingRows($response);
            return ($response['totalCount']??1)===1&&count($rows)===1&&$rows[0]['merchantSku']===$sku&&
                ($rows[0]['hepsiburadaSku']??null)===$hbSku&&self::matchesSale($rows[0],$item['attributes'],$config)&&
                self::matchesShipping($rows[0],$item['shipping']??[]);
        }catch(MarketplaceStockFailure){
            return false;
        }
    }

    /** A failed advisory read must never undo an accepted receipt. */
    private function validationCandidate(array $config,string $receipt,string $sku,string $barcode,string $status,int $deadline):?array
    {
        try{
            [$base,$merchant,$headers]=$this->connection($config);
            $deadline=min($deadline,time()+5);
            for($page=0;$page<10;$page++){
                $query=['merchantId'=>$merchant,'productStatus'=>$status,'version'=>1,'page'=>$page,'size'=>100];
                $url=$base.'/products/products-by-merchant-and-status?'.http_build_query($query);
                $response=$this->http->request('GET',$url,$headers,null,$deadline);
                $rows=$this->rows($response);
                $match=null;
                foreach($rows as $candidate){
                    if(($candidate['merchantSku']??null)!==$sku||($candidate['barcode']??null)!==$barcode||
                        ($candidate['merchant']??$merchant)!==$merchant||($candidate['trackingId']??$receipt)!==$receipt)continue;
                    if($match!==null)return null;
                    $match=$candidate;
                }
                if($match!==null)return $match;
                if(($response['last']??null)!==false||!in_array($response['number']??null,[$page,(string)$page],true))break;
            }
        }catch(\Throwable){
            return null;
        }
        return null;
    }

    private static function imageFields(mixed $results):?array
    {
        if(!is_array($results)||!array_is_list($results))return null;
        $images=[];
        foreach($results as $result){
            $field=$result['attributeName']??null;
            if(!is_string($field))return null;
            if(preg_match('/^Image([1-8])$/D',$field,$match))$images[(int)$match[1]]=true;
        }
        ksort($images);
        return array_keys($images);
    }

    public function submitShipping(array $config,array $item,int $deadline):?string
    {
        [$path,$headers]=$this->listingConnection($config);
        $sku=$item['attributes']['merchantSku'];
        $hbSku=$item['catalogSku'];
        $shipping=$item['shipping']??[];
        $listing=$this->exactListing($path,$headers,$sku,$hbSku,$deadline);
        if($listing===null||!self::matchesSale($listing,$item['attributes'],$config))
            throw new MarketplaceStockFailure(retryable:true);
        if(self::matchesShipping($listing,$shipping))return null;
        $response=$this->http->request('POST',$path.'/shipping-info-uploads',$headers,
            [['hepsiburadaSku'=>$hbSku,'merchantSku'=>$sku,...$shipping]],$deadline,true);
        if(!self::validReceipt($response['id']??null))throw new MarketplaceStockFailure(uncertain:true);
        return $response['id'];
    }

    public function reviewShipping(array $config,array $item,int $deadline):string
    {
        [$path,$headers]=$this->listingConnection($config);
        $shipping=$item['shipping']??[];
        $receipt=$item['shippingReceipt']??null;
        if($receipt!==null){
            if(!self::validReceipt($receipt))throw new MarketplaceStockFailure();
            $result=$this->http->request('GET',$path.'/shipping-info-uploads/id/'.rawurlencode($receipt),$headers,null,$deadline);
            if(($result['id']??null)!==$receipt)throw new MarketplaceStockFailure();
            $status=$result['status']??null;
            if(in_array($status,['Ready','InProgress','PROCESSING'],true))return 'shipping_waiting';
            if(in_array($status,['FAILED','COMPLETED_WITH_ERRORS'],true)||!empty($result['errors']))return 'shipping_rejected';
            if(!in_array($status,['Done','COMPLETED'],true))throw new MarketplaceStockFailure();
        }
        $listing=$this->exactListing($path,$headers,$item['attributes']['merchantSku'],$item['catalogSku'],$deadline);
        return $listing!==null&&self::matchesSale($listing,$item['attributes'],$config)&&
            self::matchesShipping($listing,$shipping)?'approved':'shipping_waiting';
    }

    private function listingConnection(array $config):array
    {
        [,$merchant,$headers,$base]=$this->connection($config);
        return [$base.'/listings/merchantid/'.$merchant,$headers];
    }

    private function exactListing(string $path,array $headers,string $sku,string $hbSku,int $deadline):?array
    {
        $rows=$this->listingsBySku($path,$headers,$sku,$deadline);
        if($rows===[])return null;
        if(count($rows)!==1||$rows[0]['merchantSku']!==$sku||($rows[0]['hepsiburadaSku']??null)!==$hbSku)
            throw new MarketplaceStockFailure();
        return $rows[0];
    }

    private static function matchesShipping(array $listing,array $expected):bool
    {
        foreach($expected as $name=>$value){
            $actual=$listing[$name]??$listing[ucfirst($name)]??null;
            if($name==='dispatchTime'&&is_string($actual)&&ctype_digit($actual))$actual=(int)$actual;
            if($actual!==$value)return false;
        }
        return true;
    }

    public function matchDetails(array $config,string $receipt,array $item,int $deadline):array
    {
        $row=$this->result($config,$receipt,$item,$deadline);
        if(self::productStatus($row['productStatus']??null)!=='PRE_MATCHED'||($row['importStatus']??null)!=='SUCCESS')
            throw new \DomainException('Hepsiburada eşleşmesi artık onay beklemiyor. Durumu yenileyin.');
        [$base,$merchant,$headers]=$this->connection($config);
        $path=$base.'/products/products-by-merchant-and-status';
        $sku=$item['attributes']['merchantSku'];$barcode=$item['attributes']['Barcode'];
        for($page=0;$page<10;$page++){
            $query=['merchantId'=>$merchant,'productStatus'=>'PRE_MATCHED','version'=>1,'page'=>$page,'size'=>100];
            $response=$this->http->request('GET',$path.'?'.http_build_query($query),$headers,null,$deadline);
            foreach($this->rows($response) as $candidate){
                if(($candidate['merchantSku']??null)!==$sku)continue;
                $hbSku=$candidate['hbSku']??null;
                $catalog=$candidate['matchedHbProductInfo']??$row['matchedHbProductInfo']??$candidate;
                $name=$catalog['productName']??$catalog['name']??$candidate['productName']??null;
                $brand=$catalog['brand']??$catalog['brandName']??$candidate['brand']??null;
                if(!is_array($catalog)||!is_string($hbSku)||trim($hbSku)===''||$hbSku!==($row['hbSku']??null)||
                    ($candidate['merchant']??$merchant)!==$merchant||($candidate['barcode']??null)!==$barcode||
                    ($row['barcode']??$barcode)!==$barcode||($catalog['hbSku']??$hbSku)!==$hbSku||
                    ($catalog['barcode']??$barcode)!==$barcode||!is_string($name)||trim($name)===''||
                    !is_string($brand)||trim($brand)==='')
                    throw new \DomainException('Hepsiburada eşleşmesinin barkodu, ürün adı ve markası birlikte doğrulanamadı.');
                $attributes=$item['attributes'];
                $details=['barcode'=>$barcode,'name'=>$name,'brand'=>$brand,'catalogCode'=>$hbSku,
                    'merchantProduct'=>[
                        'sku'=>$sku,'barcode'=>$barcode,'name'=>$attributes['UrunAdi']??null,'brand'=>$attributes['Marka']??null,
                        'image'=>InventoryImageCandidates::extract(['image'=>$attributes['Image1']??null],1)[0]??null,
                    ],
                    'catalogProduct'=>[
                        'sku'=>$hbSku,'barcode'=>$barcode,'name'=>$name,'brand'=>$brand,
                        'image'=>InventoryImageCandidates::extract($catalog,1)[0]??null,
                    ],
                ];
                $details['fingerprint']=hash('sha256',json_encode([$merchant,$receipt,$sku,$details],JSON_THROW_ON_ERROR));
                return $details;
            }
            if(($response['last']??null)!==false)break;
        }
        throw new \DomainException('Hepsiburada eşleşen ürün bilgilerini henüz iletmedi.');
    }

    public function approveMatch(array $config,string $receipt,array $item,string $fingerprint,int $deadline):void
    {
        $match=$this->matchDetails($config,$receipt,$item,$deadline);
        if(!hash_equals($match['fingerprint'],$fingerprint))
            throw new \DomainException('Hepsiburada katalog ürünü değişti. Eşleşmeyi tekrar inceleyin.');
        [$base,$merchant,$headers]=$this->connection($config);
        $data=$this->http->request('POST',$base.'/products/approve-prematch',$headers,
            [['merchant'=>$merchant,'merchantSkuList'=>[$item['attributes']['merchantSku']]]],$deadline,true);
        if(($data['success']??null)!==true||($data['code']??null)!==0)throw new MarketplaceStockFailure(uncertain:true);
    }

    private function result(array $config,string $receipt,array $item,int $deadline):?array
    {
        if(!self::validReceipt($receipt))throw new MarketplaceStockFailure();
        [$base,$merchant,$headers]=$this->connection($config);
        $response=$this->http->request('GET',$base.'/products/status/'.rawurlencode($receipt).'?version=1&page=0&size=10',$headers,null,$deadline);
        $rows=$this->rows($response);
        if($rows===[])return null;
        if(count($rows)!==1||($rows[0]['merchant']??null)!==$merchant||
            ($rows[0]['merchantSku']??null)!==$item['attributes']['merchantSku'])throw new MarketplaceStockFailure();
        return $rows[0];
    }

    private function listingsBySku(string $path,array $headers,string $sku,int $deadline):array
    {
        try{
            $response=$this->http->request('GET',$path.'?'.http_build_query([
                'merchantSkuList'=>$sku,'offset'=>0,'limit'=>100,
            ]),$headers,null,$deadline);
            return $this->listingRows($response);
        }catch(MarketplaceStockFailure $error){
            if($error->httpStatus!==404)throw $error;
        }

        return $this->scanListings($path,$headers,$sku,$deadline);
    }

    private function scanListings(string $path,array $headers,string $sku,int $deadline,array $catalogCodes=[]):array
    {
        $expected=null;
        $seen=[];
        for($offset=0;$offset<2000;){
            $response=$this->http->request('GET',$path.'?offset='.$offset.'&limit=100',$headers,null,$deadline);
            $rows=$this->listingRows($response);
            $expected??=$response['totalCount']??null;
            if(!is_int($expected)||($response['totalCount']??null)!==$expected)break;
            foreach($rows as $row){
                $code=strtoupper(trim((string)($row['hepsiburadaSku']??'')));
                if($catalogCodes!==[]&&$code==='')throw new MarketplaceStockFailure();
                if($catalogCodes!==[]&&(strcasecmp(trim($row['merchantSku']),$sku)===0||in_array($code,$catalogCodes,true)))return [$row];
                $key=$row['merchantSku']."\0".$code;
                if(isset($seen[$key]))throw new MarketplaceStockFailure();
                $seen[$key]=true;
            }
            if($catalogCodes===[]){
                $matches=array_values(array_filter($rows,static fn($row)=>$row['merchantSku']===$sku));
                if($matches!==[])return $matches;
            }
            $offset+=count($rows);
            $total=$response['totalCount']??null;
            if(!is_int($total)||$total<$offset)break;
            if($offset===$total)return [];
            if($rows===[])break;
        }
        throw new \DomainException('Hepsiburada mağaza ilanları eksiksiz taranamadı.');
    }

    private function listingRows(array $response):array
    {
        $rows=$response['listings']??null;
        if(!is_array($rows)||!array_is_list($rows))throw new MarketplaceStockFailure();
        foreach($rows as $row)
            if(!is_array($row)||!is_string($row['merchantSku']??null))throw new MarketplaceStockFailure();
        return $rows;
    }

    private function requireNewCatalogItem(string $base,string $merchant,array $headers,string $sku,string $barcode,int $deadline,?string $catalogSku=null,?string $requestSku=null):void
    {
        $path=$base.'/products/all-products-of-merchant/'.$merchant;
        for($page=0;$page<20;$page++){
            $data=$this->http->request('GET',$path.'?'.http_build_query(['page'=>$page,'size'=>100]),$headers,null,$deadline);
            foreach($this->rows($data) as $row){
                if(strcasecmp(trim((string)($row['merchantSku']??'')),$sku)===0||($row['barcode']??null)===$barcode||
                    ($catalogSku!==null&&in_array($row['hbSku']??'',[$catalogSku,$requestSku],true)))
                    throw new \DomainException('Bu barkod veya stok kodu Hepsiburada mağazasının ürün kataloğunda kayıtlı.');
            }
            if(($data['last']??null)===true)return;
            if(($data['last']??null)!==false||(int)($data['number']??-1)!==$page||!$data['data'])break;
        }
        throw new \DomainException('Hepsiburada mağaza kataloğu eksiksiz taranamadı.');
    }

    public function categoryFields(array $config,string $code,int $deadline):array
    {
        if(!preg_match('/^[1-9][0-9]{0,9}$/D',$code))throw new \InvalidArgumentException('Hepsiburada kategori kodu geçersiz.');
        [$base,,$headers]=$this->connection($config,true);
        $response=$this->http->request('GET',$base.'/categories/'.$code.'/attributes?version=2',$headers,null,$deadline);
        $rules=$this->allRules($response);
        $standard=['merchantSku','Barcode','UrunAdi','UrunAciklamasi','Marka','GarantiSuresi','kg','tax_vat_rate','price','stock'];
        return array_values(array_filter($rules,static fn(array $rule):bool=>!in_array($rule['id'],$standard,true)&&
            !preg_match('/^(?:Image\d+|Video\d+|VaryantGroupID)$/iD',$rule['id'])));
    }

    private function requireAttributes(array $response,array $attributes):void
    {
        foreach($this->allRules($response) as $rule){
            if($rule['mandatory']&&!isset($attributes[$rule['id']]))
                throw new \DomainException('Zorunlu Hepsiburada alanı eksik. '.($rule['name']??$rule['id']));
        }
    }

    private function allRules(array $response):array
    {
        $rules=$this->rules($response);
        foreach(['baseAttributes','variantAttributes'] as $section){
            $extra=$response['data'][$section]??[];
            if(!is_array($extra)||!array_is_list($extra))throw new MarketplaceStockFailure();
            foreach($extra as $row){
                if(!is_string($row['id']??null)||!is_bool($row['mandatory']??null))throw new MarketplaceStockFailure();
                $rules[]=$row;
            }
        }
        return $rules;
    }

    private function rules(array $response):array
    {
        $rules=$response['data']['attributes']??null;
        if(($response['success']??null)!==true||!is_array($rules)||!array_is_list($rules))
            throw new MarketplaceStockFailure();
        foreach($rules as $rule){
            if(!is_string($rule['id']??null)||!is_bool($rule['mandatory']??null))throw new MarketplaceStockFailure();
        }
        return $rules;
    }

    private function rows(array $response):array
    {
        $data=$response['data']??null;
        if(($response['success']??null)!==true||($response['code']??null)!==0||!is_array($data)||!array_is_list($data))
            throw new MarketplaceStockFailure();
        return $data;
    }

    private function connection(array $config,bool $metadataOnly=false):array
    {
        $environment=HepsiburadaEnvironment::tryFrom($config['environment']??'production');
        if(empty($config['enabled'])||(!$metadataOnly&&($config['_publicationApproved']??null)!==true)||$environment===null)
            throw new \DomainException('Hepsiburada katalog bağlantısı ve ilan gönderim onayı doğrulanamadı.');
        $creds=HepsiburadaCredentials::fromArray($config);
        $sandbox=$environment===HepsiburadaEnvironment::Sandbox;
        $headers=['Authorization: Basic '.base64_encode($creds->username.':'.$creds->serviceKey),'User-Agent: '.$creds->userAgent];
        return [
            $sandbox?'https://mpop-sit.hepsiburada.com/product/api':'https://mpop.hepsiburada.com/product/api',
            $creds->merchantId,$headers,
            $environment->listingOrigin(),
        ];
    }

    private static function validReceipt(mixed $id):bool
    {
        return is_string($id)&&preg_match('/^[A-Za-z0-9-]{1,100}$/D',$id)===1;
    }
}

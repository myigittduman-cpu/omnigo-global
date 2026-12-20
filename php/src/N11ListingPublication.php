<?php
declare(strict_types=1);
namespace Omnigo;

/** Uses the n11 seller's direct catalog API and confirms the result by reading the listing. */
final class N11ListingPublication
{
    private const BASE='https://api.n11.com/';
    private const PAGE_SIZE=250;
    private StockGatewayHttp $http;
    public function __construct(?\Closure $transport=null,private ?\Closure $catalogTransport=null){$this->http=new StockGatewayHttp($transport);}

    public static function validBarcode(string $value):bool
    {
        return InventoryCatalog::validGtin($value)||
            preg_match('/\A(?=.*[A-Za-zÇĞİÖŞÜçğıöşü])[A-Za-zÇĞİÖŞÜçğıöşü0-9._-]{1,40}\z/u',$value)===1;
    }

    public static function queueKey(array $item):string
    {
        // A private key for barcode-free products must never reach the marketplace.
        return $item['barcode']??'sku#'.substr(hash('sha256',$item['stockCode']),0,36);
    }

    public static function payload(array $card,array $draft,mixed $days,mixed $images):array
    {
        $sku=StockGatewayReceipt::code($card['sku']??null);
        $barcode=$card['barcode']??'';
        $category=self::id($draft['categoryId']??null);
        $title=$draft['title']??'';$description=$draft['description']??'';
        $quantity=$draft['quantity']??null;$price=$draft['priceCents']??null;$tax=$draft['vatRate']??null;
        $seller=$draft['sellerFields']??[];
        $secondary=($seller['shippingChoice']??'Birincil şablon')==='İkinci şablon';
        $shipping=$secondary?($seller['secondShippingTemplate']??''):($draft['shippingTemplate']??'');
        $catalogRaw=$seller['catalogId']??'';
        $catalog=self::id($catalogRaw);
        if(!in_array($catalogRaw,['','0'],true)&&$catalog===null)throw new \InvalidArgumentException('n11 katalog ID sayısal olmalıdır.');
        $sellerBarcode=$draft['submissionFields']['n11Barcode']??'';
        if($catalog!==null&&(!is_string($barcode)||!InventoryCatalog::validGtin($barcode)))
            throw new \InvalidArgumentException('n11 katalog eşleştirmesi için stok kartında geçerli GTIN gerekiyor.');
        if($catalog===null&&$sellerBarcode!=='')$barcode=$sellerBarcode;
        if(!is_string($barcode)||($barcode!==''&&!self::validBarcode($barcode)))
            throw new \InvalidArgumentException('n11 satıcı barkodunu kontrol edin.');
        // A verified catalogue supplies the title, attributes and gallery itself.
        if(!$category||($catalog===null&&(!is_string($title)||mb_strlen(trim($title))<15||mb_strlen($title)>255))||
            !is_string($description)||trim($description)===''||!is_string($shipping)||trim($shipping)===''||
            !is_int($quantity)||$quantity<0||$quantity>999999||!is_int($price)||$price<=0||
            !in_array($tax,[0,1,10,20],true)||!is_int($days)||$days<0||$days>30)
            throw new \InvalidArgumentException('n11 başlığı, barkodu, kategori kodu, açıklaması, kargo şablonu, hazırlık süresi, fiyat, stok ve KDV bilgilerini kontrol edin.');
        $attributes=[];
        foreach($catalog===null?($draft['attributes']??[]):[] as $attribute){
            $id=self::id($attribute['name']??null);
            if(!$id||isset($attributes[$id]))throw new \InvalidArgumentException('n11 özellikleri için benzersiz sayısal kodlar girin.');
            $value=$attribute['value']??null;
            if(!is_int($value)&&(!is_string($value)||trim($value)===''))
                throw new \InvalidArgumentException('n11 kategori özelliğine bir değer girin: '.$id);
            $attributes[$id]=$value;
        }
        $images=$catalog===null?TrendyolListingPayload::images($images,10):[];
        $finalPrice=self::discountedPrice($price,$draft['n11Discount']??[]);
        $maximum=$seller['maxUnits']??'';
        return ['stockCode'=>$sku,...($barcode!==''?['barcode'=>$barcode]:[]),'categoryId'=>$category,'title'=>$title,'description'=>$description,
            'currencyType'=>'TL','productMainId'=>($seller['modelCode']??'')?:$sku,'shipmentTemplate'=>$shipping,'preparingDay'=>$days,'quantity'=>$quantity,
            'salePrice'=>$finalPrice/100,'listPrice'=>$price/100,'vatRate'=>$tax,
            ...($catalog!==null?['catalogId'=>$catalog]:[]),
            'verifyOffer'=>true,
            ...($maximum!==''&&(int)$maximum>0?['maxPurchaseQuantity'=>(int)$maximum]:[]),
            'images'=>array_map(static fn($image,$order)=>$image+['order'=>$order],$images,array_keys($images)),
            'attributes'=>$attributes];
    }

    public static function discountedPrice(int $listPrice,array $discount):int
    {
        $value=$discount['value']??0;
        $price=match($discount['type']??'none'){
            'none'=>$listPrice,
            'amount'=>$listPrice-$value,
            'percent'=>intdiv($listPrice*(10000-$value)+5000,10000),
            'sale_price'=>$value,
            default=>throw new \InvalidArgumentException('n11 indirim türünü kontrol edin.')
        };
        if($price<=0||$price>$listPrice)
            throw new \InvalidArgumentException('İndirimli n11 fiyatı sıfırdan büyük ve liste fiyatını aşmayacak şekilde girilmeli.');
        return $price;
    }

    public function catalogMatches(array $configuration,string $barcode,int $deadline):array
    {
        $this->connection($configuration,true);
        return (new N11PublicationCatalog($this->catalogTransport))->find(N11Credentials::fromArray($configuration),$barcode,$deadline);
    }

    public function submit(array $configuration,array $item,int $deadline):string
    {
        [$seller,$headers]=$this->connection($configuration);
        if(!isset($item['catalogId'])){
            $images=$item['images']??null;
            if(!is_array($images)||!array_is_list($images)||!$images)
                throw new \DomainException('n11 ürün görselleri eksik.');
            $ordered=TrendyolListingPayload::images(array_column($images,'url'),10);
            if(count($images)!==count($ordered))throw new \DomainException('n11 ürün görselleri eksik veya tekrarlı.');
            foreach($ordered as $index=>$image){
                if(($images[$index]['order']??null)!==$index||$images[$index]['url']!==$image['url'])
                    throw new \DomainException('n11 ürün görsellerinin sırası doğrulanamadı.');
            }
        }
        if($this->query($headers,['stockCode'=>$item['stockCode']],0,$deadline)['totalElements']!==0)
            throw new \DomainException('Bu stok kodu seçili n11 mağazasında zaten kayıtlı.');
        if(isset($item['barcode']))$this->requireNewBarcode($headers,$seller,$item['barcode'],$deadline,$item['catalogId']??null);
        unset($item['verifyOffer'],$item['_n11Review']);
        if(isset($item['catalogId'])){
            $matches=array_column($this->catalogMatches($configuration,$item['barcode'],$deadline),null,'id');
            $matched=$matches[(string)$item['catalogId']]??null;
            if($matched===null||$matched['categoryId']!==(string)$item['categoryId'])
                throw new \DomainException('n11 katalog ID’si stok kartının barkodu ve seçilen kategoriyle doğrulanamadı.');
            unset($item['title'],$item['attributes'],$item['images']);
        }else $item['attributes']=$this->attributes($headers,$item['categoryId'],$item['attributes'],$deadline);
        $data=$this->http->request('POST',self::BASE.'ms/product/tasks/product-create',$headers,
            ['payload'=>['integrator'=>N11StockGateway::INTEGRATOR,'skus'=>[$item]]],$deadline,true);
        if(($data['type']??null)==='PRODUCT_CREATE'&&($data['status']??null)==='REJECT')
            throw new \DomainException('n11 ilan gönderimini reddetti.');
        $id=self::id($data['id']??null);
        if(($data['type']??null)!=='PRODUCT_CREATE'||($data['status']??null)!=='IN_QUEUE'||!$id)
            throw new MarketplaceStockFailure(uncertain:true);
        return (string)$id;
    }

    public function review(array $configuration,string $receipt,string $barcode,int $deadline,array $payload):string
    {
        return $this->reviewCatalog($configuration,$receipt,$barcode,$deadline,$payload)['state'];
    }

    private function reviewTask(array $headers,string $seller,string $receipt,string $sku,int $deadline):string
    {
        $task=self::id($receipt);
        if(!$task)throw new \DomainException('n11 görev numarası doğrulanamadı.');
        $data=$this->http->request('POST',self::BASE.'ms/product/task-details/page-query',$headers,
            ['taskId'=>$task,'pageable'=>['page'=>0,'size'=>20]],$deadline);
        if((string)($data['taskId']??'')!==$receipt)throw new MarketplaceStockFailure();
        $state=$data['status']??null;
        if($state==='IN_QUEUE')return 'waiting';
        if($state==='REJECT')return 'rejected';
        $page=$data['skus']??[];$items=$page['content']??null;
        if($state!=='PROCESSED'||($page['totalElements']??null)!==1||!is_array($items)||count($items)!==1)
            throw new MarketplaceStockFailure();
        $item=$items[0];
        if(($item['itemCode']??null)!==$sku||(string)($item['ownerId']??'')!==$seller||(string)($item['taskId']??'')!==$receipt)
            throw new MarketplaceStockFailure();
        if(($item['status']??null)==='FAIL')return 'rejected';
        if(($item['status']??null)!=='SUCCESS')throw new MarketplaceStockFailure();
        return 'processed';
    }

    /** @return array{state:string,tracking?:array{seller:string,receipt:string,sku:string,barcode:string,productId:int}} */
    public function reviewCatalog(array $configuration,string $receipt,string $barcode,int $deadline,array $payload):array
    {
        [$seller,$headers]=$this->connection($configuration);
        $tracking=$payload['_n11Review']??null;
        $identity=['seller'=>$seller,'receipt'=>$receipt,'sku'=>$payload['stockCode'],'barcode'=>$barcode];
        if($tracking===null){
            $state=$this->reviewTask($headers,$seller,$receipt,$payload['stockCode'],$deadline);
            if($state!=='processed')return ['state'=>$state];
        }else{
            foreach($identity as $key=>$value)if(($tracking[$key]??null)!==$value)throw new MarketplaceStockFailure();
            if(!self::id($tracking['productId']??null))throw new MarketplaceStockFailure();
        }
        $result=$this->query($headers,['stockCode'=>$payload['stockCode']],0,$deadline);
        if($result['totalElements']===0)return ['state'=>'waiting'];
        $listing=$result['content'][0];
        $productId=self::id($listing['n11ProductId']??null);
        if($tracking!==null&&$productId!==$tracking['productId'])throw new MarketplaceStockFailure();
        $sourceBarcode=(string)($listing['barcode']??'');
        $catalogue=$payload['catalogId']??null;
        $expected=$payload['barcode']??'';
        $gtin=InventoryCatalog::validGtin($expected);
        // n11 may discard seller-defined codes. Only a successful, seller-bound task and unique SKU can identify that listing.
        $barcodeMatches=$sourceBarcode===''?(!$gtin||$catalogue!==null):
            ($gtin?ltrim($sourceBarcode,'0')===ltrim($expected,'0'):$sourceBarcode===$expected);
        if($result['totalElements']!==1||(string)($listing['sellerId']??'')!==$seller||
            ($listing['stockCode']??null)!==$payload['stockCode']||
            ($catalogue!==null&&self::id($listing['catalogId']??null)!==$catalogue)||
            self::queueKey($payload)!==$barcode||!$barcodeMatches)
            throw new MarketplaceStockFailure();
        // A successful task can outlive its query window while the catalog is still under review.
        if(in_array($listing['status']??null,['InCatalogApproval','InApproval'],true)&&$productId!==null)
            return ['state'=>'waiting','tracking'=>$identity+['productId'=>$productId]];
        if(($listing['status']??null)==='Active'&&!empty($payload['verifyOffer'])&&
            (($payload['quantity']>0&&($listing['saleStatus']??null)!=='On_Sale')||
             ($listing['shipmentTemplate']??null)!==$payload['shipmentTemplate']||
             ($listing['quantity']??null)!==$payload['quantity']||
             MarketplacePrice::cents($listing['salePrice']??null)!==MarketplacePrice::cents($payload['salePrice'])||
             MarketplacePrice::cents($listing['listPrice']??null)!==MarketplacePrice::cents($payload['listPrice'])))return ['state'=>'waiting'];
        return ['state'=>match($listing['status']??null){
            'Active'=>'approved',
            'CatalogRejected','Prohibited'=>'rejected',
            'InApproval','InCatalogApproval'=>'waiting',
            default=>'waiting',
        }];
    }

    private function requireNewBarcode(array $headers,string $seller,string $barcode,int $deadline,?int $catalogue):void
    {
        $expected=null;
        for($page=0;;$page++){
            $result=$this->query($headers,[],$page,$deadline);
            $expected??=$result['totalElements'];
            if($expected!==$result['totalElements']||$result['totalPages']>12)
                throw new \DomainException('n11 kataloğunda barkodun kullanılmadığı doğrulanamadı.');
            foreach($result['content'] as $row){
                if((string)($row['sellerId']??'')!==$seller)throw new MarketplaceStockFailure();
                if(ltrim((string)($row['barcode']??''),'0')===ltrim($barcode,'0')||
                    ($catalogue!==null&&self::id($row['catalogId']??null)===$catalogue))
                    throw new \DomainException('Bu barkod seçili n11 mağazasında zaten kayıtlı.');
            }
            if($page+1>=$result['totalPages'])return;
        }
    }

    private function query(array $headers,array $filters,int $page,int $deadline):array
    {
        $data=$this->http->request('GET',self::BASE.'ms/product-query?'.http_build_query($filters+[
            'sender'=>'ALL','page'=>$page,'size'=>self::PAGE_SIZE]),$headers,null,$deadline);
        $rows=$data['content']??null;$total=$data['totalElements']??null;$pages=$data['totalPages']??null;
        if(!is_int($total)||$total<0||!is_int($pages)||$pages!==(int)ceil($total/self::PAGE_SIZE)||
            !is_array($rows)||!array_is_list($rows)||count($rows)!==max(0,min(self::PAGE_SIZE,$total-$page*self::PAGE_SIZE)))
            throw new MarketplaceStockFailure();
        return $data;
    }

    public function categoryFields(array $config,string $code,int $deadline):array
    {
        $category=self::id($code);
        if(!$category)throw new \InvalidArgumentException('Pazaryeri kategori kodu geçersiz.');
        [, $headers]=$this->connection($config,true);
        return $this->categoryRules($headers,$category,$deadline);
    }

    private function categoryRules(array $headers,int $category,int $deadline):array
    {
        $data=$this->http->request('GET',self::BASE.'cdn/category/'.$category.'/attribute',$headers,null,$deadline);
        if(self::id($data['id']??null)!==$category||!is_array($data['categoryAttributes']??null))
            throw new \DomainException('n11 kategori özellikleri doğrulanamadı.');
        return $data['categoryAttributes'];
    }

    private function attributes(array $headers,int $category,array $values,int $deadline):array
    {
        $attributes=[];$known=[];$missing=[];
        foreach($this->categoryRules($headers,$category,$deadline) as $rule){
            $id=self::id($rule['attributeId']??null);
            if(!$id||isset($known[$id])||!is_bool($rule['isMandatory']??null)||!is_bool($rule['isCustomValue']??null))
                throw new MarketplaceStockFailure();
            $known[$id]=true;$value=$values[$id]??null;
            if($value===null||(is_string($value)&&trim($value)==='')){
                if($rule['isMandatory'])$missing[]=$rule['attributeName']??$id;
                elseif($value!==null)throw new \DomainException('n11 kategori özelliği boş bırakılamaz: '.$id);
                continue;
            }
            if(!is_int($value)&&!is_string($value))throw new \DomainException('n11 kategori değeri geçersiz: '.$id);
            $valueId=self::id($value);
            $allowed=array_map(self::id(...),array_column($rule['attributeValues']??[],'id'));
            if($valueId&&in_array($valueId,$allowed,true))$attributes[]=['id'=>$id,'valueId'=>$valueId];
            elseif($rule['isCustomValue']&&(!$valueId||!$allowed))$attributes[]=['id'=>$id,'customValue'=>(string)$value];
            else throw new \DomainException('n11 kategori özelliği için geçerli bir değer kodu girin: '.$id);
        }
        if($missing)throw new \DomainException('Zorunlu n11 kategori özellikleri eksik: '.implode(', ',$missing));
        if(array_diff_key($values,$known))throw new \DomainException('Girilen n11 özellik kodlarından biri bu kategoriye ait değil.');
        return $attributes;
    }

    private function connection(array $config,bool $metadataOnly=false):array
    {
        if(empty($config['enabled']))throw new \DomainException('Doğrudan n11 bağlantısı etkin değil.');
        $credentials=N11Credentials::fromArray($config);
        return [$metadataOnly?null:StockGatewayReceipt::seller($config['sellerId']??null),['appKey: '.$credentials->apiKey,'appSecret: '.$credentials->apiSecret]];
    }

    private static function id(mixed $value):?int
    {
        if(!is_string($value)&&!is_int($value))return null;
        $id=(int)$value;
        return $id>0&&(string)$id===(string)$value?$id:null;
    }
}

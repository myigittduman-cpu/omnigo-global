<?php
declare(strict_types=1);
namespace Omnigo;

/** Submits an unpublished seller product and verifies the resulting catalog entry. */
final class IdefixListingPublication
{
    private StockGatewayHttp $http;
    public function __construct(?\Closure $transport=null,?\Closure $gate=null){$this->http=new StockGatewayHttp($transport,$gate);}

    public static function payload(array $card,array $draft,mixed $days,mixed $images):array
    {
        $sku=StockGatewayReceipt::code($card['sku']??null);
        $barcode=$card['barcode']??null;
        $category=self::id($draft['categoryId']??null);
        $brand=self::id($draft['brandId']??null);
        $quantity=$draft['quantity']??null;$price=$draft['priceCents']??null;$tax=$draft['vatRate']??null;
        $title=$draft['title']??'';$description=$draft['description']??'';
        if(!is_string($barcode)||!InventoryCatalog::validGtin($barcode)||!$category||!$brand||$title===''||$description===''||
            !is_int($quantity)||$quantity<0||!is_int($price)||$price<=0||!in_array($tax,[0,1,10,20],true)||
            !is_int($days)||$days<0||$days>30)
            throw new \InvalidArgumentException('İdefix kategori ve marka kodu, başlık, açıklama, barkod, stok, fiyat, KDV ve hazırlık süresini kontrol edin.');
        $attributes=[];
        foreach($draft['attributes']??[] as $attribute){
            $id=self::id($attribute['name']??null);
            if(!$id||isset($attributes[$id]))throw new \InvalidArgumentException('İdefix için her özelliğe farklı sayısal kod girin.');
            $attributes[$id]=$attribute['value'];
        }
        return ['barcode'=>$barcode,'title'=>$title,'productMainId'=>$sku,'vendorStockCode'=>$sku,'brandId'=>$brand,
            'categoryId'=>$category,'inventoryQuantity'=>$quantity,'description'=>$description,'price'=>$price/100,'vatRate'=>$tax,
            'deliveryDuration'=>$days,'deliveryType'=>'regular','images'=>TrendyolListingPayload::images($images),'attributes'=>$attributes];
    }

    public function submit(array $configuration,array $item,int $deadline):string
    {
        [$base,$vendor,$headers]=$this->connection($configuration);
        $pool=$base.'/pool/'.$vendor;
        if($this->products($pool.'/list?'.self::filter($item['barcode']),$headers,$deadline)!==[]||
            $this->inventory($base,$vendor,$headers,$item['barcode'],$deadline)!==[])
            throw new \DomainException('Bu barkod seçilen İdefix mağazasında zaten kayıtlı.');
        $brand=$this->http->request('GET',$base.'/brand/'.$item['brandId'],$headers,null,$deadline);
        if(self::id($brand['id']??null)!==$item['brandId'])throw new \DomainException('İdefix marka kodu doğrulanamadı.');
        $item['attributes']=$this->attributes($base,$headers,$item['categoryId'],$item['attributes'],$deadline);
        $result=$this->http->request('POST',$pool.'/create',$headers,['products'=>[$item]],$deadline,true);
        $receipt=$result['batchRequestId']??null;
        if(!is_string($receipt)||!self::validReceipt($receipt))throw new MarketplaceStockFailure(uncertain:true);
        return $receipt;
    }

    public function review(array $configuration,string $receipt,string $barcode,int $deadline,array $item):string
    {
        if(!self::validReceipt($receipt))throw new MarketplaceStockFailure();
        [$base,$vendor,$headers]=$this->connection($configuration);
        $pool=$base.'/pool/'.$vendor;
        $result=$this->http->request('GET',$pool.'/batch-result/'.rawurlencode($receipt),$headers,null,$deadline);
        if(($result['batchRequestId']??null)!==$receipt)throw new MarketplaceStockFailure();
        $batch=strtolower((string)($result['status']??''));
        if(in_array($batch,['created','running'],true))return 'waiting';
        if(in_array($batch,['cancelled','failed'],true))return 'rejected';
        $rows=$result['products']??null;
        if($batch!=='completed'||!self::matches($rows,$barcode,$item['vendorStockCode'],'vendorStockCode'))
            throw new MarketplaceStockFailure();
        $rows=$this->products($pool.'/list?'.self::filter($barcode),$headers,$deadline);
        if($rows===[])return 'waiting';
        if(!self::matches($rows,$barcode,$item['vendorStockCode'],'vendorStockCode'))throw new MarketplaceStockFailure();
        $state=$rows[0]['status']??null;
        if(in_array($state,['decline','platform_declined','vendor_declined','missing_info'],true))return 'rejected';
        if($state==='waiting_vendor_approve')return 'action_required';
        if($state!=='ready_for_sale')return 'waiting';
        $inventory=$this->inventory($base,$vendor,$headers,$barcode,$deadline);
        if($inventory===[])return 'stock_required';
        if(!self::matches($inventory,$barcode,$item['vendorStockCode'],'stockCode'))throw new MarketplaceStockFailure();
        return ($inventory[0]['inventoryQuantity']??null)===$item['inventoryQuantity']&&
            MarketplacePrice::cents($inventory[0]['price']??null)===(int)round($item['price']*100)?'approved':'stock_required';
    }

    public function submitStock(array $configuration,string $creationReceipt,array $item,int $deadline):?string
    {
        $state=$this->review($configuration,$creationReceipt,$item['barcode'],$deadline,$item);
        if($state==='approved')return null;
        if($state!=='stock_required')
            throw new \DomainException('İdefix envanter gönderimi için onaylı ve eksik stok/fiyat kaydı doğrulanamadı.');
        [$base,$vendor,$headers]=$this->connection($configuration);
        $result=$this->http->request('POST',$base.'/catalog/'.$vendor.'/inventory-upload',$headers,
            ['items'=>[['barcode'=>$item['barcode'],'price'=>$item['price'],'inventoryQuantity'=>$item['inventoryQuantity']]]],$deadline,true);
        $id=$result['batchRequestId']??null;
        if(!is_string($id)||!self::validReceipt($id))throw new MarketplaceStockFailure(uncertain:true);
        return $id;
    }

    public function matchDetails(array $configuration,string $receipt,array $item,int $deadline):array
    {
        if(!self::validReceipt($receipt))throw new MarketplaceStockFailure();
        [$base,$vendor,$headers]=$this->connection($configuration);
        $pool=$base.'/pool/'.$vendor;
        $result=$this->http->request('GET',$pool.'/batch-result/'.rawurlencode($receipt),$headers,null,$deadline);
        $batch=$result['products']??null;
        $barcode=$item['barcode'];$sku=$item['vendorStockCode'];
        if(($result['batchRequestId']??null)!==$receipt||strtolower((string)($result['status']??''))!=='completed'||
            !self::matches($batch,$barcode,$sku,'vendorStockCode'))throw new MarketplaceStockFailure();
        $rows=$this->products($pool.'/list?'.self::filter($barcode),$headers,$deadline);
        if(!self::matches($rows,$barcode,$sku,'vendorStockCode')||($rows[0]['status']??null)!=='waiting_vendor_approve')
            throw new \DomainException('İdefix eşleşmesi artık onay beklemiyor. Durumu yenileyin.');
        $match=$rows[0]['matchedProduct']??$batch[0]['matchedProduct']??null;
        if(!is_array($match)||($match['barcode']??null)!==$barcode)
            throw new \DomainException('İdefix eşleşen ürünün barkodunu doğrulamadı.');
        $details=['barcode'=>$barcode];
        foreach(['name','brand','category'] as $field){
            $value=$match[$field]??null;
            if(!is_string($value)||trim($value)===''||strlen($value)>1000)
                throw new \DomainException('İdefix eşleşen ürünün başlık, marka ve kategori bilgilerini eksiksiz iletmedi.');
            $details[$field]=$value;
        }
        $details['fingerprint']=hash('sha256',json_encode([$vendor,$receipt,$sku,$details],JSON_THROW_ON_ERROR));
        return $details;
    }

    public function approveMatch(array $configuration,string $receipt,array $item,string $fingerprint,int $deadline):void
    {
        $details=$this->matchDetails($configuration,$receipt,$item,$deadline);
        if(!hash_equals($details['fingerprint'],$fingerprint))
            throw new \DomainException('İdefix katalog ürünü değişti. Eşleşmeyi tekrar inceleyin.');
        [$base,$vendor,$headers]=$this->connection($configuration);
        $result=$this->http->request('POST',$base.'/pool/'.$vendor.'/approve-item',$headers,
            ['items'=>[['barcode'=>$details['barcode']]]],$deadline,true);
        if(($result['success']??null)===false||!empty($result['errors']))throw new MarketplaceStockFailure(uncertain:true);
    }

    public function reviewStock(array $configuration,string $receipt,array $item,int $deadline):string
    {
        if(!self::validReceipt($receipt))throw new MarketplaceStockFailure();
        [$base,$vendor,$headers]=$this->connection($configuration);
        $path=$base.'/catalog/'.$vendor.'/inventory-result/'.rawurlencode($receipt);
        $result=$this->http->request('GET',$path,$headers,null,$deadline);
        if(($result['batchRequestId']??null)!==$receipt)throw new MarketplaceStockFailure();
        $state=strtolower((string)($result['status']??''));
        if($state==='failed')return 'rejected';
        if($state!=='completed')return 'stock_waiting';
        $rows=$result['items']??null;
        if(!is_array($rows)||!array_is_list($rows)||count($rows)!==1||($rows[0]['barcode']??null)!==$item['barcode'])
            throw new MarketplaceStockFailure();
        if(($rows[0]['status']??null)==='decline'||!empty($rows[0]['failureReasons']))return 'rejected';
        if(($rows[0]['status']??null)!=='completed')return 'stock_waiting';
        $inventory=$this->inventory($base,$vendor,$headers,$item['barcode'],$deadline);
        if($inventory===[])return 'stock_waiting';
        if(!self::matches($inventory,$item['barcode'],$item['vendorStockCode'],'stockCode'))throw new MarketplaceStockFailure();
        return ($inventory[0]['inventoryQuantity']??null)===$item['inventoryQuantity']&&
            MarketplacePrice::cents($inventory[0]['price']??null)===(int)round($item['price']*100)?'approved':'stock_waiting';
    }

    public function searchBrands(array $config,string $name,int $deadline):array
    {
        [$base, ,$headers]=$this->connection($config,true);
        $result=$this->http->request('GET',$base.'/brand/search-by-name?title='.rawurlencode($name),$headers,null,$deadline);
        return array_is_list($result)?$result:[$result];
    }

    public function categoryFields(array $config,string $code,int $deadline):array
    {
        $category=self::id($code);
        if(!$category)throw new \InvalidArgumentException('Pazaryeri kategori kodu geçersiz.');
        [$base, , $headers]=$this->connection($config,true);
        return $this->categoryRules($base,$headers,$category,$deadline);
    }

    private function categoryRules(string $base,array $headers,int $category,int $deadline):array
    {
        $result=$this->http->request('GET',$base.'/category-attribute/'.$category,$headers,null,$deadline);
        if(self::id($result['id']??null)!==$category||!is_array($result['categoryAttributes']??null))
            throw new \DomainException('İdefix kategori özellikleri doğrulanamadı.');
        return $result['categoryAttributes'];
    }

    private function attributes(string $base,array $headers,int $category,array $values,int $deadline):array
    {
        $attributes=[];$known=[];
        foreach($this->categoryRules($base,$headers,$category,$deadline) as $rule){
            $id=self::id($rule['attributeId']??null);
            if(!$id||!is_bool($rule['required']??null)||!is_bool($rule['allowCustom']??null))throw new MarketplaceStockFailure();
            $known[$id]=true;$value=$values[$id]??null;
            if($value===null){
                if($rule['required'])throw new \DomainException('Zorunlu İdefix kategori özelliği eksik: '.$id);
                continue;
            }
            $allowed=array_map(self::id(...),array_column($rule['attributeValues']??[],'id'));
            $valueId=self::id($value);
            if($valueId&&in_array($valueId,$allowed,true))$attributes[]=['attributeId'=>$id,'attributeValueId'=>$valueId];
            elseif($rule['allowCustom'])$attributes[]=['attributeId'=>$id,'customAttributeValue'=>$value];
            else throw new \DomainException('İdefix kategori özelliği için geçerli bir değer kodu girin: '.$id);
        }
        if(array_diff_key($values,$known))throw new \DomainException('Girilen İdefix özellik kodlarından biri bu kategoriye ait değil.');
        return $attributes;
    }

    private function products(string $url,array $headers,int $deadline):array
    {
        $reply=$this->http->request('GET',$url,$headers,null,$deadline);
        if(!isset($reply['products'])||!is_array($reply['products'])||!array_is_list($reply['products']))throw new MarketplaceStockFailure();
        return $reply['products'];
    }

    private function inventory(string $base,string $vendor,array $headers,string $barcode,int $deadline):array
    {
        $reply=$this->http->request('GET',$base.'/catalog/'.$vendor.'/inventory/list?'.self::filter($barcode),$headers,null,$deadline);
        if(!isset($reply['items'])||!is_array($reply['items'])||!array_is_list($reply['items']))throw new MarketplaceStockFailure();
        return $reply['items'];
    }

    private static function matches(mixed $rows,string $barcode,string $sku,string $skuField):bool
    {
        return is_array($rows)&&array_is_list($rows)&&count($rows)===1&&($rows[0]['barcode']??null)===$barcode&&($rows[0][$skuField]??null)===$sku;
    }

    private function connection(array $config,bool $metadataOnly=false):array
    {
        if(empty($config['enabled'])||(!$metadataOnly&&($config['_publicationApproved']??false)!==true))
            throw new \DomainException('İdefix ilan gönderim yetkisi doğrulanmadı.');
        if(($config['environment']??'prod')!=='stage'&&(string)($config['vendorId']??'')==='954')
            throw new \DomainException('İdefix test mağazası canlı ortamda kullanılamaz.');
        $base=match($config['environment']??'prod'){
            'prod'=>'https://merchantapi.idefix.com/pim',
            'stage'=>'https://ide-pimapi.idefiks.net/api/connector',
            default=>throw new \DomainException('İdefix bağlantı ortamı doğrulanamadı.'),
        };
        foreach(['apiKey','apiSecret'] as $field)
            if(!is_string($config[$field]??null)||$config[$field]===''||preg_match('/[\r\n]/',$config[$field]))
                throw new \DomainException('İdefix bağlantı bilgileri eksik.');
        return [$base,$metadataOnly?null:StockGatewayReceipt::seller($config['vendorId']??null),['X-API-KEY: '.base64_encode($config['apiKey'].':'.$config['apiSecret'])]];
    }

    private static function filter(string $barcode):string{return http_build_query(['barcode'=>$barcode,'page'=>1,'limit'=>100]);}
    private static function validReceipt(string $id):bool{return (bool)preg_match('/^[a-zA-Z0-9-]{1,100}$/D',$id);}
    private static function id(mixed $value):?int
    {
        if(!is_int($value)&&!is_string($value))return null;
        $id=(int)$value;
        return $id>0&&(string)$id===(string)$value?$id:null;
    }
}

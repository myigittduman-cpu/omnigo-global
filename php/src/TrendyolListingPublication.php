<?php
declare(strict_types=1);
namespace Omnigo;

/** Creates new catalog entries with the selected store's direct Trendyol credentials. */
final class TrendyolListingPublication
{
    private const BASE='https://apigw.trendyol.com/integration/';
    private StockGatewayHttp $http;
    private TrendyolStockGateway $offers;

    public function __construct(?\Closure $transport=null)
    {
        $this->http=new StockGatewayHttp($transport);
        $this->offers=new TrendyolStockGateway($transport);
    }

    public function lookup(array $configuration,string $barcode,int $deadline):?array
    {
        [$seller,$headers]=self::connection($configuration);
        try{
            $row=$this->http->request('GET',self::BASE.'product/sellers/'.$seller.'/product/'.rawurlencode($barcode),$headers,null,$deadline);
        }catch(MarketplaceStockFailure $failure){
            if($failure->httpStatus===404)return null;
            throw $failure;
        }
        if(($row['barcode']??null)!==$barcode||!is_bool($row['approved']??null)||
            (($row['approved']||array_key_exists('archived',$row))&&!is_bool($row['archived']??null)))
            throw new \DomainException('Trendyol barkod yanıtı doğrulanamadı.');
        return ['approved'=>$row['approved'],'archived'=>$row['archived']??null];
    }

    public function submit(array $configuration,array $item,int $deadline):string
    {
        [$seller,$headers]=self::connection($configuration);
        $images=$item['images']??null;
        if(!is_array($images)||!array_is_list($images)||!$images||
            TrendyolListingPayload::images(array_column($images,'url'))!==$images)
            throw new \DomainException('Trendyol ürün görselleri eksik, geçersiz veya tekrarlı.');
        if($this->lookup($configuration,$item['barcode'],$deadline)!==null)
            throw new \DomainException('Bu barkod seçili Trendyol mağazasında zaten kayıtlı.');
        $this->validateCategory($item,$headers,$deadline);
        $data=$this->http->request('POST',self::BASE.'product/sellers/'.$seller.'/v2/products',$headers,['items'=>[$item]],$deadline,true);
        $receipt=$data['batchRequestId']??null;
        if(!is_string($receipt)||!preg_match('/^[a-zA-Z0-9-]{1,100}$/D',$receipt))throw new MarketplaceStockFailure(uncertain:true);
        return $receipt;
    }

    public function review(array $configuration,string $receipt,string $barcode,int $deadline,array $item):string
    {
        [$seller,$headers]=self::connection($configuration);
        if(!preg_match('/^[a-zA-Z0-9-]{1,100}$/D',$receipt))throw new \InvalidArgumentException('İlan işlem numarası geçersiz.');
        try{
            $data=$this->http->request('GET',self::BASE.'product/sellers/'.$seller.'/products/batch-requests/'.$receipt,$headers,null,$deadline);
        }catch(MarketplaceStockFailure $failure){
            if($failure->httpStatus!==404)throw $failure;
            return $this->verifyOffer($configuration,$barcode,$deadline,$item);
        }
        if(($data['batchRequestId']??null)!==$receipt||($data['batchRequestType']??null)!=='ProductV2OnBoarding'||!is_array($data['items']??null))
            throw new \DomainException('Trendyol ilan işlem sonucu doğrulanamadı.');
        if(!$data['items']&&($data['status']??null)==='IN_PROGRESS')return 'waiting';
        $row=$data['items'][0]??[];
        if(count($data['items'])!==1||($row['requestItem']['barcode']??null)!==$barcode)
            throw new \DomainException('Trendyol ilan işlemindeki barkod eşleşmiyor.');
        if(!empty($row['failureReasons'])||($row['status']??null)==='FAILED')return 'rejected';
        if(($row['status']??null)==='IN_PROGRESS')return 'waiting';
        if(($row['status']??null)!=='SUCCESS')throw new \DomainException('Trendyol ilan işlem durumu doğrulanamadı.');
        return $this->verifyOffer($configuration,$barcode,$deadline,$item);
    }

    private function verifyOffer(array $configuration,string $barcode,int $deadline,array $item):string
    {
        if(($item['barcode']??null)!==$barcode)throw new MarketplaceStockFailure();
        $listing=$this->lookup($configuration,$barcode,$deadline);
        if(empty($listing['approved'])||$listing['archived']!==false)return 'waiting';
        // Product onboarding can finish before the seller variant is priced or unlocked.
        try{$actual=$this->offers->read($configuration,$item['stockCode'],$deadline);}
        catch(\DomainException){return 'waiting';}
        $price=MarketplacePrice::cents($item['salePrice']??null);
        if($actual['barcode']!==$barcode||$actual['merchantSku']!==$item['stockCode']||
            $actual['quantity']!==$item['quantity']||$price===null||$price!==$actual['salePriceCents']||
            ($item['quantity']>0&&$actual['saleActive']!==true))return 'waiting';
        return 'approved';
    }

    private function validateCategory(array $item,array $headers,int $deadline):void
    {
        $category=$item['categoryId'];
        $choices=$this->leafCategories($headers,$deadline);
        if(!in_array($category,array_column($choices,'id'),true))
            throw new \DomainException('Trendyol kategori ağacından geçerli bir en alt kategori seçin.');
        $rules=$this->rules($headers,$category,$deadline);
        $attributes=$item['attributes']??[];
        if(!is_array($attributes)||!array_is_list($attributes))throw new \DomainException('Trendyol kategori özelliklerini kontrol edin.');
        $provided=[];$known=[];$missing=[];
        foreach($attributes as $entry){
            $id=$entry['attributeId']??null;
            if(!is_int($id)||$id<=0||isset($provided[$id]))throw new \DomainException('Trendyol kategori özellik kodu eksik veya tekrarlı.');
            $custom=array_key_exists('attributeValue',$entry);
            $ids=$entry['attributeValueIds']??null;
            if($custom===array_key_exists('attributeValueIds',$entry)||
                ($custom&&(!is_string($entry['attributeValue'])||trim($entry['attributeValue'])===''))||
                (!$custom&&(!is_array($ids)||!array_is_list($ids)||!$ids||
                    array_filter($ids,static fn($value)=>!is_int($value)||$value<1)||count(array_unique($ids))!==count($ids))))
                throw new \DomainException('Trendyol kategori özelliğinin değerini kontrol edin: '.$id);
            $provided[$id]=$entry;
        }
        foreach($rules as $rule){
            $id=$rule['attribute']['id']??null;
            if(!is_int($id)||$id<1||isset($known[$id])||!is_bool($rule['required']??null))
                throw new \DomainException('Trendyol kategori özellik kodu doğrulanamadı.');
            $known[$id]=true;
            $entry=$provided[$id]??null;
            if(!$entry&&$rule['required'])$missing[]=$rule['attribute']['name']??$id;
            if($entry&&isset($entry['attributeValue'])&&($rule['allowCustom']??false)!==true)
                throw new \DomainException('Trendyol bu kategori özelliği için değer kodu bekliyor: '.$id);
            if($entry&&count($entry['attributeValueIds']??[])>1&&($rule['allowMultipleAttributeValues']??false)!==true)
                throw new \DomainException('Trendyol bu kategori özelliği için tek değer bekliyor: '.$id);
        }
        if($missing)throw new \DomainException('Zorunlu Trendyol kategori özellikleri eksik: '.implode(', ',$missing));
        if(array_diff_key($provided,$known))throw new \DomainException('Girilen Trendyol özellik kodlarından biri bu kategoriye ait değil.');
    }

    public function categories(array $configuration,int $deadline):array
    {
        [, $headers]=self::connection($configuration);
        return $this->leafCategories($headers,$deadline);
    }

    public function searchBrands(array $configuration,string $name,int $deadline):array
    {
        [, $headers]=self::connection($configuration);
        return $this->http->request('GET',self::BASE.'product/brands/by-name?name='.rawurlencode($name),$headers,null,$deadline);
    }

    public function categoryFields(array $configuration,string $code,int $deadline):array
    {
        if(!preg_match('/^[1-9][0-9]{0,9}$/D',$code))
            throw new \InvalidArgumentException('Trendyol kategori kodu sayısal olmalıdır.');
        [, $headers]=self::connection($configuration);
        $fields=[];
        foreach($this->rules($headers,(int)$code,$deadline) as $rule){
            $attribute=$rule['attribute']??[];
            if(!is_int($attribute['id']??null)||!is_string($attribute['name']??null)||!is_bool($rule['required']??null))
                throw new MarketplaceStockFailure();
            $custom=($rule['allowCustom']??false)===true;
            $fields[]=['id'=>(string)$attribute['id'],'label'=>$attribute['name'],'required'=>$rule['required'],
                'custom'=>$custom,'options'=>[],'remoteOptions'=>!$custom,
                'multiple'=>($rule['allowMultipleAttributeValues']??false)===true];
        }
        return $fields;
    }

    public function categoryValues(array $configuration,string $category,string $attribute,int $page,int $deadline):array
    {
        foreach([$category,$attribute] as $code)
            if(!preg_match('/^[1-9][0-9]{0,9}$/D',$code))throw new \InvalidArgumentException('Trendyol kategori ve özellik kodlarını kontrol edin.');
        [, $headers]=self::connection($configuration);
        $data=$this->http->request('GET',self::BASE.'product/categories/'.$category.'/attributes/'.$attribute.'/values?'.http_build_query(['page'=>$page,'size'=>100]),$headers,null,$deadline);
        if(!is_array($data['content']??null)||!array_is_list($data['content'])||!is_int($data['totalPages']??null))throw new MarketplaceStockFailure();
        $items=[];
        foreach($data['content'] as $option){
            if(!is_int($option['attributeValueId']??null)||!is_string($option['attributeValue']??null))throw new MarketplaceStockFailure();
            $items[]=['id'=>(string)$option['attributeValueId'],'label'=>$option['attributeValue']];
        }
        return ['items'=>$items,'nextPage'=>$page+1<$data['totalPages']?$page+1:null];
    }

    private function rules(array $headers,int $category,int $deadline):array
    {
        $data=$this->http->request('GET',self::BASE.'product/categories/'.$category.'/attributes',$headers,null,$deadline);
        $rules=$data['categoryAttributes']??null;
        if((int)($data['id']??0)!==$category||!is_array($rules)||!array_is_list($rules))
            throw new \DomainException('Trendyol kategori özellikleri doğrulanamadı.');
        return $rules;
    }

    private function leafCategories(array $headers,int $deadline):array
    {
        $tree=$this->http->request('GET',self::BASE.'product/product-categories',$headers,null,$deadline);
        if(!is_array($tree['categories']??null))throw new \DomainException('Trendyol kategori ağacı okunamadı.');
        return iterator_to_array(self::categoryPaths($tree['categories'],''),false);
    }

    private static function categoryPaths(array $nodes,string $parent):\Generator
    {
        foreach($nodes as $node){
            if(!is_int($node['id']??null)||!is_string($node['name']??null)||!is_array($node['subCategories']??null))
                throw new \DomainException('Trendyol kategori yanıtı doğrulanamadı.');
            $path=$parent===''?$node['name']:$parent.' › '.$node['name'];
            if($node['subCategories']===[])yield ['id'=>$node['id'],'path'=>$path];
            else yield from self::categoryPaths($node['subCategories'],$path);
        }
    }

    private static function connection(array $config):array
    {
        if(empty($config['enabled']))throw new \DomainException('Doğrudan Trendyol bağlantısı etkin değil.');
        $seller=StockGatewayReceipt::seller($config['supplierId']??null);
        foreach(['apiKey','apiSecret'] as $key){
            if(!is_string($config[$key]??null)||!preg_match('/^[\x21-\x7e]{1,2048}$/D',$config[$key]))
                throw new \DomainException('Doğrudan Trendyol API bilgileri eksik.');
        }
        return [$seller,['User-Agent: '.$seller.' - OmnigoGlobal','Authorization: Basic '.base64_encode($config['apiKey'].':'.$config['apiSecret'])]];
    }
}

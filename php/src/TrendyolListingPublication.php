<?php
declare(strict_types=1);
namespace Omnigo;

/** Creates new catalog entries with the selected store's direct Trendyol credentials. */
final class TrendyolListingPublication
{
    private const BASE='https://apigw.trendyol.com/integration/';
    private StockGatewayHttp $http;

    public function __construct(?\Closure $transport=null)
    {
        $this->http=new StockGatewayHttp($transport);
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
        if($this->lookup($configuration,$item['barcode'],$deadline)!==null)
            throw new \DomainException('Bu barkod seçili Trendyol mağazasında zaten kayıtlı.');
        $this->validateCategory($item,$headers,$deadline);
        $data=$this->http->request('POST',self::BASE.'product/sellers/'.$seller.'/v2/products',$headers,['items'=>[$item]],$deadline,true);
        $receipt=$data['batchRequestId']??null;
        if(!is_string($receipt)||!preg_match('/^[a-zA-Z0-9-]{1,100}$/D',$receipt))throw new MarketplaceStockFailure(uncertain:true);
        return $receipt;
    }

    public function review(array $configuration,string $receipt,string $barcode,int $deadline):string
    {
        [$seller,$headers]=self::connection($configuration);
        if(!preg_match('/^[a-zA-Z0-9-]{1,100}$/D',$receipt))throw new \InvalidArgumentException('İlan işlem numarası geçersiz.');
        try{
            $data=$this->http->request('GET',self::BASE.'product/sellers/'.$seller.'/products/batch-requests/'.$receipt,$headers,null,$deadline);
        }catch(MarketplaceStockFailure $failure){
            if($failure->httpStatus!==404)throw $failure;
            $listing=$this->lookup($configuration,$barcode,$deadline);
            return !empty($listing['approved'])&&empty($listing['archived'])?'approved':'waiting';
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
        $listing=$this->lookup($configuration,$barcode,$deadline);
        return !empty($listing['approved'])&&empty($listing['archived'])?'approved':'waiting';
    }

    private function validateCategory(array $item,array $headers,int $deadline):void
    {
        $category=$item['categoryId'];
        $choices=$this->leafCategories($headers,$deadline);
        if(!in_array($category,array_column($choices,'id'),true))
            throw new \DomainException('Trendyol kategori ağacından geçerli bir en alt kategori seçin.');
        $rules=$this->rules($headers,$category,$deadline);
        $provided=array_column($item['attributes'],null,'attributeId');$known=[];
        foreach($rules as $rule){
            $id=$rule['attribute']['id']??null;
            if(!is_int($id))throw new \DomainException('Trendyol kategori özellik kodu doğrulanamadı.');
            $known[$id]=true;
            $entry=$provided[$id]??null;
            if(!$entry&&!empty($rule['required']))throw new \DomainException('Zorunlu Trendyol kategori özelliği eksik: '.$id);
            if($entry&&isset($entry['attributeValue'])&&empty($rule['allowCustom']))
                throw new \DomainException('Trendyol bu kategori özelliği için değer kodu bekliyor: '.$id);
            if($entry&&count($entry['attributeValueIds']??[])>1&&empty($rule['allowMultipleAttributeValues']))
                throw new \DomainException('Trendyol bu kategori özelliği için tek değer bekliyor: '.$id);
        }
        if(array_diff_key($provided,$known))throw new \DomainException('Girilen Trendyol özellik kodlarından biri bu kategoriye ait değil.');
    }

    public function categories(array $configuration,int $deadline):array
    {
        [, $headers]=self::connection($configuration);
        return $this->leafCategories($headers,$deadline);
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

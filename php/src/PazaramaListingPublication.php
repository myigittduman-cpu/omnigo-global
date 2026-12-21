<?php
declare(strict_types=1);
namespace Omnigo;

final class PazaramaListingPublication
{
    private const BASE='https://isortagimapi.pazarama.com/';
    private const EMPTY_BATCH='00000000-0000-0000-0000-000000000000';
    private StockGatewayHttp $http;
    private PazaramaStockGateway $seller;
    private bool $pendingApproval=false;

    public function pendingApproval():bool{return $this->pendingApproval;}

    public function __construct(?\Closure $transport=null,?PazaramaAuthClient $auth=null,?\Closure $gate=null)
    {
        $this->http=new StockGatewayHttp($transport,$gate);
        $this->seller=new PazaramaStockGateway($transport,$auth);
    }

    public static function payload(array $card,array $draft,mixed $desi,mixed $images):array
    {
        $sku=StockGatewayReceipt::code($card['sku']??null);
        $channel=$draft['sellerFields']['barcode']??'';
        $barcode=$channel===''?($card['barcode']??''):$channel;
        if(!is_string($barcode)||(!InventoryCatalog::validGtin($barcode)&&
            !preg_match('/^(?=.*[A-Za-z])[A-Za-z0-9._-]{1,40}$/D',$channel)))
            throw new \InvalidArgumentException('Pazarama için satıcı barkodunu veya geçerli bir GTIN girin.');
        $category=self::uuid($draft['categoryId']??null);$brand=self::uuid($draft['brandId']??null);
        $title=$draft['title']??'';$description=$draft['description']??'';
        $quantity=$draft['quantity']??null;$price=$draft['priceCents']??null;$vat=$draft['vatRate']??null;
        if(!$brand)throw new \InvalidArgumentException('Pazarama kataloğundaki marka kodunu seçin.');
        if(!$category||mb_strlen($sku)>100||
            $title===''||mb_strlen($title)>100||$description===''||!is_int($quantity)||$quantity<0||!is_int($price)||$price<=0||
            !in_array($vat,[0,1,10,20],true)||!is_int($desi)||$desi<1||$desi>300)
            throw new \InvalidArgumentException('Pazarama marka ve kategori kodu, başlık, barkod, stok, açıklama, fiyat, KDV ve desi bilgilerini kontrol edin.');
        $attributes=[];
        foreach($draft['attributes']??[] as $attribute){
            $id=self::uuid($attribute['name']??null);$value=self::uuid($attribute['value']??null);
            if(!$id||!$value||isset($attributes[$id]))throw new \InvalidArgumentException('Pazarama özellik ve değer kodlarını kontrol edin.');
            $attributes[$id]=$value;
        }
        $imageRows=[];
        foreach(TrendyolListingPayload::images($images) as $image){
            if(mb_strlen($image['url'])>500)throw new \InvalidArgumentException('Pazarama görsel adresi en fazla 500 karakter olabilir.');
            $imageRows[]=['imageurl'=>$image['url']];
        }
        return ['barcode'=>$barcode,'product'=>['Code'=>$barcode,'Name'=>$title,'DisplayName'=>$title,'Description'=>$description,
            'brandId'=>$brand,'CategoryId'=>$category,'groupCode'=>substr(hash('sha256',$barcode),0,10),'stockCode'=>$sku,
            'StockCount'=>$quantity,'VatRate'=>$vat,'ListPrice'=>$price/100,'SalePrice'=>$price/100,'currencyType'=>'TRY',
            'Desi'=>$desi,'images'=>$imageRows,'attributes'=>$attributes,'deliveries'=>[]]];
    }

    public function submit(array $configuration,array $item,int $deadline):string
    {
        [$seller,$headers]=$this->connection($configuration,$deadline);
        foreach(['approved','unapproved'] as $state){
            if($this->listed($headers,$seller,$item['barcode'],$state,$deadline)!==[])
                throw new \DomainException('Bu barkod seçili Pazarama mağazasında zaten kayıtlı veya incelemede.');
        }
        $product=$item['product'];
        $product['attributes']=$this->attributes($headers,$product['CategoryId'],$product['attributes'],$deadline);
        $reply=$this->http->request('POST',self::BASE.'product/create',$headers,['products'=>[$product]],$deadline,true);
        if(($reply['success']??null)===false)throw new \DomainException('Pazarama ilan gönderimini reddetti.');
        $id=self::uuid($reply['data']['batchRequestId']??null);
        if(($reply['success']??null)!==true||!$id||!empty($reply['data']['error']['errors']))
            throw new MarketplaceStockFailure(uncertain:true);
        return $id===self::EMPTY_BATCH?'':$id;
    }

    public function review(array $configuration,string $receipt,string $barcode,int $deadline,array $item):string
    {
        $this->pendingApproval=false;
        $product=$item['product'];
        if($barcode!==$item['barcode']||$barcode!==$product['Code'])throw new MarketplaceStockFailure();
        [$seller,$headers]=$this->connection($configuration,$deadline);
        $rows=$this->listed($headers,$seller,$barcode,'approved',$deadline);
        if($rows===[]){
            $pending=$this->listed($headers,$seller,$barcode,'unapproved',$deadline);
            if(count($pending)>1||($pending&&!self::sameSku($pending[0],$product['stockCode'])))
                throw new MarketplaceStockFailure();
            $status=$pending[0]['status']??null;
            $this->pendingApproval=in_array($status,['Onay Bekliyor-İlk Onay','Onay Bekliyor'],true);
            return in_array($status,['Reddedildi','Onaylanmadı'],true)?'rejected':'waiting';
        }
        if(count($rows)!==1||!self::sameSku($rows[0],$product['stockCode']))throw new MarketplaceStockFailure();
        $offer=$rows[0];
        $price=MarketplacePrice::cents($product['SalePrice']);
        return InventorySaleStatus::pazaramaApproved($offer)===true&&
            ($offer['stockCount']??null)===$product['StockCount']&&$price!==null&&
            MarketplacePrice::cents($offer['salePrice']??null)===$price&&
            ($offer['currencyType']??'TRY')===$product['currencyType']?'approved':'waiting';
    }

    private static function sameSku(array $row,string $sku):bool
    {
        return is_string($row['stockCode']??null)&&trim($row['stockCode'],' ')===$sku;
    }

    private function listed(array $headers,string $seller,string $barcode,string $state,int $deadline):array
    {
        $result=$this->http->request('GET',self::BASE.'product/products/'.$state.'?'.http_build_query(['code'=>$barcode,'Size'=>100]),$headers,null,$deadline);
        $data=$result['data']??null;
        // Only the exact approved-product lookup miss allows checking the pending catalogue next.
        if($state==='approved'&&($result['success']??null)===false&&array_key_exists('data',$result)&&$data===null&&
            ($result['messageCode']??null)==='MER-4'&&($result['userMessage']??null)==='Ürün bulunamadı.'&&
            ($result['message']??null)==='Communicator business exception.  Method:/product/getProductsDetailBySellerIdV2 ,Code:CAT_57 ,Message: Ürün bulunamadı.'&&
            ($result['hasNextPage']??false)===false)return [];
        $rows=$state==='approved'?($data['sellerProducts']??null):$data;
        if(($result['success']??null)!==true||!is_array($rows)||!array_is_list($rows)||
            ($state==='approved'&&(!array_key_exists('nextCursor',$data)||$data['nextCursor']!==null))||
            ($state==='unapproved'&&(!array_key_exists('hasNextPage',$result)||$result['hasNextPage']!==false)))
            throw new MarketplaceStockFailure();
        foreach($rows as $row)
            if(!is_array($row)||($row['code']??null)!==$barcode||(isset($row['sellerId'])&&strcasecmp((string)$row['sellerId'],$seller)!==0))
                throw new MarketplaceStockFailure();
        return $rows;
    }

    public function searchBrands(array $config,string $name,int $deadline):array
    {
        [, $headers]=$this->seller->connection($config,$deadline);
        $url=self::BASE.'brand/getBrands?Page=1&Size=100&name='.rawurlencode($name);
        $result=$this->http->request('GET',$url,$headers,null,$deadline);
        if(($result['success']??null)!==true||!is_array($result['data']??null))throw new MarketplaceStockFailure();
        return $result['data'];
    }

    public function categoryFields(array $config,string $code,int $deadline):array
    {
        $category=self::uuid($code);
        if(!$category)throw new \InvalidArgumentException('Pazaryeri kategori kodu geçersiz.');
        [, $headers]=$this->seller->connection($config,$deadline);
        return $this->categoryRules($headers,$category,$deadline);
    }

    private function categoryRules(array $headers,string $id,int $deadline):array
    {
        $result=$this->http->request('GET',self::BASE.'category/getCategoryWithAttributes?'.http_build_query(['Id'=>$id]),$headers,null,$deadline);
        $category=$result['data']??[];
        if(($result['success']??null)!==true||self::uuid($category['id']??null)!==$id||
            !is_array($category['attributes']??null)||!array_is_list($category['attributes']))
            throw new \DomainException('Pazarama kategori özellikleri doğrulanamadı.');
        // The form and the worker must interpret the same provider identifiers and required flags.
        $rules=[];
        foreach($category['attributes'] as $rule){
            if(!is_array($rule))throw new MarketplaceStockFailure();
            $code=self::uuid($rule['attributeId']??$rule['id']??null);
            $required=$rule['isMandatory']??$rule['required']??$rule['isRequired']??$rule['mandatory']??null;
            if(!$code||isset($rules[$code])||!is_bool($required))throw new MarketplaceStockFailure();
            foreach(['attributeId','id'] as $key)
                if(isset($rule[$key])&&self::uuid($rule[$key])!==$code)throw new MarketplaceStockFailure();
            foreach(['isMandatory','required','isRequired','mandatory'] as $key)
                if(isset($rule[$key])&&$rule[$key]!==$required)throw new MarketplaceStockFailure();
            $options=$rule['attributeValues']??[];
            if(!is_array($options)||!array_is_list($options))throw new MarketplaceStockFailure();
            $label=$rule['attributeName']??$rule['attributeTitle']??$rule['name']??$rule['displayName']??null;
            $rules[$code]=[...$rule,'id'=>$code,'isRequired'=>$required,'attributeValues'=>$options,
                'name'=>is_string($label)&&trim($label)!==''?trim($label):$code];
        }
        return array_values($rules);
    }

    private function attributes(array $headers,string $id,array $values,int $deadline):array
    {
        $attributes=[];$known=[];$missing=[];$invalid=[];
        foreach($this->categoryRules($headers,$id,$deadline) as $rule){
            $code=$rule['id'];
            $known[$code]=true;$value=$values[$code]??null;
            if($value===null){
                if($rule['isRequired'])$missing[]=$rule['name'];
                continue;
            }
            if(!in_array($value,array_map(self::uuid(...),array_column($rule['attributeValues'],'id')),true)){
                $invalid[]=$rule['name'];
                continue;
            }
            $attributes[]=['attributeId'=>$code,'attributeValueId'=>$value];
        }
        $issues=[];
        if($missing)$issues[]='Pazarama için zorunlu özellikleri doldurun: '.implode(', ',$missing).'.';
        if($invalid)$issues[]='Güncel Pazarama seçeneklerinden tekrar seçin: '.implode(', ',$invalid).'.';
        if(array_diff_key($values,$known))$issues[]='Girilen Pazarama özellik kodlarından biri bu kategoriye ait değil.';
        if($issues)throw new \DomainException(implode(' ',$issues));
        return $attributes;
    }

    private function connection(array $configuration,int $deadline):array
    {
        if(($configuration['_publicationApproved']??false)!==true)throw new \DomainException('Pazarama ilan yetkisi doğrulanmadı.');
        if(($configuration['_requireProductGrant']??false)===true)
            return PazaramaPublicationGrant::connection($this->seller,$configuration,$deadline);
        return $this->seller->connection($configuration,$deadline);
    }

    private static function uuid(mixed $id):?string
    {
        return is_string($id)&&preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD',$id)?strtolower($id):null;
    }
}

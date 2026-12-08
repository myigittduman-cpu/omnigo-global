<?php
declare(strict_types=1);
namespace Omnigo;

/** The catalog import and the seller's inventory have separate verification steps. */
final class HepsiburadaListingPublication
{
    private StockGatewayHttp $http;

    public function __construct(?\Closure $transport=null,?\Closure $gate=null)
    {
        $this->http=new StockGatewayHttp($transport,$gate);
    }

    public static function payload(array $card,array $draft,mixed $warranty,mixed $weight,mixed $images):array
    {
        $sku=StockGatewayReceipt::code($card['sku']??null);
        $barcode=$card['barcode']??null;
        $category=$draft['categoryId']??null;
        $quantity=$draft['quantity']??null;
        $price=$draft['priceCents']??null;
        $vat=$draft['vatRate']??null;
        if(!preg_match('/^[A-Z0-9._-]{1,100}$/D',$sku)||!is_string($barcode)||strlen($barcode)!==13||!InventoryCatalog::validGtin($barcode)||
            !is_string($category)||!preg_match('/^[1-9][0-9]{0,9}$/D',$category)||!is_int($quantity)||$quantity<0||
            !is_int($price)||$price<=0||!is_int($vat)||$vat<0||$vat>100||!is_int($warranty)||$warranty<0||$warranty>240||
            !(is_float($weight)||is_int($weight))||!is_finite((float)$weight)||$weight<=0||$weight>300)
            throw new \InvalidArgumentException('Hepsiburada stok kodu, barkod, kategori, stok, fiyat, KDV, garanti ve paket ağırlığını kontrol edin.');
        $attributes=[
            'merchantSku'=>$sku,'Barcode'=>$barcode,'UrunAdi'=>$draft['title']??'','UrunAciklamasi'=>$draft['description']??'',
            'Marka'=>$draft['brandId']??'','GarantiSuresi'=>$warranty,'kg'=>(string)$weight,'tax_vat_rate'=>(string)$vat,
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
                trim($value)===''||array_key_exists($name,$attributes)||preg_match('/^(?:Image\d+|Video\d+|VaryantGroupID)$/iD',$name))
                throw new \InvalidArgumentException('Hepsiburada kategori özellik kodlarını ve değerlerini kontrol edin.');
            $attributes[$name]=$value;
        }
        return ['categoryId'=>(int)$category,'attributes'=>$attributes];
    }

    public function submit(array $config,array $item,int $deadline):string
    {
        [$base,$merchant,$headers,$listingBase]=$this->connection($config);
        $attributes=$item['attributes'];
        $sku=$attributes['merchantSku'];
        $listingPath=$listingBase.'/listings/merchantid/'.$merchant;
        if($this->listingsBySku($listingPath,$headers,$sku,$deadline))
            throw new \DomainException('Bu stok koduyla Hepsiburada mağazasında ilan bulunuyor.');
        $this->requireNewCatalogItem($base,$merchant,$headers,$sku,$attributes['Barcode'],$deadline);
        $rules=$this->http->request('GET',$base.'/categories/'.$item['categoryId'].'/attributes?version=2',$headers,null,$deadline);
        $this->requireAttributes($rules,$attributes);
        $file=[['categoryId'=>$item['categoryId'],'merchant'=>$merchant,'attributes'=>$attributes]];
        $result=$this->http->jsonFile($base.'/products/import?version=1',$headers,$file,$deadline);
        if(($result['success']??null)===false)throw new \DomainException('Hepsiburada ürün dosyasını reddetti.');
        $receipt=$result['data']['trackingId']??$result['trackingId']??null;
        if(($result['success']??null)!==true||($result['code']??null)!==0||!self::validReceipt($receipt))
            throw new MarketplaceStockFailure(uncertain:true);
        return $receipt;
    }

    public function review(array $config,string $receipt,string $barcode,int $deadline,array $item):string
    {
        if($barcode!==$item['attributes']['Barcode'])throw new MarketplaceStockFailure();
        $row=$this->result($config,$receipt,$item,$deadline);
        if($row===null)return 'waiting';
        $import=$row['importStatus']??null;
        $status=$row['productStatus']??null;
        if($import==='FAILED'||in_array($status,['MISSING_INFO','REJECTED'],true))return 'rejected';
        if($import==='PROCESSING')return 'waiting';
        if($import!=='SUCCESS')throw new MarketplaceStockFailure();
        if($status==='PRE_MATCHED')return 'action_required';
        if($status!=='MATCHED')return 'waiting';
        $hbSku=$row['hbSku']??null;
        if(!is_string($hbSku)||trim($hbSku)==='')throw new MarketplaceStockFailure();
        [, $merchant,$headers,$listingBase]=$this->connection($config);
        $attributes=$item['attributes'];
        $listings=$this->listingsBySku($listingBase.'/listings/merchantid/'.$merchant,$headers,$attributes['merchantSku'],$deadline);
        if($listings===[])return 'waiting';
        if(count($listings)!==1||($listings[0]['merchantSku']??null)!==$attributes['merchantSku']||
            ($listings[0]['hepsiburadaSku']??null)!==$hbSku)throw new MarketplaceStockFailure();
        $price=MarketplacePrice::cents(str_replace(',','.',$attributes['price']));
        return ($listings[0]['availableStock']??null)===(int)$attributes['stock']&&
            MarketplacePrice::cents($listings[0]['price']??null)===$price?'approved':'waiting';
    }

    public function matchDetails(array $config,string $receipt,array $item,int $deadline):array
    {
        $row=$this->result($config,$receipt,$item,$deadline);
        if(($row['productStatus']??null)!=='PRE_MATCHED'||($row['importStatus']??null)!=='SUCCESS')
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
                $name=$candidate['productName']??null;
                $brand=$candidate['brand']??null;
                if(!is_string($hbSku)||$hbSku===''||$hbSku!==($row['hbSku']??null)||($candidate['barcode']??null)!==$barcode||
                    !is_string($name)||trim($name)===''||!is_string($brand)||trim($brand)==='')
                    throw new \DomainException('Hepsiburada eşleşmesinin barkodu, ürün adı ve markası birlikte doğrulanamadı.');
                $details=['barcode'=>$barcode,'name'=>$name,'brand'=>$brand,'catalogCode'=>$hbSku];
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

        // SIT returns 404 when the SKU filter has no results. Confirm against the seller's list.
        for($offset=0;$offset<2000;){
            $response=$this->http->request('GET',$path.'?offset='.$offset.'&limit=100',$headers,null,$deadline);
            $rows=$this->listingRows($response);
            $matches=array_values(array_filter($rows,static fn($row)=>$row['merchantSku']===$sku));
            if($matches!==[])return $matches;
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

    private function requireNewCatalogItem(string $base,string $merchant,array $headers,string $sku,string $barcode,int $deadline):void
    {
        $path=$base.'/products/all-products-of-merchant/'.$merchant;
        for($page=0;$page<20;$page++){
            $data=$this->http->request('GET',$path.'?'.http_build_query(['page'=>$page,'size'=>100]),$headers,null,$deadline);
            foreach($this->rows($data) as $row){
                if(($row['merchantSku']??null)===$sku||($row['barcode']??null)===$barcode)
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
        $rules=$this->rules($response);
        $standard=['merchantSku','Barcode','UrunAdi','UrunAciklamasi','Marka','GarantiSuresi','kg','tax_vat_rate','price','stock'];
        return array_values(array_filter($rules,static fn(array $rule):bool=>!in_array($rule['id'],$standard,true)&&
            !preg_match('/^(?:Image\d+|Video\d+|VaryantGroupID)$/iD',$rule['id'])));
    }

    private function requireAttributes(array $response,array $attributes):void
    {
        foreach($this->rules($response) as $rule){
            if($rule['mandatory']&&!isset($attributes[$rule['id']]))
                throw new \DomainException('Zorunlu Hepsiburada kategori özelliği eksik: '.$rule['id']);
        }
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

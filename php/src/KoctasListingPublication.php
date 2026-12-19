<?php
declare(strict_types=1);
namespace Omnigo;

/** Creates a seller offer for an operator catalog item after explicit catalog review. */
final class KoctasListingPublication
{
    private const BASE='https://koctas.mirakl.net/api';
    private const CATALOG_REVIEW='catalog-review';
    private StockGatewayHttp $http;

    public function __construct(?\Closure $transport=null,?\Closure $gate=null)
    {
        $this->http=new StockGatewayHttp($transport,$gate);
    }

    public static function payload(array $card,array $draft,mixed $condition,mixed $leadTime):array
    {
        $barcode=$card['barcode']??null;
        $shipping=$draft['shippingTemplate']??null;
        $quantity=$draft['quantity']??null;
        $price=$draft['priceCents']??null;
        if(!is_string($barcode)||strlen($barcode)!==13||!InventoryCatalog::validGtin($barcode)||
            !is_string($condition)||!preg_match('/^[A-Za-z0-9_-]{1,30}$/D',$condition)||
            !is_string($shipping)||!preg_match('/^[A-Za-z0-9_-]{1,50}$/D',$shipping)||
            !is_int($leadTime)||$leadTime<0||$leadTime>30||!is_int($quantity)||$quantity<0||!is_int($price)||$price<=0)
            throw new \InvalidArgumentException('Koçtaş barkodu, ürün durum kodu, lojistik sınıfı, hazırlık süresi, stok ve fiyatı kontrol edin.');
        return [
            'shop_sku'=>StockGatewayReceipt::code($card['sku']??null),'product_id'=>$barcode,'product_id_type'=>'EAN',
            'state_code'=>$condition,'logistic_class'=>$shipping,'leadtime_to_ship'=>$leadTime,
            'quantity'=>$quantity,'price'=>$price/100,'update_delete'=>'update',
        ];
    }

    public function submit(array $config,array $item,int $deadline):string
    {
        return $this->catalogReview($config,$item,$deadline)===null?'catalog-missing':self::CATALOG_REVIEW;
    }

    public function matchDetails(array $config,string $receipt,array $item,int $deadline):array
    {
        if($receipt!==self::CATALOG_REVIEW)throw new \DomainException('Koçtaş katalog incelemesi güncel değil.');
        return $this->catalogReview($config,$item,$deadline)??
            throw new \DomainException('Bu barkod Koçtaş kataloğunda bulunamadı.');
    }

    private function catalogReview(array $config,array $item,int $deadline):?array
    {
        [$shop,$headers]=$this->connection($config);
        $barcode=$item['product_id'];
        $reply=$this->http->request('GET',self::BASE.'/products?'.http_build_query([
            'product_references'=>'EAN|'.$barcode,'shop_id'=>$shop,
        ]),$headers,null,$deadline);
        $products=$reply['products']??null;
        if(!is_array($products)||!array_is_list($products))throw new MarketplaceStockFailure();
        if($products===[])return null;
        if(count($products)!==1||($products[0]['product_id']??null)!==$barcode||($products[0]['product_id_type']??null)!=='EAN')
            throw new \DomainException('Koçtaş kataloğunda barkod için tek bir ürün doğrulanamadı.');
        $product=$products[0];
        $name=StockGatewayReceipt::code($product['product_title']??null);
        $category=StockGatewayReceipt::code($product['category_label']??null);
        $catalogCode=StockGatewayReceipt::code($product['product_sku']??null);
        if($this->offers($shop,$headers,['sku'=>$item['shop_sku']],$deadline)!==[]||
            $this->offers($shop,$headers,['product_id'=>$catalogCode],$deadline)!==[])
            throw new \DomainException('Koçtaş mağazasında bu ürün veya satıcı stok kodu için zaten bir teklif bulunuyor.');
        $details=['barcode'=>$barcode,'name'=>$name,'category'=>$category,'catalogCode'=>$catalogCode];
        $details['fingerprint']=hash('sha256',json_encode([$shop,$item,$details],JSON_THROW_ON_ERROR));
        return $details;
    }

    public function approveMatch(array $config,string $receipt,array $item,string $fingerprint,int $deadline):string
    {
        $details=$this->matchDetails($config,$receipt,$item,$deadline);
        if(!hash_equals($details['fingerprint'],$fingerprint))
            throw new \DomainException('Koçtaş katalog ürünü değişti. Eşleşmeyi tekrar inceleyin.');
        [$shop,$headers]=$this->connection($config);
        $reply=$this->http->request('POST',self::BASE.'/offers?shop_id='.$shop,$headers,['offers'=>[$item]],$deadline,true);
        $id=(string)($reply['import_id']??'');
        if(!self::importId($id))throw new MarketplaceStockFailure(uncertain:true);
        return StockGatewayReceipt::make($id,$shop,$details['catalogCode'],$item['quantity']);
    }

    public function review(array $config,string $receipt,string $barcode,int $deadline,array $item):string
    {
        if($receipt===self::CATALOG_REVIEW)return 'action_required';
        if($receipt==='catalog-missing')return 'catalog_required';
        [$id,$quantity,$catalogTag]=StockGatewayReceipt::split($receipt);
        if(!self::importId($id)||$barcode!==$item['product_id']||$quantity!==$item['quantity'])throw new MarketplaceStockFailure();
        [$shop,$headers]=$this->connection($config);
        $result=$this->http->request('GET',self::BASE.'/offers/imports/'.$id.'?shop_id='.$shop,$headers,null,$deadline);
        if((string)($result['import_id']??'')!==$id||(string)($result['shop_id']??$shop)!==$shop)throw new MarketplaceStockFailure();
        if(($result['status']??null)==='FAILED'||($result['lines_in_error']??0)>0)return 'rejected';
        if(($result['status']??null)!=='COMPLETE'||($result['lines_in_pending']??null)!==0||
            ($result['lines_in_success']??null)!==1)return 'waiting';
        $rows=$this->offers($shop,$headers,['sku'=>$item['shop_sku']],$deadline);
        if($rows===[])return 'waiting';
        if(count($rows)!==1||(string)($rows[0]['shop_id']??$shop)!==$shop||
            ($rows[0]['shop_sku']??null)!==$item['shop_sku']||($rows[0]['currency_iso_code']??null)!=='TRY')
            throw new MarketplaceStockFailure();
        $catalogCode=StockGatewayReceipt::code($rows[0]['product_sku']??null);
        if(!hash_equals($catalogTag,StockGatewayReceipt::tag($shop,$catalogCode)))throw new MarketplaceStockFailure();
        return ($rows[0]['active']??null)===true&&($rows[0]['quantity']??null)===$item['quantity']&&
            MarketplacePrice::cents($rows[0]['applicable_pricing']['price']??$rows[0]['price']??null)===(int)round($item['price']*100)
            ?'approved':'waiting';
    }

    private function connection(array $config):array
    {
        if(empty($config['enabled'])||($config['_publicationApproved']??null)!==true||
            !is_string($config['apiKey']??null)||!preg_match('/^[a-f0-9-]{36}$/iD',$config['apiKey']))
            throw new \DomainException('Koçtaş ilan bağlantısı ve gönderim onayı doğrulanamadı.');
        return [StockGatewayReceipt::seller($config['shopId']??null),['Authorization: '.$config['apiKey']]];
    }

    private function offers(string $shop,array $headers,array $filter,int $deadline):array
    {
        $reply=$this->http->request('GET',self::BASE.'/offers?'.http_build_query(['shop_id'=>$shop,'max'=>25]+$filter),$headers,null,$deadline);
        $offers=$reply['offers']??null;
        if(!is_array($offers)||!array_is_list($offers)||($reply['total_count']??null)!==count($offers))
            throw new MarketplaceStockFailure();
        return $offers;
    }

    private static function importId(string $id):bool{return preg_match('/^[1-9][0-9]{0,18}$/D',$id)===1;}
}

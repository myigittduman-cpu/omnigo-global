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

    /** Read only the authenticated shop's offer settings, without granting publication access. */
    public function sellerOptions(array $config,int $deadline):array
    {
        [$shop,$headers]=$this->readConnection($config);
        $get=fn(string $path):array=>$this->http->request('GET',self::BASE.'/'.$path.'?shop_id='.$shop,$headers,null,$deadline);
        $account=$get('account');
        if(StockGatewayReceipt::seller($account['shop_id']??null)!==$shop||($account['shop_state']??null)!=='OPEN'||
            ($account['offers_enabled']??true)!==true||($account['currency_iso_code']??'TRY')!=='TRY')
            throw new \DomainException('Koçtaş mağazası veya teklif durumu doğrulanamadı.');
        $shipping=$account['shipping']??[];
        if(!is_array($shipping))throw new MarketplaceStockFailure();
        [$conditions,$new]=self::options($get('offers/states'),'offer_states',$shop);
        [$logistics,$defaults]=self::options($get('shipping/logistic_classes'),'logistic_classes',$shop);
        foreach([$account['default_logistic_class']??null,$shipping['default_logistic_class']??null,$shipping['logistic_class_code']??null] as $code){
            if($code===null||$code==='')continue;
            if(is_array($code))$code=$code['code']??null;
            $defaults[]=is_string($code)&&in_array($code,array_column($logistics,'code'),true)?$code:null;
        }
        $days=[];
        foreach([$shipping['lead_time_to_ship']??null,$shipping['leadtime_to_ship']??null,
            $shipping['default_leadtime_to_ship']??null,$account['default_leadtime_to_ship']??null] as $day){
            if($day!==null)$days[]=is_int($day)&&$day>=0&&$day<=30?$day:null;
        }
        $unique=static fn(array $values)=>$values&&count(array_unique($values,SORT_STRING))===1?$values[0]:null;
        return ['conditions'=>$conditions,'logistics'=>$logistics,'condition'=>$unique($new),
            'shippingTemplate'=>$unique($defaults),'preparingDay'=>$unique($days)];
    }

    private static function options(array $reply,string $key,string $shop):array
    {
        $rows=$reply[$key]??null;
        if(!is_array($rows)||!array_is_list($rows)||($reply['total_count']??count($rows))!==count($rows)||
            (isset($reply['shop_id'])&&StockGatewayReceipt::seller($reply['shop_id'])!==$shop))throw new MarketplaceStockFailure();
        $states=$key==='offer_states';
        $options=[];$defaults=[];
        foreach($rows as $row){
            if(!is_array($row)||(isset($row['shop_id'])&&StockGatewayReceipt::seller($row['shop_id'])!==$shop))
                throw new MarketplaceStockFailure();
            if(($row['active']??true)!==true||($row['is_active']??true)!==true)continue;
            $code=$row['code']??$row[$states?'state_code':'logistic_class_code']??null;
            if(is_int($code))$code=(string)$code;
            $label=$row['label']??$row['description']??null;
            if(!$states&&$label===$code&&is_string($row['description']??null)&&trim($row['description'])!=='')
                $label=$row['description'];
            if(!is_string($code)||!preg_match($states?'/^[A-Za-z0-9_-]{1,30}$/D':'/^[A-Za-z0-9_-]{1,50}$/D',$code)||
                isset($options[$code])||!is_string($label)||trim($label)===''||mb_strlen($label)>200||preg_match('/[[:cntrl:]]/u',$label))
                throw new MarketplaceStockFailure();
            $options[$code]=['code'=>$code,'label'=>trim($label)];
            $match=$states?($row['is_new']??(mb_strtolower(trim($label),'UTF-8')==='yeni')):
                ($row['is_default']??$row['default']??(mb_strtolower(trim($label),'UTF-8')==='varsayılan lojistik sınıfı'));
            if($match===true)$defaults[]=$code;
        }
        return [array_values($options),$defaults];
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
        if(($config['_publicationApproved']??null)!==true)
            throw new \DomainException('Koçtaş ilan bağlantısı ve gönderim onayı doğrulanamadı.');
        return $this->readConnection($config);
    }

    private function readConnection(array $config):array
    {
        if(empty($config['enabled'])||!is_string($config['apiKey']??null)||!preg_match('/^[a-f0-9-]{36}$/iD',$config['apiKey']))
            throw new \DomainException('Koçtaş mağaza bağlantısı doğrulanamadı.');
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

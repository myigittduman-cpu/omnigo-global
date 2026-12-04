<?php
declare(strict_types=1);
namespace Omnigo;

/** Used only with explicitly supplied Stage credentials and synthetic products. */
final class TrendyolStageListing
{
    private const BASE='https://stageapigw.trendyol.com/integration/';
    private const CREATE='ProductV2OnBoarding';
    private const UPDATE='ProductInventoryUpdate';
    private StockGatewayHttp $http;
    private array $headers;
    private string $seller;

    public function __construct(array $config,?\Closure $transport=null)
    {
        foreach(['seller','key','secret'] as $field){
            if(!is_string($config[$field]??null)||!preg_match('/^[\x21-\x7e]{1,2048}$/D',$config[$field]))throw new \InvalidArgumentException('Trendyol Stage mağaza numarası ve API bilgileri eksik.');
        }
        $this->seller=StockGatewayReceipt::seller($config['seller']);
        $this->headers=['User-Agent: '.$this->seller.' - OmnigoGlobal','Authorization: Basic '.base64_encode($config['key'].':'.$config['secret'])];
        $this->http=new StockGatewayHttp($transport,trendyolStage:true);
    }

    public function create(array $items,int $deadline):string
    {
        $items=self::uniqueTestRows($items);
        $group=$items[0]['productMainId']??null;
        foreach($items as $item){
            if(!is_string($group)||!preg_match('/^omnigo-test-[a-z0-9-]{1,28}$/D',$group)||($item['productMainId']??null)!==$group||
                !is_string($item['title']??null)||trim($item['title'])===''||mb_strlen($item['title'])>100||
                !is_string($item['description']??null)||trim($item['description'])===''||
                !is_int($item['brandId']??null)||$item['brandId']<1||!is_int($item['categoryId']??null)||$item['categoryId']<1||
                !is_array($item['attributes']??null)||!$item['attributes']||!is_array($item['images']??null)||!$item['images'])
                throw new \InvalidArgumentException('Stage ilanının model, marka, kategori, görsel ve özellik bilgilerini kontrol edin.');
            self::validateOffer($item);
        }
        return $this->submit('product/sellers/'.$this->seller.'/v2/products',$items,$deadline);
    }

    public function update(array $items,string $creationReceipt,int $deadline):string
    {
        $items=self::uniqueTestRows($items);
        $created=$this->batch($creationReceipt,'create',$deadline);
        $confirmed=array_column(array_filter($created['items'],static fn(array $row):bool=>$row['status']==='SUCCESS'),'barcode');
        $payload=[];
        foreach($items as $item){
            self::validateOffer($item);
            if(!in_array($item['barcode'],$confirmed,true))throw new \DomainException('Barkodun Trendyol Stage ürün oluşturma sonucu doğrulanamadı.');
            $payload[]=array_intersect_key($item,array_flip(['barcode','quantity','listPrice','salePrice']));
        }
        return $this->submit('inventory/sellers/'.$this->seller.'/products/price-and-inventory',$payload,$deadline);
    }

    public function batch(string $receipt,string $operation,int $deadline):array
    {
        $expected=match($operation){'create'=>self::CREATE,'update'=>self::UPDATE,default=>throw new \InvalidArgumentException('Stage işlem türünü kontrol edin.')};
        $id=self::receipt($receipt);
        $result=$this->http->request('GET',self::BASE.'product/sellers/'.$this->seller.'/products/batch-requests/'.$id,$this->headers,null,$deadline);
        if(($result['batchRequestId']??null)!==$id||($result['batchRequestType']??null)!==$expected||!is_array($result['items']??null)||!array_is_list($result['items']))
            throw new \DomainException('Trendyol Stage parti sonucu doğrulanamadı.');
        $items=[];
        foreach($result['items'] as $row){
            $request=$row['requestItem']??[];
            $barcode=$request['barcode']??null;
            if(!is_string($barcode)||!self::testBarcode($barcode))throw new \DomainException('Stage işlem sonucu Omnigo test barkoduna ait değil.');
            $status=!empty($row['failureReasons'])?'FAILED':($row['status']??'IN_PROGRESS');
            $items[]=['barcode'=>$barcode,'status'=>$status,...array_intersect_key($request,array_flip(['quantity','salePrice','listPrice']))];
        }
        return ['batchRequestId'=>$id,'items'=>$items];
    }

    private function submit(string $path,array $items,int $deadline):string
    {
        $response=$this->http->request('POST',self::BASE.$path,$this->headers,['items'=>$items],$deadline,true);
        if(!is_string($response['batchRequestId']??null))throw new MarketplaceStockFailure(uncertain:true);
        return self::receipt($response['batchRequestId']);
    }

    private static function validateOffer(array $item):void
    {
        if(!is_int($item['quantity']??null)||$item['quantity']<0||$item['quantity']>100000000||
            (!is_int($item['salePrice']??null)&&!is_float($item['salePrice']??null))||(!is_int($item['listPrice']??null)&&!is_float($item['listPrice']??null))||
            !is_finite((float)$item['salePrice'])||!is_finite((float)$item['listPrice'])||
            $item['salePrice']<=0||$item['listPrice']<$item['salePrice'])
            throw new \InvalidArgumentException('Stage stok adedi ve liste/satış fiyatını kontrol edin.');
    }

    private static function uniqueTestRows(array $items):array
    {
        if(!$items||!array_is_list($items)||count($items)>10)throw new \InvalidArgumentException('1–10 Stage test varyantı gönderin.');
        $barcodes=[];
        foreach($items as $item){
            $barcode=is_array($item)?($item['barcode']??null):null;
            if(!is_string($barcode)||!self::testBarcode($barcode)||isset($barcodes[$barcode]))
                throw new \InvalidArgumentException('Her satır için farklı bir omnigo-test- barkodu girin.');
            $barcodes[$barcode]=true;
        }
        return $items;
    }

    private static function testBarcode(string $barcode):bool
    {
        return preg_match('/^omnigo-test-[a-z0-9-]{1,28}$/D',$barcode)===1;
    }

    private static function receipt(string $receipt):string
    {
        if(!preg_match('/^[a-zA-Z0-9-]{1,100}$/D',$receipt))throw new \InvalidArgumentException('Stage işlem numarası geçersiz.');
        return $receipt;
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

final class ShopifyStockGateway implements MarketplaceStockGateway
{
    public function __construct(private ?DirectMarketplaceReadClient $client=null,private ?\Closure $gate=null){}

    private function execute(array $config,int $deadline,string $query,array $variables,bool $write=false):array
    {
        $send=function()use($config,$deadline,$query,$variables,$write):array{
            try{
                $call=($this->client??new DirectMarketplaceReadClient())->shopifyGraphql($config,$deadline);
                return $call($query,$variables);
            }catch(SyncFailure $e){
                throw new MarketplaceStockFailure(uncertain:$write,retryable:!$write&&($e->httpStatus>=500||in_array($e->httpStatus,[408,429],true)),httpStatus:$e->httpStatus);
            }
        };
        return $this->gate?($this->gate)($deadline,$write,$send):$send();
    }

    public function read(array $configuration,string $sku,int $deadline,?string $remoteId=null):array
    {
        $config=DirectMarketplaceConnections::validate('shopify',$configuration);
        $locationId=$configuration['locationId']??null;
        if(!is_string($locationId)||!preg_match('/^[1-9][0-9]{0,19}$/D',$locationId))
            throw new \DomainException('Shopify stok konumu doğrulanamadı.');
        $sku=StockGatewayReceipt::code($sku);
        if(!preg_match('~^gid://shopify/ProductVariant/[1-9][0-9]*$~D',$remoteId??''))throw new \DomainException('Shopify varyantı doğrulanamadı.');
        $location='gid://shopify/Location/'.$locationId;
        $data=$this->execute($config,$deadline,'query($id:ID!,$location:ID!){
            shop{currencyCode} currentAppInstallation{accessScopes{handle}}
            productVariant(id:$id){id sku price product{id status onlineStoreUrl}
                inventoryItem{id tracked inventoryLevel(locationId:$location){quantities(names:["available"]){quantity}}}}
        }',['id'=>$remoteId,'location'=>$location]);
        $v=$data['productVariant']??[];
        $inventory=$v['inventoryItem']??[];
        if(($v['id']??null)!==$remoteId||($v['sku']??null)!==$sku||($data['shop']['currencyCode']??null)!=='TRY'
            ||!preg_match('/^([0-9]{1,10})(?:\.([0-9]{1,2}))?$/D',(string)($v['price']??''),$m)
            ||!preg_match('~^gid://shopify/Product/[0-9]+$~D',$v['product']['id']??'')
            ||!preg_match('~^gid://shopify/InventoryItem/[0-9]+$~D',$inventory['id']??''))
            throw new \DomainException('Shopify ürün kimliği, stok kodu veya fiyatı doğrulanamadı.');
        return ['merchantSku'=>$sku,'remoteIds'=>[$remoteId],'sellerId'=>$config['shopDomain'],'location'=>$location,
            'inventoryId'=>$inventory['id'],'productId'=>$v['product']['id'],
            'quantity'=>StockGatewayReceipt::quantity($inventory['inventoryLevel']['quantities'][0]['quantity']??null),
            'salePriceCents'=>(int)$m[1]*100+(int)str_pad($m[2]??'',2,'0'),
            'saleActive'=>($v['product']['status']??'')==='ACTIVE'&&!empty($v['product']['onlineStoreUrl'])&&($inventory['tracked']??false)===true,
            'scopes'=>array_column($data['currentAppInstallation']['accessScopes']??[],'handle')];
    }

    private function check(array $config,array $listing,string $scope):void
    {
        if(($listing['sellerId']??null)!==$config['shopDomain']||($listing['saleActive']??false)!==true
            ||($listing['location']??null)!=='gid://shopify/Location/'.$config['locationId']
            ||!in_array($scope,$listing['scopes']??[],true)||count($listing['remoteIds']??[])!==1)
            throw new \DomainException('Shopify mağazası, konumu veya gönderim izni doğrulanamadı.');
    }

    public function submit(array $configuration,array $listing,int $quantity,int $deadline):string
    {
        $this->check($configuration,$listing,'write_inventory');
        $key=bin2hex(random_bytes(16));
        $input=['name'=>'available','reason'=>'correction','quantities'=>[[
            'inventoryItemId'=>$listing['inventoryId'],'locationId'=>$listing['location'],
            'changeFromQuantity'=>StockGatewayReceipt::quantity($listing['quantity']),'quantity'=>StockGatewayReceipt::quantity($quantity)]]];
        $data=$this->execute($configuration,$deadline,'mutation($input:InventorySetQuantitiesInput!,$key:String!){
            inventorySetQuantities(input:$input) @idempotent(key:$key){userErrors{message} inventoryAdjustmentGroup{createdAt}}
        }',compact('input','key'),true);
        $result=$data['inventorySetQuantities']??[];
        if(!empty($result['userErrors']))throw new \DomainException('Shopify stok değişikliğini reddetti. Güncel adedi kontrol edin.');
        if(empty($result['inventoryAdjustmentGroup']['createdAt']))throw new MarketplaceStockFailure(uncertain:true);
        return StockGatewayReceipt::make($key,$listing['sellerId'],$listing['merchantSku'],$quantity);
    }

    public function status(array $configuration,string $receipt,int $deadline):string
    {
        // Synchronous acceptance is followed by an independent read in the stock worker.
        StockGatewayReceipt::split($receipt);
        return 'done';
    }

    public function submitPrice(array $configuration,array $listing,int $price,int $deadline):string
    {
        $this->check($configuration,$listing,'write_products');
        if($price<1||$price>100000000000)throw new \DomainException('Shopify fiyatı geçersiz.');
        $variant=['id'=>$listing['remoteIds'][0],'price'=>intdiv($price,100).'.'.str_pad((string)($price%100),2,'0',STR_PAD_LEFT)];
        $data=$this->execute($configuration,$deadline,'mutation($id:ID!,$variants:[ProductVariantsBulkInput!]!){
            productVariantsBulkUpdate(productId:$id,variants:$variants){userErrors{message} productVariants{id}}
        }',['id'=>$listing['productId'],'variants'=>[$variant]],true);
        $result=$data['productVariantsBulkUpdate']??[];
        if(!empty($result['userErrors']))throw new \DomainException('Shopify fiyat değişikliğini reddetti.');
        if(array_column($result['productVariants']??[],'id')!==[$variant['id']])throw new MarketplaceStockFailure(uncertain:true);
        return StockGatewayReceipt::make(bin2hex(random_bytes(16)),$listing['sellerId'],$listing['merchantSku'],0);
    }
}

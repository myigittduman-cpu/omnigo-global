<?php
declare(strict_types=1);
namespace Omnigo;

/** Test firmasındaki bir ürünün seçilen depodaki mutlak stok seviyesini okur. */
final class ParasutInventory
{
    public function __construct(private CommerceTransport $http){}

    public static function id(mixed $value):string
    {
        if(is_int($value))$value=(string)$value;
        if(!is_string($value)||!preg_match('/^[1-9][0-9]{0,23}$/D',$value))
            Http::fail(400,'Paraşüt ürün veya depo kimliği geçersiz.');
        return $value;
    }

    public function read(array $config,string $productId,string $warehouseId):array
    {
        self::id($productId);
        self::id($warehouseId);
        $this->authorize($config);
        return $this->readAuthorized($config,$productId,$warehouseId);
    }

    public function authorize(array $config):void
    {
        if(($config['mode']??'')!=='test')throw new CommerceFailure('Paraşüt stok kontrolü yalnız test bağlantısında açık.');
        self::id($config['companyId']??null);
        (new ParasutGateway($this->http))->scope($config);
    }

    public function readAuthorized(array $config,string $productId,string $warehouseId,?int $deadline=null):array
    {
        if(($config['mode']??'')!=='test')throw new CommerceFailure('Paraşüt stok kontrolü yalnız test bağlantısında açık.');
        $companyId=self::id($config['companyId']??null);
        $productId=self::id($productId);
        $warehouseId=self::id($warehouseId);
        $headers=['Authorization: Bearer '.$config['accessToken']];
        $base=ParasutGateway::API_BASE."/$companyId/products/$productId/inventory_levels";
        $quantity=null;
        for($page=1;$page<=3;$page++){
            if($deadline!==null&&time()>=$deadline)throw new CommerceFailure('Paraşüt stok okuma süresi doldu.',true,30);
            $query=http_build_query(['page'=>['number'=>$page,'size'=>25],'include'=>'product,warehouse']);
            $result=CommerceTransport::accept($this->http->send('GET',$base.'?'.$query,$headers));
            $rows=$result['data']??null;
            $total=$result['meta']['total_pages']??null;
            if(!is_array($rows)||!array_is_list($rows)||!is_int($total)||$total<0||$total>3||($total<$page&&$rows!==[]))
                throw new CommerceFailure('Paraşüt depo stok sayfalaması doğrulanamadı.');

            foreach($rows as $row){
                $warehouse=$row['relationships']['warehouse']['data']['id']??null;
                if((string)$warehouse!==$warehouseId)continue;
                $product=$row['relationships']['product']['data']['id']??null;
                $count=$row['attributes']['stock_count']??null;
                if((string)$product!==$productId||$quantity!==null||!self::isWholeStock($count))
                    throw new CommerceFailure('Paraşüt depo stok miktarı veya ürün eşleşmesi doğrulanamadı.');
                $quantity=(int)$count;
            }
            if($page>=$total)break;
        }
        if($quantity===null)throw new CommerceFailure('Seçilen depoda bu ürünün stok kaydı bulunamadı.');
        return ['productId'=>$productId,'warehouseId'=>$warehouseId,'quantity'=>$quantity,'testMode'=>true,'checkedAt'=>gmdate('c')];
    }

    private static function isWholeStock(mixed $value):bool
    {
        if(is_float($value))return is_finite($value)&&abs($value)<=2147483647&&floor($value)===$value;
        return (is_string($value)||is_int($value))
            &&preg_match('/^-?[0-9]{1,10}(?:\.0+)?$/D',(string)$value)===1
            &&abs((float)$value)<=2147483647;
    }
}

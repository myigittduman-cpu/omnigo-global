<?php
declare(strict_types=1);
namespace Omnigo;

/** Confirms explicit product pairs and reads only the chosen staging warehouse. */
final class ParasutStockPreview
{
    public function __construct(private Database $db,private CommerceTransport $http){}

    public static function selection(mixed $input):array
    {
        if(!is_array($input)||!array_is_list($input)||count($input)<1||count($input)>3)
            Http::fail(400,'Depo stok kontrolü için bir ile üç ürün seçin.');
        $local=[];$remote=[];$pairs=[];
        foreach($input as $pair){
            $key=$pair['productKey']??null;
            if(!is_string($key)||!preg_match('/^[a-f0-9]{64}$/D',$key))Http::fail(400,'Omnigo ürün kartı geçersiz.');
            $id=ParasutInventory::id($pair['productId']??null);
            if(isset($local[$key])||isset($remote[$id]))Http::fail(400,'Her ürün yalnız bir kartla eşleştirilebilir.');
            $local[$key]=true;$remote[$id]=true;
            $pairs[]=['productKey'=>$key,'productId'=>$id];
        }
        return $pairs;
    }

    public function run(int $company,array $config,string $warehouse,array $pairs):array
    {
        $warehouse=ParasutInventory::id($warehouse);
        $pairs=self::selection($pairs);
        $deadline=time()+85;
        $inventory=new ParasutInventory($this->http);
        $inventory->authorize($config);
        $headers=['Authorization: Bearer '.$config['accessToken']];
        $base=ParasutGateway::API_BASE.'/'.ParasutInventory::id($config['companyId']).'/products/';
        $primary=InventoryStockCard::primaryProductSql($this->db);
        $items=[];
        foreach($pairs as $pair){
            $card=$this->db->one("SELECT p.sku,p.barcode FROM inventory_products p WHERE p.company_id=? AND p.product_key=? AND $primary AND NOT EXISTS (SELECT 1 FROM inventory_removed_products r WHERE r.company_id=p.company_id AND r.product_key=p.product_key)",[$company,$pair['productKey']]);
            if(!$card){$items[]=[...$pair,'state'=>'card_missing'];continue;}
            if(time()>=$deadline)throw new CommerceFailure('Paraşüt stok okuma süresi doldu.',true,30);
            $response=$this->http->send('GET',$base.$pair['productId'],$headers);
            if($response['status']===404){$items[]=[...$pair,'state'=>'product_missing'];continue;}
            $product=CommerceTransport::accept($response)['data']??null;
            if(!is_array($product)||($product['type']??null)!=='products'||(string)($product['id']??'')!==$pair['productId'])
                throw new CommerceFailure('Paraşüt ürün kimliği doğrulanamadı.');
            $attributes=$product['attributes']??[];
            $sku=trim((string)($attributes['code']??''));
            $barcode=trim((string)($attributes['barcode']??''));
            $localSku=trim($card['sku']);
            $localBarcode=trim($card['barcode']);
            $barcodeMatches=$barcode!==''&&$barcode===$localBarcode;
            $skuMatches=$sku!==''&&$sku===$localSku;
            if(($barcode!==''&&$localBarcode!==''&&!$barcodeMatches)||(!$skuMatches&&!$barcodeMatches)){
                $items[]=[...$pair,'state'=>'identity_mismatch'];continue;
            }
            if(($attributes['inventory_tracking']??null)===false){
                $items[]=[...$pair,'state'=>'tracking_disabled'];continue;
            }
            $stock=$inventory->readAuthorized($config,$pair['productId'],$warehouse,$deadline);
            $items[]=[...$pair,'state'=>'matched','sku'=>$card['sku'],'quantity'=>$stock['quantity']];
        }
        return ['items'=>$items,'warehouseId'=>$warehouse,'testMode'=>true,'checkedAt'=>gmdate('c')];
    }
}

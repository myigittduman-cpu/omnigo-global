<?php
declare(strict_types=1);
namespace Omnigo;

/** A catalog code is never substituted for the seller's SKU or the product barcode. */
final class HepsiburadaCatalogOffer
{
    public static function prepare(Database $db,int $company,string $key,array $input):array
    {
        $sku=$input['sku']??null;$barcode=$input['barcode']??null;$code=$input['catalogSku']??null;
        $quantity=$input['quantity']??null;$price=$input['priceCents']??null;
        if(!is_string($sku)||!preg_match('/^[A-Z0-9._-]{1,100}$/D',$sku)||
            !is_string($barcode)||!preg_match('/^[A-Za-z0-9._-]{1,40}$/D',$barcode)||
            !is_string($code)||!preg_match('/^HB[A-Z0-9]{6,30}$/D',$code)||
            !is_int($quantity)||$quantity<1||$quantity>99999999||!is_int($price)||$price<1||$price>99999999999)
            throw new \InvalidArgumentException('Hepsiburada katalog kodunu, satıcı kodunu, barkodu, adedi ve fiyatı kontrol edin.');
        $card=InventoryProductContent::product($db,$company,$key);
        if($card['product_key']!==$key||$card['sku']!==$sku||(!empty($card['barcode'])&&$card['barcode']!==$barcode)||
            (new InventoryCommonStock($db))->pending($company,$key))
            throw new \DomainException('Stok kartı eşleşmesi veya ortak stok bekleyen işlemler nedeniyle doğrulanamadı.');
        $expr=InventoryStockCard::productKeySql($db,'l');
        $rows=$db->all("SELECT $expr AS card,l.provider,l.evidence,l.observed_at FROM inventory_listings l
            WHERE l.company_id=? AND l.sku=? AND l.provider IN ('idefix','Pazarama') AND l.remote_id NOT LIKE 'order-sku:%'",[$company,$sku]);
        $byProvider=array_column($rows,null,'provider');
        if(count($rows)!==2||!isset($byProvider['idefix'],$byProvider['Pazarama']))
            throw new \DomainException('Katalog kodu iki ayrı kaynaktan doğrulanamadı.');
        $name=null;
        foreach($rows as $row){
            $e=json_decode($row['evidence'],true,32,JSON_THROW_ON_ERROR);
            if($row['card']!==$key||($e['identityVerified']??null)!==true||!empty($e['deleted'])||!empty($e['catalogRemoved'])||
                !empty($e['stockHasVariants'])||($e['sourceBarcode']??null)!==$barcode||empty($e['sourceTitle'])||
                ($row['provider']==='idefix'&&($e['model']??null)!==$code)||
                ($name!==null&&$name!==$e['sourceTitle'])||strtotime($row['observed_at'])<time()-7200)
                throw new \DomainException('Kaynak ilanların katalog kodu, ürün adı veya barkodu doğrulanamadı.');
            $name=$e['sourceTitle'];
        }
        if($name!==($input['productName']??null)||!is_string($name)||mb_strlen($name)>250)
            throw new \DomainException('Onaylanan katalog başlığı değişti.');
        return ['fastListing'=>true,'catalogSku'=>$code,'attributes'=>[
            'merchantSku'=>$sku,'Barcode'=>$barcode,'UrunAdi'=>$name,
            'price'=>number_format($price/100,2,',',''),'stock'=>(string)$quantity,
        ]];
    }

    public static function confirmSource(Database $db,int $company,string $key,array $item,int $deadline):void
    {
        $a=$item['attributes'];$sku=$a['merchantSku'];$barcode=$a['Barcode'];
        $price=MarketplacePrice::cents(str_replace(',','.',$a['price']));
        $current=self::prepare($db,$company,$key,['sku'=>$sku,'barcode'=>$barcode,'catalogSku'=>$item['catalogSku'],
            'priceCents'=>$price,'quantity'=>(int)$a['stock'],'productName'=>$a['UrunAdi']]);
        if($current['attributes']!==$a)throw new \DomainException('Onaylanan ilan değişti.');
        $vault=new IntegrationVault($db,dirname(__DIR__).'/storage/backup.key');
        $config=MarketplaceStockJob::configuration($db,$vault,$company,'pazarama');
        if(empty($config['enabled'])||($config['environment']??'production')!=='production')
            throw new \DomainException('Pazarama canlı bağlantısını kontrol edin.');
        $source=(new PazaramaStockGateway())->read($config,$sku,$deadline,$barcode);
        if(($source['saleActive']??null)!==true||$source['quantity']!==(int)$a['stock']||$source['salePriceCents']!==$price)
            throw new \DomainException('Pazarama satış durumu, stok veya fiyat değişti. Yeniden kontrol edin.');
    }
}

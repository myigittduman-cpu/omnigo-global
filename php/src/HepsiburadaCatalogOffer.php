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
        $proof=$input['catalogProof']??null;
        if(!is_array($proof)||($proof['sku']??null)!==$code||($proof['gtin']??null)!==$barcode||
            !is_string($proof['url']??null)||!preg_match('~^https://www\.hepsiburada\.com/[a-z0-9-]+-p-'.preg_quote($code,'~').'$~D',$proof['url'])||
            !is_string($proof['name']??null)||trim($proof['name'])===''||mb_strlen($proof['name'])>500||
            !is_int($proof['checkedAt']??null)||$proof['checkedAt']<time()-1800||$proof['checkedAt']>time()+60)
            throw new \DomainException('Hepsiburada ürün sayfasındaki güncel satıcı katalog kodu ve barkodu doğrulayın.');
        if(isset($proof['sellerCatalogSku'])&&(
            !is_string($proof['sellerCatalogSku'])||!preg_match('/^HBC[0-9][A-Z0-9]{6,26}$/D',$proof['sellerCatalogSku'])||
            ($proof['productId']??null)!==$proof['sellerCatalogSku']||!str_starts_with($code,'HBCV')||
            ($proof['sellerBarcode']??null)!==$barcode||($proof['singleVariant']??null)!==true))
            throw new \DomainException('Satıcı kataloğunda tekil ürün ile barkod doğrulanamadı.');
        $name=$input['productName']??null;
        self::checkSource($db,$company,$key,['merchantSku'=>$sku,'Barcode'=>$barcode,'UrunAdi'=>$name]);
        return ['fastListing'=>true,'catalogSku'=>$code,'catalogProof'=>$proof,'attributes'=>[
            'merchantSku'=>$sku,'Barcode'=>$barcode,'UrunAdi'=>$name,
            'price'=>number_format($price/100,2,',',''),'stock'=>(string)$quantity,
        ]];
    }

    public static function checkSource(Database $db,int $company,string $key,array $attributes):void
    {
        $sku=$attributes['merchantSku'];$barcode=$attributes['Barcode'];
        $card=InventoryProductContent::product($db,$company,$key);
        if($card['product_key']!==$key||$card['sku']!==$sku||(!empty($card['barcode'])&&$card['barcode']!==$barcode)||
            (new InventoryCommonStock($db))->pending($company,$key))
            throw new \DomainException('Stok kartı eşleşmesi veya ortak stok bekleyen işlemler nedeniyle doğrulanamadı.');
        $expr=InventoryStockCard::productKeySql($db,'l');
        $rows=$db->all("SELECT $expr AS card,l.provider,l.evidence,l.observed_at FROM inventory_listings l
            WHERE l.company_id=? AND l.sku=? AND l.provider='Pazarama' AND l.remote_id NOT LIKE 'order-sku:%'",[$company,$sku]);
        if(count($rows)!==1)throw new \DomainException('Tek bir kaynak ilan bulunamadı.');
        $row=$rows[0];
        $e=json_decode($row['evidence'],true,32,JSON_THROW_ON_ERROR);
        if($row['card']!==$key||($e['identityVerified']??null)!==true||!empty($e['deleted'])||!empty($e['catalogRemoved'])||
            !empty($e['stockHasVariants'])||($e['sourceBarcode']??null)!==$barcode||empty($e['sourceTitle'])||
            strtotime($row['observed_at'])<time()-7200)
            throw new \DomainException('Kaynak ilanın ürün adı veya barkodu doğrulanamadı.');
        $name=$e['sourceTitle'];
        if($name!==($attributes['UrunAdi']??null)||!is_string($name)||mb_strlen($name)>250)
            throw new \DomainException('Onaylanan katalog başlığı değişti.');
    }

    public static function confirmSource(Database $db,int $company,string $key,array $item,int $deadline):void
    {
        $a=$item['attributes'];$sku=$a['merchantSku'];$barcode=$a['Barcode'];
        $price=MarketplacePrice::cents(str_replace(',','.',$a['price']));
        if(isset($item['_hbRejectedOffer']))self::checkSource($db,$company,$key,$a);
        else{
            $current=self::prepare($db,$company,$key,['sku'=>$sku,'barcode'=>$barcode,'catalogSku'=>$item['catalogSku'],'catalogProof'=>$item['catalogProof']??null,
                'priceCents'=>$price,'quantity'=>(int)$a['stock'],'productName'=>$a['UrunAdi']]);
            if($current['attributes']!==$a)throw new \DomainException('Onaylanan ilan değişti.');
        }
        $vault=new IntegrationVault($db,dirname(__DIR__).'/storage/backup.key');
        $config=MarketplaceStockJob::configuration($db,$vault,$company,'pazarama');
        if(empty($config['enabled'])||($config['environment']??'production')!=='production')
            throw new \DomainException('Pazarama canlı bağlantısını kontrol edin.');
        $source=(new PazaramaStockGateway())->read($config,$sku,$deadline,$barcode);
        if(($source['saleActive']??null)!==true||$source['quantity']!==(int)$a['stock']||$source['salePriceCents']!==$price)
            throw new \DomainException('Pazarama satış durumu, stok veya fiyat değişti. Yeniden kontrol edin.');
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

final class ListingDraftFields
{
    private const MANUAL_OPTIONS=[
        'stockOnly'=>['label'=>'Sadece adet güncelle','type'=>'flag'],
        'priceOnly'=>['label'=>'Sadece fiyat güncelle','type'=>'flag'],
    ];

    public const CHANNELS=[
        'koctas'=>[
            'offerCondition'=>['label'=>'Ürün koşulu','type'=>'select','options'=>['Yeni']],
            'dispatchDays'=>['label'=>'Sevkiyat için sipariş süresi (gün)','type'=>'number'],
            'minOrderQuantity'=>['label'=>'Minimum sipariş miktarı','type'=>'number'],
            'maxOrderQuantity'=>['label'=>'Maksimum sipariş miktarı','type'=>'number'],
            'availabilityStart'=>['label'=>'Uygunluk başlangıç tarihi','type'=>'date'],
            'availabilityEnd'=>['label'=>'Uygunluk bitiş tarihi','type'=>'date'],
            'quantityAlert'=>['label'=>'Miktar uyarısı','type'=>'number'],
            'internalDescription'=>['label'=>'Dahili açıklama','type'=>'longText'],
            'priceInformation'=>['label'=>'Fiyat bilgisi (İngilizce)','type'=>'text'],
            'assemblyIncluded'=>['label'=>'Montaj dahil','type'=>'select','options'=>['Evet','Hayır']],
            'shippingProvinces'=>['label'=>'Sevkiyat illeri (virgülle ayrılmış plaka kodları)','type'=>'provinceCodes'],
            'specialPriceEmail'=>['label'=>'Özel fiyat tanımlanacak müşteri e-postası','type'=>'email'],
            'subSellerId'=>['label'=>'Alt satıcı ID','type'=>'text'],
            'discountPrice'=>['label'=>'Promosyon indirim fiyatı (₺)','type'=>'money'],
            'discountStart'=>['label'=>'İndirim başlangıç tarihi','type'=>'date'],
            'discountEnd'=>['label'=>'İndirim bitiş tarihi','type'=>'date'],
        ],
        'hepsiburada'=>[
            'minUnits'=>['label'=>'Minimum satın alma adedi','type'=>'number'],
            'productUrl'=>['label'=>'HB ürün bağlantısı','type'=>'url'],
            'catalogSku'=>['label'=>'HB katalog SKU’su','type'=>'text'],
            'sellerSku'=>['label'=>'HB satıcı kodu','type'=>'text'],
            'barcode'=>['label'=>'HB barkodu','type'=>'text'],
            'dispatchDays'=>['label'=>'Kargoya verme süresi (gün)','type'=>'number'],
            'dispatchAddress'=>['label'=>'Gönderim adresi','type'=>'text'],
            'returnAddress'=>['label'=>'İade adresi','type'=>'text'],
            'deliveryProfile'=>['label'=>'Teslimat profili','type'=>'text'],
            'maxUnits'=>['label'=>'Maksimum satış adedi','type'=>'number'],
            'videoUrl'=>['label'=>'Video bağlantısı','type'=>'url'],
            'separateVariants'=>['label'=>'Seçenekleri ayrı ürün oluştur','type'=>'flag'],
            ...self::MANUAL_OPTIONS,
            'automaticListing'=>['label'=>'Otonom listelemeye dahil et','type'=>'flag'],
        ],
        'n11'=>[
            'modelCode'=>['label'=>'Model kodu','type'=>'text'],
            'marketPrice'=>['label'=>'Piyasa satış fiyatı (₺)','type'=>'money'],
            'descriptionTemplate'=>['label'=>'Açıklama şablonu','type'=>'text'],
            'safetyImages'=>['label'=>'Güvenlik görselleri (her satıra bir adres)','type'=>'urls'],
            'documentUrls'=>['label'=>'Ürün belgeleri (her satıra bir adres)','type'=>'urls'],
            'manufacturerTitle'=>['label'=>'Üretici kayıtlı ticari ünvanı','type'=>'text'],
            'manufacturerBrand'=>['label'=>'Üretici markası','type'=>'text'],
            'manufacturerAddress'=>['label'=>'Üretici iletişim adresi','type'=>'text'],
            'manufacturerEmail'=>['label'=>'Üretici e-postası','type'=>'email'],
            'manufacturerOrigin'=>['label'=>'Üretici menşei','type'=>'text'],
            'importerTitle'=>['label'=>'İthalatçı / iktisadi işletmeci kayıtlı ticari ünvanı','type'=>'text'],
            'importerBrand'=>['label'=>'İthalatçı / iktisadi işletmeci markası','type'=>'text'],
            'importerAddress'=>['label'=>'İthalatçı / iktisadi işletmeci iletişim adresi','type'=>'text'],
            'importerEmail'=>['label'=>'İthalatçı / iktisadi işletmeci e-postası','type'=>'email'],
            'importerOrigin'=>['label'=>'İthalatçı / iktisadi işletmeci menşei','type'=>'text'],
            'useInstructions'=>['label'=>'Kullanım talimatı','type'=>'longText'],
            'careInstructions'=>['label'=>'Bakım talimatı','type'=>'longText'],
            'warningSymbols'=>['label'=>'Ürün uyarı sembolleri','type'=>'longText'],
            'contents'=>['label'=>'İçerik listesi','type'=>'longText'],
            'materials'=>['label'=>'Materyal bileşeni','type'=>'longText'],
            'washInstructions'=>['label'=>'Yıkama talimatı','type'=>'longText'],
            'safetyWarnings'=>['label'=>'Ürün güvenliği uyarıları','type'=>'longText'],
            'repairability'=>['label'=>'Tamir edilebilirlik','type'=>'longText'],
            'ceMark'=>['label'=>'CE uygunluk sembolü','type'=>'longText'],
            'productUrl'=>['label'=>'n11 ürün bağlantısı','type'=>'url'],
            'catalogId'=>['label'=>'Katalog ID','type'=>'text'],
            'sellerSku'=>['label'=>'Mağaza ürün kodu','type'=>'text'],
            'maxUnits'=>['label'=>'En fazla satış adedi','type'=>'number'],
            'secondShippingTemplate'=>['label'=>'İkinci teslimat şablonu','type'=>'text'],
            'shippingChoice'=>['label'=>'Gönderilecek teslimat şablonu','type'=>'select','options'=>['Birincil şablon','İkinci şablon']],
            'dispatchDays'=>['label'=>'Ürün hazırlama süresi (gün)','type'=>'number'],
            'barcodeAsOem'=>['label'=>'OEM koduna barkod gönder','type'=>'flag'],
            'domestic'=>['label'=>'Yerli üretim','type'=>'flag'],
            'bundleEligible'=>['label'=>'Birlikte satışa uygun','type'=>'flag'],
            'secondHand'=>['label'=>'İkinci el ürün','type'=>'flag'],
            'separateVariants'=>['label'=>'Seçenekleri ayrı ürün oluştur','type'=>'flag'],
            'stockOnly'=>self::MANUAL_OPTIONS['stockOnly'],
            'colorInTitle'=>['label'=>'Renk varyantını ürün adına ekle','type'=>'flag'],
            'automaticListing'=>['label'=>'Otonom listelemeye dahil et','type'=>'flag'],
        ],
        'pttavm'=>[
            'sellerSku'=>['label'=>'Satıcı stok kodu','type'=>'text','required'=>true],
            'barcode'=>['label'=>'Kanal barkodu (satıcı barkodu veya EAN)','type'=>'text','channelOnly'=>true],
            'warrantyProvider'=>['label'=>'Garanti sağlayıcı','type'=>'text'],
            'deliveryProfile'=>['label'=>'Teslimat profili','type'=>'text'],
            'volume'=>['label'=>'Desi','type'=>'money'],
            'imageUrls'=>['label'=>'Görsel adresleri (her satıra bir adres)','type'=>'urls','required'=>true],
            'warrantyMonths'=>['label'=>'Garanti süresi (ay)','type'=>'number'],
            'dispatchDays'=>['label'=>'Kargoya verilme süresi (gün)','type'=>'number'],
            'boxType'=>['label'=>'Kutu özelliği','type'=>'select','options'=>['Tek Kutu','Çoklu Kutu']],
            'separateVariants'=>['label'=>'Seçenekleri ayrı ürün oluştur','type'=>'flag'],
            'automaticListing'=>['label'=>'Otonom listelemeye dahil et','type'=>'flag'],
        ],
        'pazarama'=>[
            'sellerSku'=>['label'=>'Stok kodu','type'=>'text'],
            'barcode'=>['label'=>'Kanal barkodu (satıcı barkodu veya EAN)','type'=>'text','channelOnly'=>true],
            'discountPrice'=>['label'=>'İndirimli satış fiyatı (₺)','type'=>'money'],
            'specialTax'=>['label'=>'ÖTV oranı (%)','type'=>'percent'],
            'instructionUrl'=>['label'=>'Kullanım kılavuzu','type'=>'url'],
            'packageFront'=>['label'=>'Ön ambalaj görseli','type'=>'url'],
            'packageBack'=>['label'=>'Arka ambalaj görseli','type'=>'url'],
            'expiry'=>['label'=>'Son kullanma tarihi','type'=>'date'],
            'lot'=>['label'=>'Parti numarası','type'=>'text'],
            'serial'=>['label'=>'Seri numarası','type'=>'text'],
            'supplyOrigin'=>['label'=>'Temin menşei','type'=>'select','options'=>['Yerli','İthal']],
            'safetyText'=>['label'=>'Türkçe uyarı ve güvenlik açıklaması','type'=>'longText'],
            'safetyNotice'=>['label'=>'Uyarı ve güvenlik bilgilendirmeleri','type'=>'text'],
            'installments'=>['label'=>'Taksit sayısı','type'=>'number'],
            'deliveryType'=>['label'=>'Teslimat tipi','type'=>'text'],
            'city'=>['label'=>'Şehir','type'=>'text'],
            'maxUnits'=>['label'=>'Maksimum satış adedi','type'=>'number'],
            'supplyTemplate'=>['label'=>'Temin şablonu','type'=>'text'],
            ...self::MANUAL_OPTIONS,
            'separateVariants'=>['label'=>'Seçenekleri ayrı ürün oluştur','type'=>'flag'],
            'automaticListing'=>['label'=>'Otonom listelemeye dahil et','type'=>'flag'],
        ],
        'idefix'=>[
            'sellerSku'=>['label'=>'Stok kodu','type'=>'text'],
            'marketPrice'=>['label'=>'Piyasa satış fiyatı (₺)','type'=>'money'],
            'lotDetails'=>['label'=>'Parti / Lot / SKT','type'=>'text'],
            'dispatchDate'=>['label'=>'Kargoya teslim tarihi','type'=>'date'],
            'provincePrices'=>['label'=>'İl bazında fiyatlar (il ve fiyat)','type'=>'longText'],
            'origin'=>['label'=>'Menşei','type'=>'text'],
            'manufacturer'=>['label'=>'Üretici bilgisi','type'=>'text'],
            'representative'=>['label'=>'İthalatçı / yetkili temsilci','type'=>'text'],
            'ceMark'=>['label'=>'CE uygunluk sembolü','type'=>'select','options'=>['Yok','Var']],
            'instructionImage'=>['label'=>'Kullanım talimatı görseli','type'=>'url'],
            'packageFront'=>['label'=>'Paket görseli (ön)','type'=>'url'],
            'packageBack'=>['label'=>'Paket görseli (arka)','type'=>'url'],
            'informationImage'=>['label'=>'Ürün bilgi formu görseli','type'=>'url'],
            'energyImage'=>['label'=>'Enerji sınıfı görseli','type'=>'url'],
            'nutritionImage'=>['label'=>'Enerji ve besin değerleri görseli','type'=>'url'],
            'carrier'=>['label'=>'Kargo firması','type'=>'text'],
            'shipmentType'=>['label'=>'Gönderi tipi','type'=>'select','options'=>['Standart','Aynı Gün Kargo']],
            'dispatchDays'=>['label'=>'Kargo süresi (gün)','type'=>'number'],
            'maxUnits'=>['label'=>'Maksimum satış adedi','type'=>'number'],
            'dispatchAddress'=>['label'=>'Sevk adresi','type'=>'text'],
            'returnAddress'=>['label'=>'İade adresi','type'=>'text'],
            'separateVariants'=>['label'=>'Seçenekleri ayrı ürün oluştur','type'=>'flag'],
            ...self::MANUAL_OPTIONS,
            'automaticListing'=>['label'=>'Otonom listelemeye dahil et','type'=>'flag'],
        ],
    ];

    public static function schema(bool $fiesta):array
    {
        $channels=self::CHANNELS;
        if($fiesta){
            foreach([...MarketplacePublicationQueue::PROVIDERS,...DirectListingPublication::PROVIDERS] as $provider)
                $channels[$provider]=($channels[$provider]??[])+self::MANUAL_OPTIONS;
        }
        return $channels;
    }

    private static function validUrls(string $value):bool
    {
        foreach(explode("\n",$value) as $line){
            $url=trim($line);
            if($url==='')continue;
            if(strlen($url)>2048||filter_var($url,FILTER_VALIDATE_URL)===false||!in_array(parse_url($url,PHP_URL_SCHEME),['http','https'],true))return false;
        }
        return true;
    }

    public static function values(string $provider,mixed $input,array $schema=self::CHANNELS):array
    {
        $fields=$schema[$provider]??[];
        if(!is_array($input)||array_diff_key($input,$fields))throw new \InvalidArgumentException('Pazaryeri taslak alanları geçersiz.');
        $result=[];
        foreach($input as $key=>$value){
            $field=$fields[$key];
            if($field['type']==='flag'){
                if(!is_bool($value))throw new \InvalidArgumentException('Taslak seçimi geçersiz.');
            }else{
                $value=InventoryProductConfiguration::text($value,match($field['type']){'url'=>2048,'urls'=>16500,'longText'=>2000,'provinceCodes'=>400,default=>250});
                if($value==='')continue;
                $valid=match($field['type']){
                    'number'=>preg_match('/^\d{1,9}$/D',$value)===1,
                    'date'=>preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$value,$parts)===1&&checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1]),
                    'money'=>preg_match('/^\d{1,9}([.,]\d{1,2})?$/D',$value)===1,
                    'urls'=>self::validUrls($value),
                    'percent'=>preg_match('/^\d{1,3}([.,]\d{1,2})?$/D',$value)===1&&(float)str_replace(',', '.', $value)<=100,
                    'email'=>filter_var($value,FILTER_VALIDATE_EMAIL)!==false,
                    'provinceCodes'=>preg_match('/^(?:0[1-9]|[1-7][0-9]|8[01])(?:\s*,\s*(?:0[1-9]|[1-7][0-9]|8[01]))*$/D',$value)===1,
                    'select'=>in_array($value,$field['options'],true),
                    'url'=>filter_var($value,FILTER_VALIDATE_URL)!==false&&in_array(parse_url($value,PHP_URL_SCHEME),['https','http'],true),
                    default=>true
                };
                if(!$valid)throw new \InvalidArgumentException($field['label'].' değerini kontrol edin.');
            }
            $result[$key]=$value;
        }
        if($provider==='koctas'){
            foreach([['availabilityStart','availabilityEnd'],['discountStart','discountEnd'],['minOrderQuantity','maxOrderQuantity']] as [$start,$end]){
                if(isset($result[$start],$result[$end])&&$result[$start]>$result[$end])
                    throw new \InvalidArgumentException($fields[$end]['label'].' başlangıç değerinden küçük olamaz.');
            }
        }
        return $result;
    }
}

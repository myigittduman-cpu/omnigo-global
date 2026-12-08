<?php
declare(strict_types=1);
namespace Omnigo;

final class ListingDraftFields
{
    public const CHANNELS=[
        'hepsiburada'=>[
            'productUrl'=>['label'=>'HB ürün bağlantısı','type'=>'url'],
            'catalogSku'=>['label'=>'HB katalog SKU’su','type'=>'text'],
            'sellerSku'=>['label'=>'HB satıcı kodu','type'=>'text'],
            'barcode'=>['label'=>'HB barkodu','type'=>'text'],
            'dispatchDays'=>['label'=>'Kargoya verme süresi (gün)','type'=>'number'],
            'dispatchAddress'=>['label'=>'Gönderim adresi','type'=>'text'],
            'returnAddress'=>['label'=>'İade adresi','type'=>'text'],
            'maxUnits'=>['label'=>'Maksimum satış adedi','type'=>'number'],
            'videoUrl'=>['label'=>'Video bağlantısı','type'=>'url'],
            'separateVariants'=>['label'=>'Seçenekleri ayrı ürün oluştur','type'=>'flag'],
            'stockOnly'=>['label'=>'Sadece adet güncelle','type'=>'flag'],
            'priceOnly'=>['label'=>'Sadece fiyat güncelle','type'=>'flag'],
            'automaticListing'=>['label'=>'Otonom listelemeye dahil et','type'=>'flag'],
        ],
        'n11'=>[
            'productUrl'=>['label'=>'n11 ürün bağlantısı','type'=>'url'],
            'catalogId'=>['label'=>'Katalog ID','type'=>'text'],
            'sellerSku'=>['label'=>'Mağaza ürün kodu','type'=>'text'],
            'maxUnits'=>['label'=>'En fazla satış adedi','type'=>'number'],
            'secondShippingTemplate'=>['label'=>'İkinci teslimat şablonu','type'=>'text'],
            'dispatchDays'=>['label'=>'Ürün hazırlama süresi (gün)','type'=>'number'],
            'barcodeAsOem'=>['label'=>'OEM koduna barkod gönder','type'=>'flag'],
            'domestic'=>['label'=>'Yerli üretim','type'=>'flag'],
            'bundleEligible'=>['label'=>'Birlikte satışa uygun','type'=>'flag'],
            'secondHand'=>['label'=>'İkinci el ürün','type'=>'flag'],
            'separateVariants'=>['label'=>'Seçenekleri ayrı ürün oluştur','type'=>'flag'],
            'stockOnly'=>['label'=>'Sadece adet güncelle','type'=>'flag'],
            'colorInTitle'=>['label'=>'Renk varyantını ürün adına ekle','type'=>'flag'],
            'automaticListing'=>['label'=>'Otonom listelemeye dahil et','type'=>'flag'],
        ],
        'pttavm'=>[
            'warrantyMonths'=>['label'=>'Garanti süresi (ay)','type'=>'number'],
            'dispatchDays'=>['label'=>'Kargoya verilme süresi (gün)','type'=>'number'],
            'boxType'=>['label'=>'Kutu özelliği','type'=>'select','options'=>['Tek Kutu','Çoklu Kutu']],
            'separateVariants'=>['label'=>'Seçenekleri ayrı ürün oluştur','type'=>'flag'],
            'automaticListing'=>['label'=>'Otonom listelemeye dahil et','type'=>'flag'],
        ],
        'pazarama'=>[
            'installments'=>['label'=>'Taksit sayısı','type'=>'number'],
            'deliveryType'=>['label'=>'Teslimat tipi','type'=>'text'],
            'city'=>['label'=>'Şehir','type'=>'text'],
            'maxUnits'=>['label'=>'Maksimum satış adedi','type'=>'number'],
            'supplyTemplate'=>['label'=>'Temin şablonu','type'=>'text'],
            'stockOnly'=>['label'=>'Sadece adet güncelle','type'=>'flag'],
            'priceOnly'=>['label'=>'Sadece fiyat güncelle','type'=>'flag'],
            'separateVariants'=>['label'=>'Seçenekleri ayrı ürün oluştur','type'=>'flag'],
            'automaticListing'=>['label'=>'Otonom listelemeye dahil et','type'=>'flag'],
        ],
        'idefix'=>[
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
            'stockOnly'=>['label'=>'Sadece adet güncelle','type'=>'flag'],
            'priceOnly'=>['label'=>'Sadece fiyat güncelle','type'=>'flag'],
            'automaticListing'=>['label'=>'Otonom listelemeye dahil et','type'=>'flag'],
        ],
    ];

    public static function values(string $provider,mixed $input):array
    {
        $fields=self::CHANNELS[$provider]??[];
        if(!is_array($input)||array_diff_key($input,$fields))throw new \InvalidArgumentException('Pazaryeri taslak alanları geçersiz.');
        $result=[];
        foreach($input as $key=>$value){
            $field=$fields[$key];
            if($field['type']==='flag'){
                if(!is_bool($value))throw new \InvalidArgumentException('Taslak seçimi geçersiz.');
            }else{
                $value=InventoryProductConfiguration::text($value,$field['type']==='url'?2048:250);
                if($value==='')continue;
                $valid=match($field['type']){
                    'number'=>preg_match('/^\d{1,9}$/D',$value)===1,
                    'select'=>in_array($value,$field['options'],true),
                    'url'=>filter_var($value,FILTER_VALIDATE_URL)!==false&&in_array(parse_url($value,PHP_URL_SCHEME),['https','http'],true),
                    default=>true
                };
                if(!$valid)throw new \InvalidArgumentException($field['label'].' değerini kontrol edin.');
            }
            $result[$key]=$value;
        }
        return $result;
    }
}

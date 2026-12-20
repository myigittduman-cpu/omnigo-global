<?php
declare(strict_types=1);
namespace Omnigo;

/** Project only known catalogue fields. Audit payloads, receipts, URLs and content digests stay private. */
final class InventoryMarketplaceChangeView
{
    private const FIELDS=[
        'quantity'=>'Stok adedi','offerPriceCents'=>'Satış fiyatı','saleState'=>'Satış durumu','saleActive'=>'Satış durumu',
        'catalogPresent'=>'Katalog durumu','title'=>'Ürün adı','sku'=>'Stok kodu','barcode'=>'Barkod',
        'brand'=>'Marka','model'=>'Model','imageCandidates'=>'Görseller','imageBrand'=>'Görsel markası',
        'content.images'=>'Görseller','content.category'=>'Kategori','content.categoryId'=>'Kategori kodu',
        'content.description'=>'Açıklama','content.attributes'=>'Ürün özellikleri','category'=>'Kategori',
        'description'=>'Açıklama','images'=>'Görseller','attributes'=>'Ürün özellikleri',
        'stockBarcode'=>'Stok barkodu','stockHasVariants'=>'Varyant','stockWriteEligible'=>'Stok gönderimi',
        'pttGtin'=>'GTIN','pttEan'=>'EAN','invoiceCatalogId'=>'Fatura katalog kodu','invoiceModel'=>'Fatura modeli',
        'sourceCatalogId'=>'Pazaryeri katalog kodu',
    ];

    public static function item(array $row,string $provider,bool $showPrices):?array
    {
        $data=json_decode($row['after_value']??'',true,64);
        $at=strtotime($row['created']??'');
        if(!is_array($data)||$at===false||($data['provider']??null)!==$provider
            ||!in_array($data['status']??null,['added','changed','review','resolved','removed'],true)
            ||!is_array($data['changes']??null))return null;
        $sku=self::text($data['sku']??'',180);
        $title=self::text($data['title']??'',500);
        if($sku===''&&$title==='')return null;
        $changes=[];
        foreach(self::FIELDS as $key=>$field){
            $pair=$data['changes'][$key]??null;
            if(!is_array($pair)||isset($changes[$field])||($key==='offerPriceCents'&&!$showPrices))continue;
            $old=$pair['before']??null;
            $new=$pair['after']??null;
            if($old===$new)continue;
            // General and approved-only Pazarama passes alternate. Missing sale evidence is not a transition.
            if($provider==='Pazarama'&&$key==='saleActive'&&$data['status']!=='added'
                &&($new===null||($old===null&&in_array($new,[true,1],true))))continue;
            $before=self::value($key,$old);
            $after=self::value($key,$new);
            if($after==='Ayrıntı kaydedilmedi'){
                $after=$before==='—'?'Eklendi (ayrıntı kaydedilmedi)':'Değişti (ayrıntı kaydedilmedi)';
            }elseif($before===$after){
                if($before==='—'||in_array($key,['saleActive','saleState','stockWriteEligible','stockHasVariants','catalogPresent'],true))continue;
                $after.=' · Değişti';
            }
            $changes[$field]=compact('field','before','after');
        }
        if(!$changes&&$data['status']==='changed')return null;
        return ['at'=>gmdate('c',$at),'provider'=>$provider,'sku'=>$sku,'title'=>$title,
            'status'=>$data['status'],'changes'=>array_values($changes)];
    }

    private static function value(string $key,mixed $value):string
    {
        if($value===null||$value===''||$value===[])return '—';
        if(in_array($key,['images','imageCandidates','content.images'],true)&&is_array($value))return count($value).' görsel';
        if(str_starts_with($key,'content.')||in_array($key,['images','attributes','description'],true)){
            return 'Ayrıntı kaydedilmedi';
        }
        return match($key){
            'quantity'=>is_int($value)&&$value>=0&&$value<=100000000?number_format($value,0,',','.').' adet':'—',
            'offerPriceCents'=>is_int($value)&&$value>=0&&$value<=100000000000?number_format($value/100,2,',','.').' ₺':'—',
            'saleActive','stockWriteEligible'=>match($value){1,true=>'Açık',0,false=>'Kapalı',default=>'—'},
            'saleState'=>match($value){'active'=>'Açık','closed'=>'Kapalı','depleted'=>'Stok yok',default=>'—'},
            'catalogPresent'=>match($value){1,true=>'Katalogda',0,false=>'Katalogdan çıkarıldı',default=>'—'},
            'stockHasVariants'=>match($value){1,true=>'Var',0,false=>'Yok',default=>'—'},
            default=>self::text($value,$key==='title'?500:180)?:'—',
        };
    }

    private static function text(mixed $value,int $limit):string
    {
        if(!is_string($value)&&!is_int($value))return '';
        $plain=strip_tags(InventoryListingContent::plainText((string)$value,$limit));
        $plain=preg_replace('/[\x00-\x1f\x7f]+/u',' ',$plain)??'';
        if(preg_match('~(?:https?://|[a-f0-9]{64}|(?:token|key|secret|signature|password)\s*[:=])~i',$plain))return '';
        return trim($plain);
    }
}

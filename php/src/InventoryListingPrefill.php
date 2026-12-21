<?php
declare(strict_types=1);
namespace Omnigo;

/** Read-only suggestions from one current seller offer. Never clone a provider's identifiers or draft. */
final class InventoryListingPrefill
{
    public function __construct(private Database $db,private ?DirectMarketplaceStore $directStore=null){}

    public function read(int $company,string $key,array $configuration,mixed $source,mixed $target):array
    {
        $channels=array_column($configuration['channels'],'label','id');
        $supported=[...MarketplacePublicationQueue::PROVIDERS,...DirectListingPublication::PROVIDERS];
        if(!in_array($source,$supported,true)||!in_array($target,$supported,true)||$source===$target||
            !isset($channels[$source],$channels[$target]))
            throw new \InvalidArgumentException('Bu mağazada bağlı iki farklı pazaryeri seçin.');
        if(empty($configuration['batchPublicationEnabled'])||!InventoryWorkflow::enabled($this->db,$company))
            throw new \DomainException('Bu mağazada ilan hazırlama etkin değil.');
        if(!MarketplaceStockJob::writeScope($this->db,$company,$target))
            throw new \DomainException('Bu mağazada seçilen pazaryerine gönderim etkin değil.');
        if(!empty($configuration['variants']))
            throw new \DomainException('Varyantlı üründe ilan bilgilerini stok kartından kontrol edin.');
        $key=InventoryStockCard::primaryKey($this->db,$company,$key);
        (new InventoryVisibility($this->db))->requireVisible($company,$key);
        $card=(new InventoryMarketplaceStatus($this->db,$this->directStore))->card($company,$key,
            includeTeknosa:$source==='teknosa'||$target==='teknosa');
        $markets=(array)$card['markets'];
        if(($markets[$channels[$target]]['status']??null)!=='not_found')
            throw new \DomainException('Hedef pazaryerinde ilanın bulunmadığı doğrulanamadı. Listeyi yenileyin.');
        $market=$markets[$channels[$source]]??[];
        $active=array_values(array_filter($market['offers']??[],static fn(array $item):bool=>$item['status']==='active'));
        if(($market['status']??null)!=='active'||count($active)!==1)
            throw new \DomainException('Kaynak pazaryerinde satışa açık tek bir ilan doğrulanamadı. Listeyi yenileyin.');
        $offer=$active[0];
        foreach($market['otherOffers']??[] as $other){
            // A closed duplicate is harmless only with the same exact seller code and verified GTIN.
            $gtin=InventoryProductMatch::barcode((string)($offer['barcode']??''));
            if($gtin===''||$gtin!==InventoryProductMatch::barcode((string)($other['barcode']??''))||
                $gtin!==InventoryProductMatch::barcode((string)$card['barcode'])||
                InventoryLiveSkuIdentity::normalize($other['sku'])!==InventoryLiveSkuIdentity::normalize($offer['sku']))
                throw new \DomainException('Kaynak pazaryerindeki diğer ilanların barkod ve stok kodlarını kontrol edin.');
        }
        $owner=InventoryStockCard::productKeySql($this->db,'l');
        $linked=InventoryStockCard::productKeySql($this->db,'b');
        $row=$this->db->one("SELECT l.sku,l.source_quantity,l.observed_at,l.evidence FROM inventory_listings l
            LEFT JOIN inventory_links b ON b.company_id=l.company_id AND b.provider=l.provider
                AND b.source_product=l.product_key AND b.state='active'
            WHERE l.company_id=? AND l.provider=? AND l.listing_key=? AND COALESCE($linked,$owner)=?",
            [$company,$channels[$source],$offer['listingKey'],$key]);
        $evidence=$row?json_decode($row['evidence'],true,64):null;
        if(!is_array($evidence)||($evidence['identityVerified']??null)!==true||!empty($evidence['deleted'])||!empty($evidence['catalogRemoved'])
            ||$row['sku']!==$offer['sku']||strtotime($row['observed_at'])!==strtotime($offer['observedAt'])
            ||(int)$row['source_quantity']!==$offer['quantity']||in_array($evidence['saleActive']??null,[0,false],true))
            throw new \DomainException('Kaynak ilan değişti. Listeyi yenileyip yeniden deneyin.');
        $verifiedGtin=self::verifyIdentity($card,$offer,$evidence);
        $content=array_replace((array)($evidence['sourceContent']??[]),(array)($evidence['metadataContent']??[]));
        $title=self::text($evidence['metadataTitle']??$evidence['sourceTitle']??'',500);
        $attributes=self::attributes((array)($content['attributes']??[]));
        $images=array_unique(array_filter((array)($content['images']??$evidence['imageCandidates']??[]),InventoryImageCandidates::valid(...)));
        $limit=match($target){
            'ciceksepeti'=>DirectListingPublication::CICEK_IMAGE_LIMIT,
            'n11'=>10,'mediamarkt','teknosa','amazontr'=>12,default=>8,
        };
        $price=$offer['priceCents'];
        if($price!==($evidence['offerPriceCents']??null)||$price>100000000000)$price=null;
        $model=self::text($evidence['model']??'',180);
        if($model===($evidence['sourceCatalogId']??null))$model='';
        return ['source'=>$source,'target'=>$target,
            ...($verifiedGtin!==null&&in_array($target,['pttavm','pazarama','trendyol','ciceksepeti'],true)?['verifiedGtin'=>$verifiedGtin]:[]),
            ...(in_array($target,['trendyol','amazontr'],true)?['originHints'=>self::origins($evidence,$content)]:[]),
            'title'=>str_starts_with($title,'Stok kodu:')?'':$title,'description'=>self::text($content['description']??'',8000),
            'quantity'=>$offer['quantity'],'priceCents'=>$price,
            'brand'=>self::text(($evidence['brand']??'')?:($evidence['imageBrand']??''),180),'model'=>$model,
            'attributes'=>(object)$attributes,'images'=>array_slice(array_values($images),0,$limit),'vatRate'=>self::vatRate($attributes)];
    }

    private static function verifyIdentity(array $card,array $offer,array $evidence):?string
    {
        $barcode=InventoryProductMatch::barcode(trim((string)$card['barcode']));
        $barcodes=[];
        foreach(['sourceBarcode','metadataBarcode','catalogBarcode','barcode','pttGtin','pttEan'] as $field){
            if(!is_scalar($evidence[$field]??null))continue;
            $raw=trim((string)$evidence[$field]);
            $gtin=InventoryProductMatch::barcode($raw);
            if($gtin!=='')$barcodes[$gtin]??=$raw;
        }
        $sameSku=InventoryLiveSkuIdentity::normalize($card['sku'])===InventoryLiveSkuIdentity::normalize($offer['sku']);
        if(count($barcodes)>1||($barcode!==''&&$barcodes&&!isset($barcodes[$barcode]))||(!$sameSku&&!isset($barcodes[$barcode])))
            throw new \DomainException('Kaynak ilanın barkod ve stok kodu eşleşmesini kontrol edin.');
        // Do not replace a card code or reuse a marketplace-specific seller identifier.
        if(trim((string)$card['barcode'])!==''||!$sameSku||count($barcodes)!==1)return null;
        return array_values($barcodes)[0];
    }

    // Only explicit origin fields on the verified offer qualify, never a dispatch country or brand.
    private static function origins(array $evidence,array $content):array
    {
        $hints=[];
        foreach ([$evidence,$content,(array)($content['attributes']??[])] as $group) {
            foreach ($group as $key=>$value) {
                if(!is_string($key)||!preg_match('/^(?:origin|countryOfOrigin|menşe(?:i)?(?: ülke(?:si)?(?: kodu)?)?|üretim ülkesi)$/iuD',trim($key)))continue;
                $name=self::text($value,90);
                if($name!=='')$hints[]=$name;
            }
        }
        return array_values(array_unique($hints));
    }

    private static function text(mixed $value,int $limit):string
    {
        if(!is_string($value))return '';
        return InventoryListingContent::plainText(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/','',$value)??'',$limit);
    }

    private static function attributes(array $input):array
    {
        $output=[];
        foreach($input as $name=>$value){
            $name=self::text($name,180);
            $value=self::text($value,500);
            if(!preg_match('/\p{L}/u',$name)||$value===''||mb_strlen($name)>120||mb_strlen($value)>250)continue;
            if(preg_match('/(?:sku|gtin|ean|asin|barkod|barcode|menşe|origin|kategori|category|\bkodu?\b|\bid\b)/iu',$name))continue;
            // A bare number may be the source marketplace's option ID, not the option label.
            if(ctype_digit($value)&&!preg_match('/(?:\((?:cm|mm|kg|g|ay|yıl|adet|%)\)|KDV Oran[ıi]|vat ?rate)$/iuD',$name))continue;
            $output[$name]=$value;
        }
        return $output;
    }

    private static function vatRate(array $attributes):?int
    {
        $rates=[];
        foreach($attributes as $name=>$value){
            if(!preg_match('/^(?:KDV Oranı|KDV Orani|vatRate|vat rate)(?:\s*\(%\))?$/iuD',$name))continue;
            if(!preg_match('/^%?\s*(0|1|10|20)\s*%?$/D',$value,$match))return null;
            $rates[(int)$match[1]]=true;
        }
        return count($rates)===1?array_key_first($rates):null;
    }
}

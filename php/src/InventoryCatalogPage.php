<?php
declare(strict_types=1);
namespace Omnigo;

/** Normalize stock data and retain image candidates without any image I/O. */
final class InventoryCatalogPage
{
    public const LABELS=MarketplaceCatalog::LABELS;
    public const SUPPORTED=['hepsiburada','n11','idefix','pazarama','pttavm','koctas','trendyol'];
    public const IDEFIX_POOL_STATES=['ready_for_sale','waiting_vendor_approve','vendor_declined','platform_declined','decline','missing_info'];

    public static function normalize(string $provider,array $response,int $page,?int $partition=null,bool $pazaramaApproved=false,
        array $confirmedIdefixSellerSkus=[],array $confirmedIdefixOffers=[]):array
    {
        if($provider==='trendyol')return TrendyolCatalogPage::normalize($response,$page,$partition??0);
        $rows=match($provider){'n11'=>$response['content']??null,'hepsiburada'=>$response['listings']??null,'pazarama'=>$response['data']??null,'idefix'=>$response['products']??null,'koctas'=>$response['offers']??null,'pttavm'=>array_is_list($response)?$response:null,default=>null};
        if(!is_array($rows)||!array_is_list($rows))throw new \DomainException('Ürün listesinin biçimi doğrulanamadı.');
        if($provider==='pazarama'&&($response['success']??false)!==true)throw new \DomainException('Ürün sorgusu tamamlanamadı.');
        $items=[];
        foreach($rows as $r){
            $item=match($provider){
                'n11'=>['id'=>(string)($r['n11ProductId']??''),'title'=>$r['title']??'','sku'=>$r['stockCode']??'','barcode'=>$r['barcode']??'','quantity'=>$r['quantity']??null],
                'hepsiburada'=>['id'=>(string)($r['listingId']??$r['hepsiburadaSku']??''),'title'=>trim((string)($r['productName']??$r['title']??''))?:'Stok kodu: '.($r['merchantSku']??$r['hepsiburadaSku']??''),'sku'=>$r['merchantSku']??'','barcode'=>'','quantity'=>$r['availableStock']??null],
                'pazarama'=>['id'=>(string)($r['code']??''),'title'=>$r['displayName']??$r['name']??'','sku'=>$r['stockCode']??'','barcode'=>$r['code']??'','quantity'=>$r['stockCount']??null],
                'idefix'=>['id'=>(string)($r['barcode']??''),'title'=>$r['title']??'','sku'=>$r['vendorStockCode']??'','barcode'=>$r['barcode']??'','quantity'=>$r['inventoryQuantity']??null,'model'=>$r['productMainId']??'','brand'=>$r['matchedProduct']['brand']??'','modelVerified'=>true],
                'koctas'=>['id'=>(string)($r['offer_id']??''),'title'=>$r['product_title']??'','sku'=>$r['shop_sku']??'','barcode'=>self::gtin($r['product_references']??[]),'quantity'=>$r['quantity']??null],
                'pttavm'=>['id'=>(string)($r['urunId']??''),'title'=>$r['urunAdi']??'','sku'=>$r['urunKodu']??'','quantity'=>$r['miktar']??null,
                    ...self::pttIdentifiers($r)],
            };
            $item['saleActive']=$provider==='pazarama'&&$pazaramaApproved
                ?InventorySaleStatus::pazaramaApproved($r):InventorySaleStatus::fromSource($provider,$r);
            if($provider==='hepsiburada'&&$item['saleActive']===false){
                foreach(['isLocked'=>'locked','isFrozen'=>'frozen','isSuspended'=>'suspended'] as $flag=>$code){
                    if(in_array($r[$flag]??null,[true,1,'1','true'],true)){
                        $item['saleRestriction']=$code;
                        break;
                    }
                }
            }
            $item['offerPriceCents']=InventoryCatalogOfferPrice::extract($provider,$r);
            if($provider==='idefix'){
                // Only the separate seller index can prove availability. Pool approval alone cannot.
                $offer=$confirmedIdefixOffers[$item['id']]??null;
                if(isset($offer['poolOnly'])&&!array_key_exists('active',$offer)
                    &&($offer['sku']??null)===$item['sku']&&$offer['poolOnly']===($r['status']??null)
                    &&in_array($offer['poolOnly'],self::IDEFIX_POOL_STATES,true)){
                    // Planned pool values are not the seller's last known quantity or price.
                    $item['idefixPoolStatus']=$offer['poolOnly'];
                    $item['quantity']=$item['offerPriceCents']=null;
                }elseif(is_bool($offer['active']??null)&&($offer['sku']??null)===$item['sku']){
                    if(!$offer['active'])$item['saleActive']=false;
                    elseif(($r['status']??null)==='ready_for_sale')$item['saleActive']=true;
                }
            }
            if($provider==='koctas')$item['stockWriteEligible']=KoctasStockEligibility::canWrite($r);
            $item['imageCandidates']=InventoryImageCandidates::extract($r);
            $item['sourceContent']=InventoryListingContent::fromSource($r);
            if(in_array($provider,['idefix','pttavm','pazarama'],true)&&empty($item['stockHasVariants'])&&!isset($item['idefixPoolStatus'])){
                $fields=self::listingFields($provider,$r);
                if($fields)$item['listingFields']=$fields;
            }
            $item['imageBrand']=is_string($r['brandName']??null)?trim($r['brandName']):'';
            if($provider==='pazarama'||$provider==='idefix'){
                $name=$provider==='idefix'?$item['brand']:$item['imageBrand'];
                $pair=ListingBrandDirectory::pair($provider,$r['brandId']??null,$name);
                if($pair)$item['marketplaceBrand']=$pair;
            }
            if($provider==='hepsiburada')$item['sourceCatalogId']=trim((string)($r['hepsiburadaSku']??''));
            if($provider==='koctas')$item['invoiceCatalogId']=ShipmentProductCode::normalize($r['product_sku']??null);
            $item['invoiceModel']=ShipmentSourceProduct::model($r);
            $display=match($provider){
                'koctas'=>InventoryMarketplaceIdentifiers::mirakl($r),
                'pttavm'=>empty($r['variantListesi'])?['barcode'=>$r['barkod']??null,'ean'=>$r['ean']??null,'gtin'=>$r['gtin']??null]:[],
                'hepsiburada'=>['barcode'=>$r['barcode']??null],
                default=>[],
            };
            foreach(['sku','barcode'] as $field){
                if(is_string($item[$field])&&trim($item[$field])!==$item[$field])$display[$field]=$item[$field];
            }
            if($display)$item['displayIdentifiers']=$display;
            foreach(['id','title','sku','barcode'] as $field)$item[$field]=trim((string)$item[$field]);
            if($provider==='idefix'&&($confirmedIdefixSellerSkus[$item['id']]??null)===$item['sku'])
                $item['confirmedIdefixSellerSku']=$item['sku'];
            if($item['quantity']!==null){$q=filter_var($item['quantity'],FILTER_VALIDATE_INT);if($q===false||$q<0)throw new \DomainException('Kaynak stok adedi doğrulanamadı.');$item['quantity']=$q;}
            $item['aliases']=!empty($item['pttIdentifierConflict'])?[]:array_values(array_unique(array_filter([$item['sku'],$item['barcode'],(string)($r['hepsiburadaSku']??''),(string)($r['product_sku']??''),(string)($r['productMainId']??''),$item['stockBarcode']??(string)($r['barkod']??'')])));
            // A parent stock quantity cannot represent several independent variants.
            if($provider==='pttavm'&&!empty($r['variantListesi'])){
                foreach($r['variantListesi'] as $variant){
                    $barcode=trim((string)($variant['variantBarkod']??''));if($barcode==='')throw new \DomainException('Varyant kimliği eksik.');
                    $quantity=filter_var($variant['miktar']??null,FILTER_VALIDATE_INT);if($quantity===false||$quantity<0)throw new \DomainException('Varyant stok adedi doğrulanamadı.');
                    $items[]=[...$item,'id'=>$item['id'].':'.$barcode,'barcode'=>$barcode,'sku'=>$item['sku'],'quantity'=>$quantity,'title'=>$item['title'].' '.trim(($variant['variant1Deger']??'').' '.($variant['variant2Deger']??'')),'aliases'=>[$item['sku']],'imageCandidates'=>InventoryImageCandidates::extract($variant),'sourceContent'=>array_replace($item['sourceContent'],InventoryListingContent::fromSource($variant)),'offerPriceCents'=>null];
                }
            }else $items[]=$item;
        }
        $next=match($provider){
            'n11'=>$page+1<(int)($response['totalPages']??throw new \DomainException('Sayfa sayısı eksik.')),
            'hepsiburada'=>($page+1)*100<(int)($response['totalCount']??throw new \DomainException('Ürün sayısı eksik.')),
            'pazarama'=>($response['hasNextPage']??false)===true,
            'koctas'=>($page+1)*100<(int)($response['total_count']??throw new \DomainException('Ürün sayısı eksik.')),
            // The idefix pool endpoint has no total: continue through its final empty page.
            'idefix'=>count($rows)>0,
            'pttavm'=>count($rows)>0,
            default=>false,
        };
        $totalPages=match($provider){
            'n11'=>max(1,(int)$response['totalPages']),
            'hepsiburada'=>max(1,(int)ceil((int)$response['totalCount']/100)),
            'koctas'=>max(1,(int)ceil((int)$response['total_count']/100)),
            default=>null,
        };
        $result=['items'=>$items,'next'=>$next,'totalPages'=>$totalPages];
        if($provider==='pazarama'&&!$pazaramaApproved&&$page===0&&$rows===[]
            &&($response['totalCount']??null)===0&&($response['hasNextPage']??null)===false){
            $result['verifiedEmpty']=true;
        }
        if($provider==='pttavm'){
            $accepted=array_filter($items,static fn(array $item):bool=>
                strtolower($item['title'])!=='deneme'||strtolower($item['sku'])!=='deneme'||strtolower($item['barcode'])!=='deneme');
            if(count($accepted)!==count($items)){
                // Cursors track the original provider page, including intentionally skipped rows.
                $result['sourceIds']=array_column($items,'id');
                $result['items']=array_values($accepted);
            }
        }
        return $result;
    }

    // Only explicit catalog values qualify. Shipping countries, dimensions, names and
    // delivery estimates are not evidence of origin, package volume or dispatch time.
    public static function listingFields(string $provider,array $row,?array $variant=null):array
    {
        $values=[];$codes=[];
        foreach($variant===null?[$row]:[$row,$variant] as $source){
            // PTT's old main and subcategory IDs are placeholders, not the current leaf.
            if($provider==='pttavm'&&array_key_exists('yeniKategoriId',$source)){
                $values['categoryId'][]=$source['yeniKategoriId'];
            }else{
                $values['categoryId'][]=$source['categoryId']??null;
                $values['categoryId'][]=$source['category_id']??null;
                $values['categoryId'][]=$source['category']['id']??null;
            }
            $values['vatRate'][]=$source['vatRate']??null;
            if($provider==='pttavm')$values['vatRate'][]=$source['kdvOran']??null;
            if($provider==='pazarama'){
                $values['categoryId'][]=$source['CategoryId']??null;
                $values['vatRate'][]=$source['VatRate']??null;
                $values['desi'][]=$source['Desi']??null;
            }
            if(in_array($provider,['pttavm','pazarama','idefix'],true))$values['desi'][]=$source['desi']??null;
            if($provider==='idefix')$values['preparingDay'][]=$source['deliveryDuration']??null;
            $values['origin'][]=$source['origin']??null;
            $values['origin'][]=$source['countryOfOrigin']??null;
            if($provider==='trendyol'&&is_array($source['attributes']??null)&&array_is_list($source['attributes'])){
                foreach($source['attributes'] as $attribute){
                    if(is_array($attribute)&&is_int($attribute['attributeId']??null)&&is_int($attribute['attributeValueId']??null)
                        &&$attribute['attributeId']>0&&$attribute['attributeId']!==1192&&$attribute['attributeValueId']>0){
                        $codes[$attribute['attributeId']][$attribute['attributeValueId']]=true;
                    }
                    if(!is_array($attribute)||($attribute['attributeId']??null)!==1192||
                        !in_array($attribute['attributeName']??null,['Menşei','Menşe'],true))continue;
                    $values['origin'][]=$attribute['attributeValue']??null;
                }
            }
        }
        $result=[];
        foreach($values as $key=>$candidates){
            foreach($candidates as $raw){
                if($raw===null||$raw==='')continue;
                $value=self::listingField($provider,$key,$raw);
                if($value===null||(isset($result[$key])&&$result[$key]!==$value)){
                    // A conflicting variant, duplicate alias or invalid value disqualifies just this field.
                    unset($result[$key]);
                    break;
                }
                $result[$key]=$value;
            }
        }
        if(isset($result['categoryId'])&&count($codes)<=50)foreach($codes as $id=>$options){
            if(count($options)===1)$result['attributeIds'][]=['name'=>(string)$id,'value'=>(string)array_key_first($options)];
        }
        return $result;
    }

    // Validate the normalized payload at the storage boundary as well as during import.
    public static function verifiedListingFields(string $provider,array $fields):array
    {
        $result=[];
        foreach(['categoryId','desi','preparingDay','origin','vatRate'] as $key){
            if(!isset($fields[$key]))continue;
            $value=self::listingField($provider,$key,$fields[$key]);
            if($value!==null)$result[$key]=$value;
        }
        if($provider==='trendyol'&&isset($result['categoryId'])&&is_array($fields['attributeIds']??null)
            &&count($fields['attributeIds'])<=50){
            $seen=[];
            foreach($fields['attributeIds'] as $pair){
                if(!is_string($pair['name']??null)||!is_string($pair['value']??null)
                    ||!preg_match('/^[1-9][0-9]{0,9}$/D',$pair['name'])||!preg_match('/^[1-9][0-9]{0,9}$/D',$pair['value'])
                    ||$pair['name']==='1192'||isset($seen[$pair['name']]))return $result;
                $seen[$pair['name']]=['name'=>$pair['name'],'value'=>$pair['value']];
            }
            if($seen)$result['attributeIds']=array_values($seen);
        }
        return $result;
    }

    private static function listingField(string $provider,string $key,mixed $raw):string|int|float|null
    {
        if(!is_string($raw)&&!is_int($raw)&&!is_float($raw))return null;
        $text=trim((string)$raw);
        if($key==='categoryId'){
            if(is_float($raw))return null;
            return match($provider){
                'pazarama'=>preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD',$text)
                    &&$text!=='00000000-0000-0000-0000-000000000000'?strtolower($text):null,
                'pttavm'=>preg_match('/^[1-9][0-9]{0,8}$/D',$text)?$text:null,
                'idefix','trendyol'=>preg_match('/^[1-9][0-9]{0,9}$/D',$text)?$text:null,
                default=>null,
            };
        }
        if($key==='origin'){
            $code=strtoupper($text);
            return preg_match('/^[A-Z]{2}$/D',$code)&&str_contains(self::COUNTRIES,' '.$code.' ')?$code:null;
        }
        if(!preg_match('/^(?:0|[1-9][0-9]{0,2})(?:[.,][0-9]{1,6})?$/D',$text))return null;
        $number=(float)str_replace(',','.',$text);
        if(is_float($raw)&&$number!==$raw)return null;
        if($number!==floor($number))return $key==='desi'&&in_array($provider,['pttavm','idefix'],true)&&$number>=0.01&&$number<=300?$number:null;
        $value=(int)$number;
        return match($key){
            'vatRate'=>in_array($value,[0,1,10,20],true)?$value:null,
            'desi'=>in_array($provider,['pttavm','pazarama','idefix'],true)&&$value>=1&&$value<=300?$value:null,
            'preparingDay'=>$provider==='idefix'&&$value<=30?$value:null,
            default=>null,
        };
    }

    private const COUNTRIES=' AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BV BW BY BZ'
        .' CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FM FO FR'
        .' GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IM IN IO IQ IR IS IT JE JM JO JP'
        .' KE KG KH KI KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ MR MS MT MU MV MW MX MY MZ'
        .' NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PW PY QA RE RO RS RU RW'
        .' SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SY SZ TC TD TF TG TH TJ TK TL TM TN TO TR TT TV TW TZ'
        .' UA UG UM US UY UZ VA VC VE VG VI VN VU WF WS YE YT ZA ZM ZW ';

    /** PTT's write barcode can be a legacy merchant key, independent of the product's EAN. */
    private static function pttIdentifiers(array $row):array
    {
        $stock=is_string($row['barkod']??null)?trim($row['barkod']):'';
        $fields=['stockBarcode'=>$stock,'stockHasVariants'=>!empty($row['variantListesi'])];
        if($fields['stockHasVariants'])return $fields+['barcode'=>''];
        $read=static fn(mixed $value):string=>InventoryBarcodeIdentity::barcode(is_int($value)?(string)$value:$value);
        $gtin=$read($row['gtin']??null);
        $ean=$read($row['ean']??null);
        $fields+=['pttGtin'=>$gtin,'pttEan'=>$ean];
        $explicit=$gtin!==''?$gtin:$ean;
        $product=$explicit!==''?$explicit:$read($row['barkod']??null);
        $conflict=($gtin!==''&&$ean!==''&&InventoryBarcodeIdentity::code($gtin)!==InventoryBarcodeIdentity::code($ean))
            ||(InventoryCatalog::validGtin($stock)&&InventoryCatalog::validGtin($product)
                &&InventoryBarcodeIdentity::code($stock)!==InventoryBarcodeIdentity::code($product));
        // Keep non-GTIN merchant references as evidence. Invalid numeric identifiers cannot establish a match.
        if($conflict||($explicit!==''&&ctype_digit($explicit)&&!InventoryCatalog::validGtin($explicit)))$product='';
        return $fields+['barcode'=>$product,'pttIdentifierConflict'=>$conflict];
    }

    private static function gtin(array $refs):string
    {
        foreach($refs as $ref)if(in_array(strtoupper((string)($ref['reference_type']??'')),['EAN','GTIN','UPC'],true)&&InventoryCatalog::validGtin((string)($ref['reference']??'')))return (string)$ref['reference'];
        return '';
    }
}

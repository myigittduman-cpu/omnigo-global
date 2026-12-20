<?php
declare(strict_types=1);
namespace Omnigo;

/** Collect independent omissions before the existing channel payload and schema checks. */
final class MarketplacePublicationRequirements
{
    /** Check only the ordered photos that will be sent. Gallery references are checked by the image signer. */
    public static function imageIssues(array $draft,int $deadline,?\Closure $read=null):array
    {
        $input=$draft['publicationDraft']??[];
        $images=array_slice(DirectListingPublication::draftImages($input),0,DirectListingPublication::CICEK_IMAGE_LIMIT);
        $read??=static fn(string $url,int $until):string=>(new InventoryImageHttp())->get($url,$until);
        $issues=[];
        foreach($images as $index=>$url){
            if(str_starts_with($url,'gallery:'))continue;
            $label=($index+1).'. görsel';
            if(time()+2>=$deadline){
                $issues[]=$label.' ve sonraki bağlantılar kontrol edilemedi. Önizlemeyi yenileyin';
                break;
            }
            try{
                $bytes=$read($url,min($deadline,time()+5));
                $meta=@getimagesizefromstring($bytes);
                if(!$meta||!in_array($meta[2],[IMAGETYPE_JPEG,IMAGETYPE_PNG,IMAGETYPE_WEBP],true))
                    $issues[]=$label.' için geçerli bir ürün fotoğrafı seçin';
                unset($bytes);
            }catch(SyncFailure|\DomainException $error){
                $issues[]=$error instanceof SyncFailure&&in_array($error->httpStatus,[404,410],true)
                    ?$label.' bulunamadı. Galeriden seçin veya bağlantıyı değiştirin'
                    :$label.' doğrulanamadı. Bağlantıyı kontrol edip tekrar deneyin';
            }
        }
        return $issues;
    }

    /** @return list<string> */
    public static function missing(string $provider,array $card,array $draft,array $categoryFields=[]):array
    {
        $direct=in_array($provider,DirectListingPublication::PROVIDERS,true);
        $input=$draft[$direct?'publicationDraft':'submissionFields']??[];
        $seller=$draft['sellerFields']??[];
        $catalog=$provider==='n11'&&!in_array(trim((string)($seller['catalogId']??'')),['','0'],true);
        $missing=[];
        $require=static function(bool $ok,string $label)use(&$missing):void{
            if(!$ok)$missing[]=$label;
        };
        $filled=static fn(mixed $value):bool=>is_scalar($value)&&trim((string)$value)!=='';
        $range=static fn(mixed $value,int $min,int $max):bool=>is_int($value)&&$value>=$min&&$value<=$max;
        $barcode=$card['barcode']??'';
        $valid=is_string($barcode)&&InventoryCatalog::validGtin($barcode);
        $quantity=$draft['quantity']??null;
        $price=$draft['priceCents']??null;
        $require(is_int($quantity)&&$quantity>=($provider==='pttavm'?1:0),'Stok adedi');
        $require(is_int($price)&&$price>($provider==='pttavm'?100:0),'Satış fiyatı');
        if($provider!=='koctas'){
            $require($filled($draft['title']??null),'İlan başlığı');
            $require($filled($draft['categoryId']??null),'Kategori');
            if(!$direct)$require($filled($draft['description']??null),'Ürün açıklaması');
            if(!$catalog)$require($direct?DirectListingPublication::draftImages($input)!==[]:!empty($input['images']),'Ürün görselleri');
            if(!$direct){
                $vat=$draft['vatRate']??null;
                $require($provider==='hepsiburada'?$range($vat,0,100):in_array($vat,[0,1,10,20],true),'KDV oranı');
                if($provider!=='n11')$require($filled($draft['brandId']??null),'Marka');
            }
        }
        if(in_array($provider,['hepsiburada','koctas','teknosa','mediamarkt'],true)){
            $require($valid&&strlen($barcode)===13,'Kart barkodu (EAN-13)');
        }elseif($catalog||in_array($provider,['idefix','amazontr'],true)){
            $require($valid,'Kart barkodu (GTIN)');
        }
        if(in_array($provider,['n11','idefix','koctas'],true))
            $require($range($input['preparingDay']??null,0,30),'Kargoya hazırlık süresi');
        switch($provider){
            case 'pttavm':
            case 'pazarama':
                $code=trim((string)($seller['barcode']??''));
                $require($code===''?$valid:InventoryCatalog::validGtin($code)||
                    preg_match('/^(?=.*[A-Za-z])[A-Za-z0-9._-]{1,40}$/D',$code)===1,'Satıcı barkodu veya GTIN');
                $desi=$input['desi']??null;
                if($provider==='pttavm')
                    $require((is_float($desi)||is_int($desi))&&$desi>=0&&$desi<=300,'Desi (0–300)');
                else $require($range($desi,1,300),'Desi (1–300 tam sayı)');
                break;
            case 'ciceksepeti':
                $require($valid||$filled($input['sellerBarcode']??null),'Satıcı barkodu veya GTIN');
                $description=html_entity_decode(strip_tags((string)($draft['description']??'')),ENT_QUOTES|ENT_HTML5,'UTF-8');
                $require(mb_strlen(trim($description),'UTF-8')>=30,'Ürün açıklaması (en az 30 karakter)');
                $require(in_array($input['deliveryType']??null,[1,2,3],true),'Teslimat tipi');
                $require(in_array($input['deliveryMessageType']??null,[1,4,5,6,7,13,18,19],true),'Teslimat süresi');
                foreach($categoryFields as $field){
                    if(!empty($field['required']))$require($filled($input['fields'][$field['id']]??null),$field['label']);
                }
                break;
            case 'trendyol':
                $code=$input['trendyolBarcode']??'';
                $require($code===''?$valid:TrendyolListingPayload::validBarcode($code),'İlan barkodu veya GTIN');
                $require(preg_match('/^[A-Z]{2}$/D',$input['origin']??'')===1,'Menşe ülke kodu');
                break;
            case 'n11':
                $require($filled($draft['shippingTemplate']??null),'Teslimat şablonu');
                break;
            case 'hepsiburada':
                $require($range($input['warranty']??null,0,240),'Garanti süresi (ay)');
                $weight=$input['weight']??null;
                $require((is_int($weight)||is_float($weight))&&$weight>0&&$weight<=300,'Paket ağırlığı (kg)');
                break;
            case 'koctas':
            case 'mediamarkt':
            case 'teknosa':
                $require($filled($input['condition']??null),'Ürün durum kodu');
                $require($filled($provider==='koctas'?($draft['shippingTemplate']??null):($input['logisticClass']??null)),'Lojistik sınıfı kodu');
                if($direct)$require($range($input['leadTime']??null,0,30),'Kargoya hazırlık süresi');
                break;
        }
        return array_values(array_unique($missing));
    }
}

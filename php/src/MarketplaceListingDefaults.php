<?php
declare(strict_types=1);
namespace Omnigo;

/** Read-only editor defaults. Never reuse another channel's identifiers or shipping commitments. */
final class MarketplaceListingDefaults
{
    private const TARGETS=['idefix','pttavm','pazarama','trendyol','amazontr','mediamarkt','teknosa'];
    private const SOURCES=['hepsiburada','idefix','trendyol','n11','pazarama','pttavm','amazontr','mediamarkt','teknosa'];

    public static function read(Database $db,int $company,array $card,array $hb,array $data):array
    {
        if((int)($card['company_id']??0)!==$company||!empty($data['variants'])||
            (new UpcomingPayoutStore($db))->fiesta()!==$company||!InventoryWorkflow::enabled($db,$company))return [];
        $key=$card['product_key'];
        if($db->one('SELECT 1 FROM inventory_removed_products WHERE company_id=? AND product_key=?',[$company,$key]))return [];
        $sku=InventoryLiveSkuIdentity::normalize($card['sku']);
        if($sku==='')return [];
        $gtin=InventoryProductMatch::barcode((string)($card['barcode']??''));
        $owner=InventoryStockCard::productKeySql($db,'l',includeOrderMatches:false);
        $linked=InventoryStockCard::productKeySql($db,'b',includeOrderMatches:false);
        $rows=$db->all("SELECT l.provider,l.sku,l.evidence,l.source_quantity,l.observed_at FROM inventory_listings l
            LEFT JOIN inventory_links b ON b.company_id=l.company_id AND b.provider=l.provider
                AND b.source_product=l.product_key AND b.state='active'
            WHERE l.company_id=? AND COALESCE($linked,$owner)=? AND l.remote_id<>'' AND l.remote_id NOT LIKE 'order-sku:%'
            AND NOT EXISTS(SELECT 1 FROM inventory_removed_products r WHERE r.company_id=l.company_id AND r.product_key=l.product_key)",
            [$company,$key]);
        $since=[];
        foreach($db->all('SELECT provider,started_at,completed_at FROM inventory_catalog_verified_passes WHERE company_id=?',[$company]) as $pass){
            if((int)$pass['completed_at']>=(int)$pass['started_at'])$since[$pass['provider']]=(int)$pass['started_at'];
        }
        foreach($db->all("SELECT kind,updated FROM records WHERE company_id=? AND kind LIKE 'integration_%'",[$company]) as $conn){
            $provider=substr($conn['kind'],12);
            $since[$provider]=max($since[$provider]??0,strtotime($conn['updated'])?:0);
        }
        $channels=[];
        foreach($rows as $row){
            $p=array_search($row['provider'],InventoryCatalogPage::LABELS,true);
            $time=strtotime($row['observed_at']??'');
            if(!in_array($p,self::SOURCES,true)||!$time||$time<max($since[$p]??0,time()-86400))continue;
            $e=json_decode($row['evidence'],true,64);
            if(!is_array($e)||($e['identityVerified']??null)!==true||!empty($e['deleted'])||!empty($e['catalogRemoved'])||
                !empty($e['stockHasVariants'])||!empty($e['barcodeConflict'])||!empty($e['idefixPoolStatus']))continue;
            $sellerSku=InventoryLiveSkuIdentity::normalize($row['sku']);
            $exact=false;
            foreach(['barcode','sourceBarcode','metadataBarcode','catalogBarcode','pttEan'] as $field){
                $value=$e[$field]??'';
                if(!is_string($value)||$value==='')continue;
                $barcode=InventoryProductMatch::barcode($value);
                if($barcode==='')continue;
                if($gtin===''||$barcode!==$gtin)continue 2;
                $exact=true;
            }
            if($sellerSku!==$sku&&!($p==='pttavm'&&$exact&&preg_match('/^'.preg_quote($sku,'/').'-[0-9]+$/D',$sellerSku)))continue;
            if($p==='hepsiburada'&&(!$exact||empty($hb['matchesCard'])||($e['sourceCatalogId']??'')!==$hb['catalogSku']))continue;
            $channels[$p][]=self::extract($p,$row,$e,$exact,$time);
        }
        $offers=[];
        foreach(self::SOURCES as $p){
            $items=$channels[$p]??[];
            if(count($items)>1)$items=array_values(array_filter($items,static fn(array $item):bool=>$item['active']));
            if(count($items)===1)$offers[$p]=$items[0];
        }
        $source=($hb['matchesCard']??false)===true?($hb['prefill']??[]):[];
        $common=['brand'=>self::text($card['brand']??'',180)?:($source['brandId']??'')];
        foreach(['categoryName','images','vatRate','description'] as $name){
            if(isset($source[$name]))$common[$name]=$source[$name];
        }
        $unique=[];
        foreach($offers as $p=>$offer){
            if(!$offer['exact'])continue;
            if($offer['active']){
                if(!empty($offer['description']))$common['description']??=$offer['description'];
                if(!empty($offer['images']))$common['images']??=$offer['images'];
                foreach($offer['colors']??[] as $color)$unique['color'][mb_strtolower($color)]=$color;
            }
            foreach(['brand','categoryName','vatRate','origin','desi'] as $name){
                if(isset($offer[$name])&&$offer[$name]!=='')$unique[$name][mb_strtolower((string)$offer[$name])]=$offer[$name];
            }
        }
        foreach($unique as $name=>$choices){
            if(count($choices)===1&&(!isset($common[$name])||$common[$name]===''))$common[$name]=reset($choices);
        }
        if(!isset($unique['color'])&&$gtin!==''&&$common['brand']!==''&&
            array_filter($offers,static fn(array $o):bool=>$o['exact']&&$o['active'])){
            $common['color']=self::reviewedColor($db,$company,$key,$sku,$gtin,$common['brand']);
        }
        $origin=$data['details']['origin']??'';
        $manual=InventoryCatalogPage::verifiedListingFields('trendyol',['origin'=>$origin]);
        if(isset($manual['origin']))$common['origin']=$manual['origin'];
        $volume=InventoryCatalogPage::verifiedListingFields('pttavm',['desi'=>$data['details']['desi']??null]);
        if(isset($volume['desi']))$common['desi']=$volume['desi'];
        $base=array_intersect_key($common,array_flip(['brand','categoryName','description','images','vatRate']));
        $terms=($offers['hepsiburada']['active']??false)?$offers['hepsiburada']:[];
        $result=[];
        foreach(self::TARGETS as $p){
            $offer=$offers[$p]??[];
            $defaults=$base;
            if(in_array($p,['pazarama','trendyol'],true)&&!empty($common['color']))$defaults['color']=$common['color'];
            foreach(['categoryId','categoryName','images','description','vatRate','attributeIds'] as $name)
                if(isset($offer[$name]))$defaults[$name]=$offer[$name];
            if(empty($defaults['brand'])&&!empty($offer['brand']))$defaults['brand']=$offer['brand'];
            if($p==='pttavm')$defaults['brandId']=$defaults['brand'];
            if($p==='mediamarkt'&&isset($common['desi']))$defaults['packageDesi']=$common['desi'];
            $pair=$offer['pair']??null;
            if($pair&&mb_strtolower($pair['name'])===mb_strtolower($defaults['brand']))$defaults['brandId']=$pair['id'];
            foreach(['priceCents','quantity'] as $name){
                $value=$offer[$name]??$terms[$name]??null;
                if($value!==null)$defaults[$name]=$value;
            }
            if($p==='idefix')$defaults['submissionFields']['preparingDay']=$offer['preparingDay']??3;
            if($p==='trendyol'){
                $country=$manual['origin']??$offer['origin']??$common['origin']??null;
                if($country!==null)$defaults['submissionFields']['origin']=$country;
            }
            if(in_array($p,['pttavm','pazarama'],true)){
                $desi=$offer['desi']??$common['desi']??null;
                if($desi!==null&&($p==='pttavm'||(int)$desi==$desi))$defaults['submissionFields']['desi']=$desi;
            }
            $result[$p]=$defaults;
        }
        if($source){
            $extra=array_intersect_key($common,array_flip(['description','vatRate','images','categoryName']));
            if(!empty($common['brand']))$extra['brandId']=$common['brand'];
            $extra=array_diff_key($extra,$source);
            if($extra)$result['hepsiburada']=$extra;
        }
        if($terms)$result['hepsiburadaTerms']=array_intersect_key($terms,array_flip(['quantity','priceCents']));
        if(!$source&&$gtin!==''&&array_filter($offers,static fn(array $o):bool=>$o['exact']&&$o['active'])){
            $result['newHepsiburada']=['barcode'=>$card['barcode'],...$base];
        }
        return $result;
    }

    public static function colorKey(int $company,string $product):string
    {
        return hash('sha256','listing-color-v1:'.$company.':'.$product);
    }

    /** A reviewed finish is an editor hint. It never changes the product or replaces marketplace evidence. */
    private static function reviewedColor(Database $db,int $company,string $product,string $sku,string $gtin,string $brand):?string
    {
        try{
            $row=$db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',[self::colorKey($company,$product)]);
            if(!$row)return null;
            $proof=json_decode($row['preference_value'],true,8,JSON_THROW_ON_ERROR);
            if(($proof['company']??null)!==$company||($proof['product']??null)!==$product||
                ($proof['sku']??null)!==$sku||($proof['gtin']??null)!==$gtin||!is_string($proof['brand']??null)||
                mb_strtolower($brand)!==mb_strtolower($proof['brand'])||!is_array($proof['sources']??null)||
                count($proof['sources'])<2||!is_string($proof['color']??null))return null;
            $references=[];
            foreach($proof['sources'] as $url){
                if(!is_string($url)||!str_starts_with($url,'https://')||!filter_var($url,FILTER_VALIDATE_URL))return null;
                $references[strtolower((string)parse_url($url,PHP_URL_HOST))]=true;
            }
            return count($references)>1?self::color($proof['color']):null;
        }catch(\JsonException|\PDOException){
            return null;
        }
    }

    private static function color(string $value):?string
    {
        $name=trim($value);
        if(!preg_match('/^[\p{L}][\p{L} \-]{1,49}$/uD',$name)||preg_match('/^(?:diğer|diger|other|belirsiz|standart|yok|tanımsız|seçiniz|karışık)$/iuD',$name))return null;
        return preg_match('/^(?:inox|paslanmaz çelik|stainless steel)$/iuD',$name)?'Inox':$name;
    }

    private static function extract(string $p,array $row,array $e,bool $exact,int $time):array
    {
        $content=array_replace((array)($e['sourceContent']??[]),(array)($e['metadataContent']??[]));
        $fields=(array)($e['listingFields']??[]);
        $result=['exact'=>$exact,'active'=>in_array($e['saleActive']??null,[true,1],true)];
        if($time>=time()-3600){
            if(is_numeric($row['source_quantity'])&&$row['source_quantity']>=0)$result['quantity']=(int)$row['source_quantity'];
            $price=$e['offerPriceCents']??null;
            if(is_int($price)&&$price>0&&$price<=100000000000)$result['priceCents']=$price;
        }
        $pair=$e['marketplaceBrand']??[];
        $result['pair']=ListingBrandDirectory::pair($p,$pair['id']??null,$pair['name']??null);
        $result['brand']=self::text($e['brand']??'',180)?:self::text($e['imageBrand']??'',180)?:($result['pair']['name']??'');
        $category=self::text($content['category']??'',250);
        if($category!=='')$result['categoryName']=$category;
        $fields['categoryId']??=$content['categoryId']??null;
        $result+=InventoryCatalogPage::verifiedListingFields($p,$fields);
        $description=self::text($content['description']??'',8000);
        if($description!=='')$result['description']=$description;
        $images=[];
        foreach((array)($content['images']??$e['imageCandidates']??[]) as $url){
            if(!is_string($url)||!InventoryImageCandidates::valid($url))continue;
            try{TrendyolListingPayload::images([$url]);}catch(\InvalidArgumentException){continue;}
            $images[$url]=true;
            if(count($images)>=12)break;
        }
        if($images)$result['images']=array_keys($images);
        foreach((array)($content['attributes']??[]) as $name=>$value){
            $value=self::text($value,250);
            if($value==='')continue;
            if(preg_match('/^(?:renk|ürün rengi|color|colour)$/iuD',trim((string)$name))&&($color=self::color($value))!==null)
                $result['colors'][]=$color;
            if(preg_match('/^(?:KDV Oran[ıi]|vat ?rate)(?:\s*\(%\))?$/iuD',(string)$name)&&preg_match('/^%?\s*(0|1|10|20)\s*%?$/D',$value,$m))
                $fields['vatRate']??=(int)$m[1];
            if(preg_match('/^(?:origin|countryOfOrigin|menşe(?:i)?(?: ülke(?:si)?(?: kodu)?)?)$/iuD',(string)$name))$fields['origin']??=$value;
        }
        return $result+InventoryCatalogPage::verifiedListingFields($p,$fields);
    }

    private static function text(mixed $value,int $limit):string
    {
        return is_string($value)?InventoryListingContent::plainText($value,$limit):'';
    }
}

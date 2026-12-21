<?php
declare(strict_types=1);
namespace Omnigo;

/** Seller catalogue metadata and publication requests for direct integrations. */
final class DirectListingPublication
{
    public const PROVIDERS=['amazontr','ciceksepeti','mediamarkt','teknosa'];
    public const CICEK_IMAGE_LIMIT=5;
    private const MARKET=DirectMarketplaceReadClient::AMAZON_TURKEY;
    private const AMAZON='https://sellingpartnerapi-eu.amazon.com';
    private StockGatewayHttp $http;
    private array $headers;
    private string $host;
    private static ?\WeakMap $cicekFields=null;
    private static ?\stdClass $liveTransport=null;
    private object $fieldScope;

    public function __construct(private string $provider,private array $config,private int $deadline,?\Closure $transport=null)
    {
        $this->http=new StockGatewayHttp($transport);
        if($provider==='ciceksepeti')$this->fieldScope=$transport??(self::$liveTransport??=new \stdClass());
        [$this->host,$this->headers]=match($provider){
            'amazontr'=>[self::AMAZON,['x-amz-access-token: '.$this->amazonToken()]],
            'ciceksepeti'=>[$config['environment']==='sandbox'?'https://sandbox-apis.ciceksepeti.com':'https://apis.ciceksepeti.com',
                ['x-api-key: '.$config['apiKey'],'User-Agent: '.$config['sellerId']]],
            'mediamarkt'=>[$config['apiHost'],['Authorization: '.$config['apiKey']]],
            'teknosa'=>['https://teknosatr-prod.mirakl.net',['Authorization: '.$config['apiKey']]],
            default=>throw new \InvalidArgumentException('Pazaryeri geçersiz.'),
        };
    }

    private static function mirakl(string $provider):bool{return in_array($provider,['mediamarkt','teknosa'],true);}

    private function amazonToken():string
    {
        $reply=$this->http->amazonAccessToken(['grant_type'=>'refresh_token','refresh_token'=>$this->config['refreshToken'],
            'client_id'=>$this->config['clientId'],'client_secret'=>$this->config['clientSecret']],$this->deadline);
        if(!is_string($reply['access_token']??null)||$reply['access_token']==='')throw new MarketplaceStockFailure();
        return $reply['access_token'];
    }

    private function url(string $path,array $query=[]):string
    {
        if(self::mirakl($this->provider))$query['shop_id']=$this->config['shopId'];
        if($this->provider==='amazontr')$query['marketplaceIds']=self::MARKET;
        return $this->host.$path.($query?'?'.http_build_query($query,'','&',PHP_QUERY_RFC3986):'');
    }

    private function get(string $path,array $query=[]):array
    {
        return $this->http->request('GET',$this->url($path,$query),$this->headers,null,$this->deadline);
    }

    private static function categoryCode(string $value):string
    {
        if(!preg_match('/^[a-zA-Z0-9_-]{1,120}$/D',$value))throw new \InvalidArgumentException('Pazaryeri kategori kodunu kontrol edin.');
        return $value;
    }

    public function categories(string $keyword='',string $itemName=''):array
    {
        if($this->provider==='amazontr'){
            $keyword=trim($keyword);
            $itemName=trim($itemName);
            if($keyword!==''&&$itemName!=='')
                throw new \InvalidArgumentException('Amazon ürün tipi aramasında anahtar kelime ve ilan başlığı birlikte kullanılamaz.');
            // With neither filter Amazon returns all product types for the selected marketplace.
            $query=['locale'=>'tr_TR'];
            if($itemName!=='')$query+=['itemName'=>$itemName,'searchLocale'=>'tr_TR'];
            elseif($keyword!=='')$query+=['keywords'=>$keyword,'searchLocale'=>'tr_TR'];
            $rows=$this->get('/definitions/2020-09-01/productTypes',$query)['productTypes']??null;
            if(!is_array($rows)||!array_is_list($rows))throw new MarketplaceStockFailure();
            $items=[];
            foreach($rows as $row){
                $code=$row['name']??null;
                $label=$row['displayName']??'';
                $markets=$row['marketplaceIds']??[self::MARKET];
                if(!is_string($code)||trim($code)===''||!is_string($label)||!is_array($markets))
                    throw new MarketplaceStockFailure();
                if(!in_array(self::MARKET,$markets,true))continue;
                $label=trim($label);
                $items[]=['id'=>$code,'label'=>$label!==''?$label:$code,
                    'path'=>$label===''||$label===$code?$code:$label.' ('.$code.')'];
            }
            return $items;
        }
        if($this->provider==='ciceksepeti'){
            $rows=$this->get('/api/v1/Categories')['categories']??null;
            if(!is_array($rows))throw new MarketplaceStockFailure();
            $items=[];
            $walk=static function(array $nodes,string $path,int $depth)use(&$walk,&$items):void{
                if($depth>20)throw new MarketplaceStockFailure();
                foreach($nodes as $row){
                    $name=$path.$row['name'];$children=$row['subCategories']??[];
                    if($children)$walk($children,$name.' / ',$depth+1);
                    else $items[]=['id'=>(string)$row['id'],'path'=>$name];
                }
            };
            $walk($rows,'',0);
            return $items;
        }
        $rows=$this->get('/api/hierarchies')['hierarchies']??null;
        if(!is_array($rows))throw new MarketplaceStockFailure();
        $lookup=array_column($rows,null,'code');$parents=array_fill_keys(array_column($rows,'parent_code'),true);$items=[];
        foreach($lookup as $id=>$node){
            if(isset($parents[$id]))continue;
            $path=[];$visited=[];
            while($node){
                $code=(string)$node['code'];
                if(isset($visited[$code]))throw new MarketplaceStockFailure();
                $visited[$code]=true;
                $labels=array_column($node['label_translations']??[],'value','locale');
                array_unshift($path,$labels['tr_TR']??$labels['tr']??$node['label']);
                $node=$lookup[$node['parent_code']??'']??null;
            }
            $items[]=['id'=>(string)$id,'path'=>implode(' / ',$path)];
        }
        return $items;
    }

    public function fields(string $category):array
    {
        self::categoryCode($category);
        if($this->provider==='amazontr'){
            $definition=$this->get('/definitions/2020-09-01/productTypes/'.$category,
                ['requirements'=>'LISTING','locale'=>'tr_TR','sellerId'=>$this->config['sellerId']]);
            $url=$definition['schema']['link']['resource']??null;
            if(($definition['productType']??null)!==$category||!is_string($url))throw new MarketplaceStockFailure();
            $schema=$this->http->amazonProductSchema($url,$this->deadline);
            if(!is_array($schema['properties']??null)||!is_array($schema['required']??null))throw new MarketplaceStockFailure();
            $fields=[];
            foreach($schema['properties'] as $id=>$entry){
                $item=$entry['items']['properties']??[];
                $value=$item['value']??[];
                $simple=is_array($value)&&is_array($item)&&!array_diff(array_keys($item),['marketplace_id','language_tag','value']);
                [$type,$options,$custom]=$simple?self::amazonValueOptions($value):['json',[],false];
                $fields[]=['id'=>$id,'label'=>$entry['title']??$id,'required'=>in_array($id,$schema['required'],true),
                    'type'=>$type,'local'=>isset($item['language_tag']),'market'=>isset($item['marketplace_id']),
                    'options'=>$options,...($custom?['custom'=>true]:[]),'description'=>$entry['description']??''];
            }
            return $fields;
        }
        if($this->provider==='ciceksepeti'){
            // Use closure identity so mocks never share state with the live transport or each other.
            self::$cicekFields??=new \WeakMap();
            $cacheKey=implode(':',[$this->host,$this->config['sellerId'],hash('sha256',$this->config['apiKey']),$category]);
            $cached=self::$cicekFields[$this->fieldScope][$cacheKey]??null;
            if($cached!==null&&$cached['until']>time())return $cached['fields'];
        }
        $rows=$this->provider==='ciceksepeti'?$this->get('/api/v1/Categories/'.$category.'/attributes')['categoryAttributes']??null
            :$this->get('/api/products/attributes',['hierarchy'=>$category,'with_roles'=>'true'])['attributes']??null;
        if(!is_array($rows)||($this->provider==='ciceksepeti'&&!array_is_list($rows)))throw new MarketplaceStockFailure();
        $out=[];
        foreach($rows as $row){
            if(!is_bool($row['required']??null))throw new MarketplaceStockFailure();
            if($this->provider==='ciceksepeti'){
                if(!is_scalar($row['attributeId']??null)||!is_string($row['attributeName']??null)||
                    !is_array($row['attributeValues']??[])||!array_is_list($row['attributeValues']??[]))throw new MarketplaceStockFailure();
                foreach($row['attributeValues']??[] as $value)
                    if(!is_scalar($value['id']??null)||!is_string($value['name']??null))throw new MarketplaceStockFailure();
                $options=array_map(static fn($x)=>['id'=>(string)$x['id'],'label'=>$x['name']],$row['attributeValues']??[]);
                $out[]=['id'=>(string)$row['attributeId'],'label'=>$row['attributeName'],'required'=>$row['required'],'type'=>'option','options'=>$options];
            }else{
                $role=$row['roles'][0]['type']??'';
                if($role==='UNIQUE_IDENTIFIER'&&($row['roles'][0]['parameters'][0]['value']??null)!=='EAN')$role='';
                $out[]=['id'=>$row['code'],'label'=>$row['label'],'required'=>$row['required'],'type'=>$row['type'],
                    'role'=>$role,'valuesList'=>$row['values_list']??null];
            }
        }
        if($this->provider==='ciceksepeti'){
            $now=time();
            $entries=array_filter(self::$cicekFields[$this->fieldScope]??[],static fn($item)=>$item['until']>$now);
            if(count($entries)>=64)array_shift($entries);
            $entries[$cacheKey]=['until'=>$now+120,'fields'=>$out];
            self::$cicekFields[$this->fieldScope]=$entries;
        }
        return $out;
    }

    public function values(string $code):array
    {
        if(!self::mirakl($this->provider))throw new \InvalidArgumentException('Bu alanın seçenekleri kategoriyle birlikte gelir.');
        $rows=$this->get('/api/values_lists',['code'=>self::categoryCode($code)])['values_lists']??null;
        if(!is_array($rows))throw new MarketplaceStockFailure();
        foreach($rows as $row){
            if(($row['code']??null)!==$code)continue;
            return array_map(static function($x){
                $labels=array_column($x['label_translations']??[],'value','locale');
                return ['id'=>$x['code'],'label'=>$labels['tr_TR']??$labels['tr']??$x['label']];
            },$row['values']??[]);
        }
        throw new MarketplaceStockFailure();
    }

    private function itemUrl(string $sku,array $query=[]):string
    {
        if($sku==='.'||$sku==='..')throw new \DomainException('Stok kodunu kontrol edin.');
        return $this->url('/listings/2021-08-01/items/'.rawurlencode($this->config['sellerId']).'/'.rawurlencode($sku),$query);
    }

    public function prepare(array $card,array $draft,array $input):array
    {
        $input=self::draftFields($input,$this->provider);
        $category=self::categoryCode($draft['categoryId']);
        $sku=StockGatewayReceipt::code($card['sku']);
        $cardBarcode=$card['barcode']??'';
        $sellerBarcode=$input['sellerBarcode']??'';
        $barcode=$sellerBarcode!==''?$sellerBarcode:$cardBarcode;
        if($sellerBarcode===''&&(!is_string($barcode)||!InventoryCatalog::validGtin($barcode))){
            $message=$this->provider==='ciceksepeti'?'Çiçeksepeti için satıcı barkodunu girin.':'Stok kartında geçerli barkod gerekiyor.';
            throw new \DomainException($message);
        }
        $images=$input['images'];
        if($this->provider==='ciceksepeti'&&$this->config['environment']==='production')
            $images=array_slice($images,0,self::CICEK_IMAGE_LIMIT);
        if(!$images)throw new \DomainException('En az bir ürün görseli seçin.');
        foreach($images as $image){
            if(!filter_var($image,FILTER_VALIDATE_URL)||!InventoryImageCandidates::valid($image))
                throw new \DomainException('Her ürün görseli için herkese açık bir HTTPS adresi girin.');
        }
        $title=trim($draft['title']);$description=trim($draft['description']);$price=$draft['priceCents'];$quantity=$draft['quantity'];
        if($title===''||!is_int($price)||$price<=0||!is_int($quantity))throw new \DomainException('İlan başlığı, satış fiyatı ve stok adedi gerekiyor.');
        $fields=$this->fields($category);
        $form=$input['fields']??[];
        if(!is_array($form)||count($form)>400)throw new \InvalidArgumentException('Kategori alanlarını kontrol edin.');
        $missing=[];$attributes=[];$payload=[];$valuesByList=[];
        $imageFields=[];
        if($this->provider==='amazontr'){
            $locale=['marketplace_id'=>self::MARKET,'language_tag'=>'tr_TR'];
            $auto=['item_name'=>[['value'=>$title,...$locale]],'product_description'=>[['value'=>$description,...$locale]],
                'externally_assigned_product_identifier'=>[['type'=>match(strlen($barcode)){8=>'ean',12=>'upc',13=>'ean',default=>'gtin'},'value'=>$barcode,'marketplace_id'=>self::MARKET]],
                'fulfillment_availability'=>[['fulfillment_channel_code'=>'DEFAULT','quantity'=>$quantity]],
                'purchasable_offer'=>[['marketplace_id'=>self::MARKET,'currency'=>'TRY','audience'=>'ALL','our_price'=>[['schedule'=>[['value_with_tax'=>$price/100]]]]]]];
            $fieldIds=array_column($fields,'id');
            if(array_diff(['externally_assigned_product_identifier','fulfillment_availability','purchasable_offer'],$fieldIds))
                throw new \DomainException('Amazon ürün tipi barkod, stok ve fiyat bilgilerinin birlikte gönderimini desteklemiyor.');
            $secondary=array_filter($fieldIds,static fn($id)=>preg_match('/^other_product_image_locator_[1-8]$/D',$id));
            natsort($secondary);
            $slots=['main_product_image_locator',...array_values($secondary)];
            if(count($images)>count($slots)||!in_array($slots[0],$fieldIds,true))
                throw new \DomainException('Amazon ürün tipi seçilen görsel sayısını desteklemiyor.');
            foreach($images as $index=>$image){
                $id=$slots[$index];
                $auto[$id]=[['media_location'=>$image,'marketplace_id'=>self::MARKET]];
            }
            if(!empty($card['brand']))$auto['brand']=[['value'=>$card['brand'],...$locale]];
            if($description==='')unset($auto['product_description']);
        }elseif(self::mirakl($this->provider)&&count($images)>1){
            $main=array_column(array_filter($fields,static fn($field)=>$field['role']==='MAIN_IMAGE'),'id');
            $secondary=array_column(array_filter($fields,static fn($field)=>
                $field['role']!=='MAIN_IMAGE'&&($field['role']==='ADDITIONAL_IMAGE'||strtoupper($field['type'])==='IMAGE')),'id');
            natsort($secondary);
            $slots=[...$main,...array_values($secondary)];
            if(count($main)!==1||count($images)>count($slots))
                throw new \DomainException('Pazaryerinin kategori şemasında seçilen görseller için yeterli görsel alanı yok.');
            foreach($images as $index=>$image)$imageFields[$slots[$index]]=$image;
        }
        foreach($fields as $field){
            $id=$field['id'];$raw=$form[$id]??'';
            if(!is_string($raw)||strlen($raw)>16000)throw new \InvalidArgumentException('Kategori alanı geçersiz.');
            if($this->provider==='amazontr'){
                $value=$auto[$id]??null;
                // Stale category JSON must not replace card identity, offer terms or the selected gallery.
                if($value===null&&trim($raw)!==''&&!preg_match('/_image_locator(?:_[0-9]+)?$/D',$id))
                    $value=self::amazonAttribute($field,$raw);
                if($value!==null)$attributes[$id]=$value;
                elseif($field['required'])$missing[]=$field['label'];
                continue;
            }
            if($this->provider==='ciceksepeti'){
                if($raw!==''&&(!ctype_digit($raw)||!in_array($raw,array_column($field['options'],'id'),true)))
                    throw new \DomainException($field['label'].' için listedeki değerlerden birini seçin.');
                if($raw!=='')$attributes[]=['id'=>(int)$id,'valueId'=>(int)$raw];
                elseif($field['required'])$missing[]=$field['label'];
                continue;
            }
            $raw=$imageFields[$id]??match($field['role']){
                'CATEGORY'=>$category,'SHOP_SKU'=>$sku,'TITLE'=>$title,'DESCRIPTION'=>$description,
                'UNIQUE_IDENTIFIER'=>$barcode,'MAIN_IMAGE'=>$images[0],default=>trim($raw),
            };
            if($raw===''&&$field['required'])$missing[]=$field['label'];
            $list=$field['valuesList'];
            if($raw!==''&&$list!==null){
                $allowed=$valuesByList[$list]??=array_fill_keys(array_column($this->values($list),'id'),true);
                if(!isset($allowed[$raw]))throw new \DomainException($field['label'].' için listedeki değerlerden birini seçin.');
            }
            if($raw!=='')$attributes[$id]=$raw;
        }
        if($missing)throw new \DomainException('Zorunlu alanları doldurun. '.implode(', ',$missing));
        if($this->provider==='amazontr')$payload=['productType'=>$category,'requirements'=>'LISTING','attributes'=>$attributes];
        elseif($this->provider==='ciceksepeti'){
            $delivery=$input['deliveryType']??null;$message=$input['deliveryMessageType']??null;
            if(!ctype_digit($category)||!in_array($delivery,[1,2,3],true)||!in_array($message,[1,4,5,6,7,13,18,19],true))
                throw new \DomainException('Çiçeksepeti için kategori ve teslimat seçenekleri gerekiyor.');
            $plainDescription=trim(html_entity_decode(strip_tags($description),ENT_QUOTES|ENT_HTML5,'UTF-8'));
            if(mb_strlen($plainDescription,'UTF-8')<30)
                throw new \DomainException('Çiçeksepeti için ürün açıklaması düz metin olarak en az 30 karakter olmalıdır.');
            $payload=['products'=>[['productName'=>$title,'mainProductCode'=>$sku,'stockCode'=>$sku,'categoryId'=>(int)$category,
                'description'=>$description,'deliveryMessageType'=>$message,'deliveryType'=>$delivery,'stockQuantity'=>$quantity,
                'salesPrice'=>$price/100,'barcode'=>$barcode,'images'=>$images,'attributes'=>$attributes]]];
        }else{
            $condition=$input['condition'];$logistic=$input['logisticClass'];$lead=$input['leadTime'];
            if(strlen($barcode)!==13||!preg_match('/^[a-zA-Z0-9_-]{1,30}$/D',$condition)
                ||!preg_match('/^[a-zA-Z0-9_-]{1,50}$/D',$logistic)||$lead===null)
                throw new \DomainException('EAN-13, ürün durumu, lojistik sınıfı ve hazırlık süresi gerekiyor.');
            $payload=['columns'=>$attributes,'offer'=>['shop_sku'=>$sku,'product_id'=>$barcode,'product_id_type'=>'EAN',
                'state_code'=>$condition,'logistic_class'=>$logistic,'leadtime_to_ship'=>$lead,'quantity'=>$quantity,
                'price'=>$price/100,'update_delete'=>'update']];
        }
        $prepared=['sku'=>$sku,'barcode'=>$barcode,'imageCount'=>count($images),'data'=>$payload];
        if($sellerBarcode!==''&&$sellerBarcode!==$cardBarcode)$prepared['cardBarcode']=$cardBarcode;
        return $prepared;
    }

    /** Amazon groups suggested codes and their display paths in the same anyOf branch. */
    private static function amazonValueOptions(array $value):array
    {
        $type=$value['type']??null;
        $branches=isset($value['enum'])?[$value]:($value['anyOf']??$value['oneOf']??[]);
        if(!is_array($branches)||!array_is_list($branches))throw new MarketplaceStockFailure();
        $options=[];$open=false;
        foreach($branches as $branch){
            if(!is_array($branch))continue;
            $type??=$branch['type']??null;
            if(isset($branch['type'])&&$branch['type']!==$type)return ['json',[],false];
            if(!isset($branch['enum'])){
                if(isset($value['anyOf'])&&$branch===['type'=>'string'])$open=true;
                continue;
            }
            $choices=$branch['enum'];
            if(!is_array($choices)||!array_is_list($choices))throw new MarketplaceStockFailure();
            $labels=$branch['enumNames']??[];
            // Mismatched indexes cannot safely identify which code a label describes.
            if(!is_array($labels)||!array_is_list($labels)||count($labels)!==count($choices))$labels=[];
            foreach($choices as $index=>$choice){
                if(!is_string($choice)&&!is_int($choice)&&!is_float($choice))continue;
                $id=(string)$choice;
                if(trim($id)==='')continue;
                $label=$labels[$index]??null;
                $options[$id]??=['id'=>$id,'label'=>is_string($label)&&trim($label)!==''?$label:$id];
            }
        }
        if($type==='boolean')return ['boolean',[['id'=>'0','label'=>'Hayır'],['id'=>'1','label'=>'Evet']],false];
        if(!in_array($type,['string','integer','number'],true))return ['json',[],false];
        return [$type,array_values($options),$open&&$options];
    }

    private static function amazonAttribute(array $field,string $raw):array
    {
        if($field['type']==='json'){
            try{$value=json_decode($raw,true,20,JSON_THROW_ON_ERROR);}
            catch(\JsonException){$value=null;}
            if(!is_array($value)||!array_is_list($value)||!$value)
                throw new \DomainException($field['label'].' alanında boş olmayan bir JSON dizisi girin.');
            return $value;
        }
        if($field['options']&&!in_array($raw,array_column($field['options'],'id'),true)){
            // Keep saved codes allowed by an open schema, but never submit a display path as a code.
            $custom=!empty($field['custom'])&&!in_array($raw,array_column($field['options'],'label'),true)&&match($field['id']){
                'recommended_browse_nodes'=>ctype_digit($raw),
                'country_of_origin'=>preg_match('/^[A-Z]{2}$/D',$raw)===1,
                default=>true,
            };
            if(!$custom)throw new \DomainException($field['label'].' için listedeki değerlerden birini seçin.');
        }
        $value=match($field['type']){
            'integer'=>filter_var($raw,FILTER_VALIDATE_INT,FILTER_NULL_ON_FAILURE),
            'number'=>filter_var(str_replace(',','.',$raw),FILTER_VALIDATE_FLOAT,FILTER_NULL_ON_FAILURE),
            'boolean'=>$raw==='1',
            default=>$raw,
        };
        if($value===null)throw new \DomainException($field['label'].' için geçerli bir sayı girin.');
        $item=['value'=>$value];
        if($field['market'])$item['marketplace_id']=self::MARKET;
        if($field['local'])$item['language_tag']='tr_TR';
        return [$item];
    }

    public static function draftFields(mixed $input,string $provider):array
    {
        if(!is_array($input)||!is_array($input['fields']??[])||count($input['fields']??[])>400)
            throw new \InvalidArgumentException('Kategori alanlarını kontrol edin.');
        $result=[];
        if($provider==='ciceksepeti'){
            $barcode=InventoryProductConfiguration::text($input['sellerBarcode']??'',40);
            if($barcode!==''&&(!preg_match('~\A[0-9A-Za-zçÇüÜşŞöÖğĞıİ_.,;:?+!“”()* /\\\\-]{3,40}\z~uD',$barcode)
                ||preg_match('/^HBCV[0-9A-Z]{10}$/iD',$barcode)))
                throw new \InvalidArgumentException('Çiçeksepeti için 3–40 karakterli satıcı barkodunu girin.');
            $result['sellerBarcode']=$barcode;
        }
        foreach(['condition'=>30,'logisticClass'=>50] as $key=>$limit)
            $result[$key]=InventoryProductConfiguration::text($input[$key]??'',$limit);
        $result['images']=self::draftImages($input);
        $result['image']=$result['images'][0]??'';
        foreach(['deliveryType','deliveryMessageType','leadTime'] as $key){
            $value=$input[$key]??null;
            if($value!==null&&(!is_int($value)||$value<0||$value>30))
                throw new \InvalidArgumentException('Teslimat ve lojistik alanlarını kontrol edin.');
            $result[$key]=$value;
        }
        $result['fields']=[];
        foreach($input['fields']??[] as $key=>$value){
            InventoryProductConfiguration::text((string)$key,120);
            $result['fields'][(string)$key]=InventoryProductConfiguration::text($value,16000);
        }
        return $result;
    }

    public static function draftImages(array $input):array
    {
        if(!array_key_exists('images',$input)){
            $image=InventoryProductConfiguration::text($input['image']??'',2048);
            return $image===''?[]:[$image];
        }
        $images=InventoryProductConfiguration::submissionFields(['images'=>$input['images']])['images'];
        if(in_array('',$images,true)||count(array_unique($images))!==count($images))
            throw new \InvalidArgumentException('Her ürün görselini yalnızca bir kez seçin.');
        return $images;
    }

    /** Offer-only submissions must never create or modify a product detail page. */
    public function prepareAmazonOffer(array $card,?string $asin,int $qty,int $priceCents,string $brand):array
    {
        $sku=StockGatewayReceipt::code($card['sku']??null);
        $barcode=StockGatewayReceipt::code($card['barcode']??null);
        $seller=$this->config['sellerId']??null;
        if($this->provider!=='amazontr'||!is_string($seller)||!preg_match('/^[A-Z0-9]{1,40}$/D',$seller)
            ||($asin!==null&&!preg_match('/^[A-Z0-9]{10}$/D',$asin))||in_array($sku,['.','..'],true)
            ||preg_match('/^HBC(?:V)?[A-Z0-9]{10,}$/iD',$sku)||strlen($barcode)!==13||!InventoryCatalog::validGtin($barcode)
            ||StockGatewayReceipt::quantity($qty)<1||$priceCents<1||$priceCents>100000000000)
            throw new \DomainException('Amazon satıcı, stok kodu, EAN, ASIN, adet veya fiyat bilgisi geçersiz.');
        $brand=StockGatewayReceipt::code($brand);
        $brandKey=mb_strtolower($brand,'UTF-8');
        if(!empty($card['brand'])&&mb_strtolower(trim($card['brand']),'UTF-8')!==$brandKey)
            throw new \DomainException('Amazon için belirtilen marka stok kartıyla uyuşmuyor.');
        $catalog=$this->get('/catalog/2022-04-01/items',['identifiers'=>$barcode,'identifiersType'=>'EAN',
            'includedData'=>'summaries,identifiers','pageSize'=>20]);
        $items=$catalog['items']??null;
        $asin??=$items[0]['asin']??null;
        if(!is_string($asin)||!preg_match('/^[A-Z0-9]{10}$/D',$asin)||($catalog['numberOfResults']??null)!==1||
            !is_array($items)||count($items)!==1||($items[0]['asin']??null)!==$asin||
            !empty($catalog['pagination']['nextToken']))
            throw new \DomainException('Amazon kataloğunda barkod tek bir ASIN ile doğrulanamadı.');
        $inMarket=static fn(array $row):bool=>($row['marketplaceId']??null)===self::MARKET;
        $summaries=array_values(array_filter($items[0]['summaries']??[],$inMarket));
        $identifiers=array_values(array_filter($items[0]['identifiers']??[],$inMarket));
        $eans=array_values(array_filter($identifiers[0]['identifiers']??[],static fn(array $id):bool=>($id['identifierType']??null)==='EAN'));
        if(count($summaries)!==1||mb_strtolower(trim($summaries[0]['brand']??''),'UTF-8')!==$brandKey||
            count($identifiers)!==1||count($eans)!==1||
            ($eans[0]['identifier']??null)!==$barcode)
            throw new \DomainException('Amazon Türkiye kataloğundaki marka ve EAN doğrulanamadı.');
        $existing=$this->get('/listings/2021-08-01/items/'.rawurlencode($seller),
            ['identifiers'=>$asin,'identifiersType'=>'ASIN','includedData'=>'summaries']);
        if(($existing['numberOfResults']??null)!==0||($existing['items']??null)!==[]||!empty($existing['pagination']['nextToken']))
            throw new \DomainException('Amazon ASIN için mevcut teklif yokluğu doğrulanamadı.');
        $this->requireMissingAmazonSku($sku);
        $restrictions=$this->get('/listings/2021-08-01/restrictions',['asin'=>$asin,'conditionType'=>'new_new','sellerId'=>$seller]);
        if(($restrictions['restrictions']??null)!==[])
            throw new \DomainException('Amazon bu ürün için satış kısıtlaması olmadığını doğrulamadı.');
        $data=['productType'=>'PRODUCT','requirements'=>'LISTING_OFFER_ONLY','attributes'=>[
            'condition_type'=>[['value'=>'new_new','marketplace_id'=>self::MARKET]],
            'merchant_suggested_asin'=>[['value'=>$asin,'marketplace_id'=>self::MARKET]],
            'fulfillment_availability'=>[['fulfillment_channel_code'=>'DEFAULT','quantity'=>$qty]],
            'purchasable_offer'=>[['marketplace_id'=>self::MARKET,'currency'=>'TRY','audience'=>'ALL',
                'our_price'=>[['schedule'=>[['value_with_tax'=>$priceCents/100]]]]]]]];
        $check=$this->http->request('PUT',$this->itemUrl($sku,['mode'=>'VALIDATION_PREVIEW','issueLocale'=>'tr_TR',
            'includedData'=>'identifiers,issues']),$this->headers,$data,$this->deadline);
        $id=$check['submissionId']??null;
        foreach(is_array($check['issues']??null)?$check['issues']:[] as $issue){
            if((string)($issue['code']??'')==='5886'&&($issue['severity']??null)==='ERROR')
                throw new \DomainException('Amazon 5886 — '.$asin.' kısıtlanmış jenerik bir ürün. Amazon bu ürüne yeni satıcı eklenmesine izin vermiyor.');
        }
        if(($check['status']??null)!=='VALID'||($check['sku']??null)!==$sku||!is_string($id)||
            !preg_match('/^[a-zA-Z0-9_-]{1,100}$/D',$id)||!is_array($check['issues']??[])||
            array_filter($check['issues']??[],static fn($issue)=>!in_array($issue['severity']??null,['WARNING','INFO'],true)))
            throw new \DomainException('Amazon teklif önizlemesi doğrulanamadı.');
        if(array_key_exists('identifiers',$check)){
            $ids=$check['identifiers'];
            if(!is_array($ids)||count($ids)!==1||($ids[0]['marketplaceId']??null)!==self::MARKET||($ids[0]['asin']??null)!==$asin)
                throw new \DomainException('Amazon teklif önizlemesi beklenen ASIN ile eşleşmedi.');
        }
        return ['sku'=>$sku,'barcode'=>$barcode,'expectedAsin'=>$asin,'offerBrand'=>$brand,'offerTitle'=>$summaries[0]['itemName']??'',
            'previewId'=>$id,'data'=>$data,'imageCount'=>0];
    }

    private function requireMissingAmazonSku(string $sku):void
    {
        try{
            $this->http->request('GET',$this->itemUrl($sku,['includedData'=>'summaries']),$this->headers,null,$this->deadline);
            throw new \DomainException('Bu stok koduyla mevcut Amazon ilanı var.');
        }catch(MarketplaceStockFailure $failure){if($failure->httpStatus!==404)throw $failure;}
    }

    private function recheckAmazonOffer(array $payload):void
    {
        $attributes=$payload['data']['attributes']??[];
        $quantity=$attributes['fulfillment_availability'][0]['quantity']??null;
        $price=MarketplacePrice::cents($attributes['purchasable_offer'][0]['our_price'][0]['schedule'][0]['value_with_tax']??null);
        if(!is_int($quantity)||$price===null||!is_string($payload['expectedAsin']??null)||!is_string($payload['offerBrand']??null)||
            !is_string($payload['previewId']??null)||!preg_match('/^[a-zA-Z0-9_-]{1,100}$/D',$payload['previewId'])||
            ($payload['imageCount']??null)!==0||array_key_exists('cardBarcode',$payload))
            throw new \DomainException('Amazon teklifinin önizleme ve kimlik bilgileri eksik.');
        $fresh=$this->prepareAmazonOffer($payload,$payload['expectedAsin'],$quantity,$price,$payload['offerBrand']);
        if($fresh['data']!==$payload['data']||(isset($payload['offerTitle'])&&$fresh['offerTitle']!==$payload['offerTitle']))
            throw new \DomainException('Amazon teklifi doğrulanan içerikle uyuşmuyor.');
    }

    public function previewNewAmazonProduct(array $payload):array
    {
        $ean=$payload['barcode']??'';
        if($this->provider!=='amazontr'||($payload['data']['requirements']??null)!=='LISTING'||
            !is_string($ean)||strlen($ean)!==13||!InventoryCatalog::validGtin($ean)||isset($payload['cardBarcode'])||
            ($payload['data']['attributes']['externally_assigned_product_identifier'][0]['value']??null)!==$ean)
            throw new \DomainException('Yeni Amazon ürününde karttaki doğrulanmış EAN-13 barkodu gerekiyor.');
        $this->requireMissingAmazonSku($payload['sku']);
        $catalog=$this->get('/catalog/2022-04-01/items',['identifiers'=>$ean,'identifiersType'=>'EAN','includedData'=>'summaries','pageSize'=>20]);
        if(($catalog['numberOfResults']??null)!==0||($catalog['items']??null)!==[]||!empty($catalog['pagination']['nextToken']))
            throw new \DomainException('Bu barkodun Amazon kataloğunda bulunmadığı doğrulanamadı. Önce Amazon’da eşleşme arayın.');
        return $this->preview($payload,true);
    }

    public function preview(array $payload,bool $proof=false):array
    {
        if($this->provider!=='amazontr')return ['status'=>'prepared','issues'=>[]];
        $reply=$this->http->request('PUT',$this->itemUrl($payload['sku'],['mode'=>'VALIDATION_PREVIEW','issueLocale'=>'tr_TR']),
            $this->headers,$payload['data'],$this->deadline,true);
        $status=$reply['status']??null;
        if(!in_array($status,['VALID','INVALID'],true))throw new MarketplaceStockFailure();
        $issues=array_map(static fn($issue)=>['severity'=>$issue['severity']??'','code'=>$issue['code']??'',
            'message'=>$issue['message']??'','fields'=>$issue['attributeNames']??[]],$reply['issues']??[]);
        if($proof&&$status==='VALID'){
            $id=$reply['submissionId']??null;
            if(($reply['sku']??null)!==$payload['sku']||!is_string($id)||!preg_match('/^[a-zA-Z0-9_-]{1,100}$/D',$id)||
                array_filter($issues,static fn($i)=>!in_array($i['severity'],['WARNING','INFO'],true)))
                throw new \DomainException('Amazon önizleme kimliğini doğrulamadı.');
            return ['status'=>'valid','issues'=>$issues,'submissionId'=>$id];
        }
        return ['status'=>strtolower($status),'issues'=>$issues];
    }

    /** Only stored gallery references resolved by MarketplacePublicationImages may replace failed source URLs. */
    private static function cicekGalleryRetry(array $images,mixed $urls,array $context):bool
    {
        $company=$context['company']??null;$key=$context['product']??null;
        $sources=$context['sourceImages']??null;$refs=$context['galleryRefs']??null;
        if(PHP_SAPI!=='cli'||!is_int($company)||$company<1||!is_string($key)||!preg_match('/^[a-f0-9]{64}$/D',$key)||
            !is_array($urls)||!array_is_list($urls)||count($urls)!==count($images)||$urls!==($context['signedImages']??null)||
            !is_array($sources)||count($sources)!==count($images)||!is_array($refs)||!array_is_list($refs)||count($refs)!==count($images))
            return false;
        $seen=[];$now=time();
        foreach($images as $index=>$source){
            if(!InventoryImageCandidates::valid($source)||strtolower(parse_url($source,PHP_URL_HOST))==='yonetim.omnigoglobal.com')
                return false;
            $id=$sources[$source]??null;$url=$urls[$index];
            if(!is_string($id)||!preg_match('/^[a-f0-9]{48}$/D',$id)||isset($seen[$id])||$refs[$index]!=='gallery:'.$id||!is_string($url))
                return false;
            $seen[$id]=true;
            $prefix='https://yonetim.omnigoglobal.com/api/listing-image?'.http_build_query([
                'company'=>$company,'product'=>$key,'image'=>$id,'provider'=>'ciceksepeti',
            ]);
            if(!str_starts_with($url,$prefix)||!preg_match('/^&until=([1-9][0-9]{9})&signature=[a-f0-9]{64}$/D',substr($url,strlen($prefix)),$match)||
                (int)$match[1]<=$now||(int)$match[1]>$now+1209600)
                return false;
        }
        return true;
    }

    /** Keep original order. A rejected gallery may return to matching source JPEGs exactly once. */
    public function cicekImageRetry(string $receipt,array $old,array $prepared,array $context=[]):array
    {
        $product=$old['data']['products'][0]??[];
        $images=$product['images']??null;
        $originals=$context['verifiedOriginals']??null;
        $history=[];
        if($this->provider!=='ciceksepeti'||$this->config['environment']!=='production'||
            !preg_match('/^[a-zA-Z0-9_-]{1,100}$/D',$receipt)||isset($old['initialReceipt'])||
            (isset($old['previousReceipt'])!==($originals!==null))||
            !is_array($images)||!array_is_list($images)||!$images||
            count($images)!==($old['imageCount']??null)||($old['data']['products']??null)!==[$product]||
            ($product['stockCode']??null)!==$old['sku']||($product['barcode']??null)!==$old['barcode'])
            throw new \DomainException('Önceki Çiçeksepeti görsel sayısı veya ilan kimliği doğrulanamadı.');
        $code=count($images)>self::CICEK_IMAGE_LIMIT?1030:1035;
        if($originals!==null){
            $initial=$old['previousReceipt'];
            $current=$prepared['data']['products'][0]['images']??null;
            if($code!==1035||!is_string($initial)||!preg_match('/^[a-zA-Z0-9_-]{1,100}$/D',$initial)||$initial===$receipt||
                ($old['previousErrorCode']??null)!==1035||($old['previousImageCount']??null)!==count($images)||
                !is_int($old['catalogCheckedAt']??null)||!is_array($originals)||!is_array($current)||
                !self::cicekGalleryRetry(array_keys($originals),$images,['sourceImages'=>$originals,'signedImages'=>$images]+$context)||
                !self::cicekGalleryRetry(array_keys($originals),$current,['sourceImages'=>$originals]+$context))
                throw new \DomainException('Reddedilen galeri ile doğrulanan kaynak fotoğraflar uyuşmuyor.');
            $history=['initialReceipt'=>$initial];
            unset($old['previousReceipt'],$old['previousErrorCode'],$old['previousImageCount'],$old['catalogCheckedAt']);
            $old['data']['products'][0]['images']=$prepared['data']['products'][0]['images']=array_keys($originals);
        }elseif($code===1030){
            $old['data']['products'][0]['images']=array_slice($images,0,self::CICEK_IMAGE_LIMIT);
            $old['imageCount']=self::CICEK_IMAGE_LIMIT;
        }else{
            $urls=$prepared['data']['products'][0]['images']??null;
            if(!self::cicekGalleryRetry($images,$urls,$context))
                throw new \DomainException('Çiçeksepeti görselleri bu mağazanın ürün galerisinde aynı sırayla doğrulanamadı.');
            $old['data']['products'][0]['images']=$urls;
        }
        if($old!==$prepared)throw new \DomainException('Görsel sırası veya ilan bilgileri değişti.');
        $reply=$this->get('/api/v1/Products/batch-status/'.rawurlencode($receipt));
        $item=$reply['items'][0]??[];
        $reasons=$item['failureReasons']??[];
        if(($reply['batchId']??null)!==$receipt||!in_array($reply['itemCount']??null,[1,'1'],true)||
            ($reply['items']??null)!==[$item]||!in_array($item['status']??null,['Fail','Failed'],true)||
            ($item['data']['stockCode']??null)!==$prepared['sku']||($item['data']['barcode']??$prepared['barcode'])!==$prepared['barcode']||
            !empty($item['errors'])||!is_array($reasons)||!array_is_list($reasons)||!$reasons||($code===1030&&count($reasons)!==1))
            throw new \DomainException('Çiçeksepeti görsel reddi doğrulanamadı.');
        foreach($reasons as $reason){
            if(!in_array($reason['code']??null,[$code,(string)$code],true)||($reason['codeStr']??(string)$code)!==(string)$code)
                throw new \DomainException('Çiçeksepeti farklı bir nedenle ret verdi. İlanı kontrol edin.');
        }
        return $prepared+$history+['previousReceipt'=>$receipt,'previousErrorCode'=>$code,'previousImageCount'=>count($images)];
    }

    public function submit(array $payload):string
    {
        $sku=$payload['sku'];$data=$payload['data'];
        if($this->provider==='amazontr'){
            $offer=($data['requirements']??null)==='LISTING_OFFER_ONLY'||isset($payload['expectedAsin'])||isset($payload['previewId']);
            if($offer)$this->recheckAmazonOffer($payload);
            elseif(isset($payload['_amazonConfirmation'])){
                if(($this->previewNewAmazonProduct($payload)['status']??null)!=='valid')
                    throw new \DomainException('Amazon ürün kontrolü değişti. Alanları yeniden doğrulayın.');
            }
            else $this->requireMissingAmazonSku($sku);
            $reply=$this->http->request('PUT',$this->itemUrl($sku),$this->headers,$data,$this->deadline,true);
            if(($reply['status']??null)!=='ACCEPTED')throw new \DomainException('Amazon ilan gönderimini kabul etmedi.');
            if($offer&&($reply['sku']??null)!==$sku)throw new MarketplaceStockFailure(uncertain:true);
            $receipt=$reply['submissionId']??null;
        }elseif($this->provider==='ciceksepeti'){
            if($this->config['environment']==='production')
                $data['products'][0]['images']=array_slice($data['products'][0]['images'],0,self::CICEK_IMAGE_LIMIT);
            if(isset($payload['previousReceipt'])&&(!is_int($payload['catalogCheckedAt']??null)||
                $payload['catalogCheckedAt']>time()||$payload['catalogCheckedAt']<time()-900))
                throw new \DomainException('Çiçeksepeti tam katalog doğrulamasının süresi doldu.');
            if($this->cicekListing($sku)!==null)throw new \DomainException('Bu stok koduyla mevcut Çiçeksepeti ilanı var.');
            $reply=$this->http->request('POST',$this->url('/api/v1/Products'),$this->headers,$data,$this->deadline,true);
            $receipt=$reply['batchId']??null;
        }else{
            if($this->catalogProduct($payload['barcode'])!==null)return 'catalog-exists';
            $csv=self::csv($data['columns']);
            $reply=$this->http->csv($this->url('/api/products/imports'),$this->headers,$csv,$this->deadline,'products.csv');
            $receipt=$reply['import_id']??null;
        }
        if(!is_scalar($receipt)||!preg_match('/^[a-zA-Z0-9_-]{1,100}$/D',(string)$receipt))throw new MarketplaceStockFailure(uncertain:true);
        return (string)$receipt;
    }

    public static function csv(array $columns):string
    {
        $stream=fopen('php://temp','w+');
        if(!$stream)throw new \RuntimeException('Ürün dosyası hazırlanamadı.');
        try{
            if(fputcsv($stream,array_keys($columns),';','"','',"\r\n")===false||
                fputcsv($stream,array_values($columns),';','"','',"\r\n")===false||!rewind($stream))
                throw new \RuntimeException('Ürün dosyası hazırlanamadı.');
            $data=stream_get_contents($stream);
            if($data===false)throw new \RuntimeException('Ürün dosyası okunamadı.');
            return $data;
        }finally{fclose($stream);}
    }

    public function review(string $receipt,array $payload):string
    {
        if($this->provider==='amazontr'){
            try{$reply=$this->http->request('GET',$this->itemUrl($payload['sku'],['includedData'=>'summaries,issues,offers,fulfillmentAvailability']),$this->headers,null,$this->deadline);}
            catch(MarketplaceStockFailure $failure){if($failure->httpStatus===404)return 'waiting';throw $failure;}
            if(($reply['sku']??null)!==$payload['sku'])throw new MarketplaceStockFailure();
            foreach($reply['issues']??[] as $issue)if(($issue['severity']??null)==='ERROR')return 'rejected';
            $summaries=array_values(array_filter($reply['summaries']??[],static fn($row)=>($row['marketplaceId']??null)===self::MARKET));
            if(($payload['data']['requirements']??null)==='LISTING_OFFER_ONLY'||isset($payload['expectedAsin'])){
                if(count($summaries)!==1)return 'waiting';
                if(!isset($payload['expectedAsin'])||($summaries[0]['asin']??null)!==$payload['expectedAsin'])return 'action_required';
            }
            if(count($summaries)!==1||!empty($summaries[0]['fnSku'])||!in_array('BUYABLE',$summaries[0]['status']??[],true))return 'waiting';
            $attributes=$payload['data']['attributes'];
            $quantity=$attributes['fulfillment_availability'][0]['quantity']??null;
            $price=MarketplacePrice::cents($attributes['purchasable_offer'][0]['our_price'][0]['schedule'][0]['value_with_tax']??null);
            return is_int($quantity)&&$price!==null&&AmazonTurkeyStockGateway::sellerStock($reply)===$quantity&&
                AmazonTurkeyStockGateway::retailPrice($reply)===$price?'approved':'waiting';
        }
        if($this->provider==='ciceksepeti'){
            $reply=$this->get('/api/v1/Products/batch-status/'.rawurlencode($receipt));
            if(($reply['batchId']??null)!==$receipt||!in_array($reply['itemCount']??null,[1,'1'],true)||
                ($reply['items'][0]['data']['stockCode']??null)!==$payload['sku'])throw new MarketplaceStockFailure();
            $status=$reply['items'][0]['status']??null;
            if(in_array($status,['Fail','Failed'],true))return 'rejected';
            if(!in_array($status,['Success','Warning'],true))return 'waiting';
            $listing=$this->cicekListing($payload['sku']);
            if(!$listing)return 'waiting';
            if(!isset($listing['id']))return $listing['barcode']===$payload['barcode']?'waiting':'action_required';
            $expected=$payload['data']['products'][0];
            if($listing['saleActive']!==true&&$expected['stockQuantity']>0)return 'waiting';
            return $listing['barcode']===$payload['barcode']&&$listing['quantity']===$expected['stockQuantity']&&
                $listing['offerPriceCents']===(int)round($expected['salesPrice']*100)?'approved':'action_required';
        }
        if($receipt!=='catalog-exists'){
            $reply=$this->get('/api/products/imports/'.rawurlencode($receipt));
            if((string)($reply['import_id']??'')!==$receipt||(string)($reply['shop_id']??'')!==$this->config['shopId'])
                throw new MarketplaceStockFailure();
            if(!empty($reply['has_error_report'])||!empty($reply['has_transformation_error_report'])||
                in_array($reply['import_status']??null,['FAILED','CANCELLED'],true))return 'rejected';
            if(($reply['import_status']??null)!=='COMPLETE')return 'waiting';
        }
        return $this->catalogProduct($payload['barcode'])!==null?'stock_required':'waiting';
    }

    private function cicekListing(string $sku):?array
    {
        $reply=$this->get('/api/v1/Products',['StockCode'=>$sku,'Page'=>1,'PageSize'=>2]);
        if(in_array($reply['totalCount']??null,[0,'0'],true)&&($reply['products']??null)===[])return null;
        $catalog=DirectMarketplacePages::catalog('ciceksepeti',$reply,0);
        $items=[...$catalog['items'],...($catalog['pending']??[])];
        if(count($items)!==1||!in_array($reply['totalCount']??null,[1,'1'],true)||$items[0]['sku']!==$sku)
            throw new \DomainException('Çiçeksepeti’nde stok kodu tek bir ürünle doğrulanamadı.');
        return $items[0];
    }

    private function catalogProduct(string $barcode):?array
    {
        $reply=$this->get('/api/products',['product_references'=>'EAN|'.$barcode]);
        $products=$reply['products']??null;
        if(!is_array($products)||!array_is_list($products))throw new MarketplaceStockFailure();
        if(!$products)return null;
        if(count($products)!==1||(string)($products[0]['product_id']??'')!==$barcode||
            ($products[0]['product_id_type']??null)!=='EAN'||empty($products[0]['product_sku']))
            throw new \DomainException('Pazaryeri kataloğunda barkod tek bir ürüne bağlanamadı.');
        return $products[0];
    }

    private function offers(array $filter):array
    {
        $reply=$this->get('/api/offers',['max'=>25]+$filter);
        if(!is_array($reply['offers']??null)||($reply['total_count']??null)!==count($reply['offers']))
            throw new MarketplaceStockFailure();
        return $reply['offers'];
    }

    public function offer(array $payload):string
    {
        $product=$this->catalogProduct($payload['barcode']);
        if(!$product)throw new MarketplaceStockFailure(retryable:true);
        if($this->offers(['sku'=>$payload['sku']])||$this->offers(['product_id'=>$product['product_sku']]))
            throw new \DomainException('Bu ürün veya stok kodu için mağazada zaten bir satış teklifi var.');
        $reply=$this->http->request('POST',$this->url('/api/offers'),$this->headers,['offers'=>[$payload['data']['offer']]],$this->deadline,true);
        return StockGatewayReceipt::make((string)($reply['import_id']??''),$this->config['shopId'],$product['product_sku'],$payload['data']['offer']['quantity']);
    }

    public function reviewOffer(string $receipt,array $payload):string
    {
        [$id,$quantity,$tag]=StockGatewayReceipt::split($receipt);
        $reply=$this->get('/api/offers/imports/'.rawurlencode($id));
        if((string)($reply['import_id']??'')!==$id)throw new MarketplaceStockFailure();
        if(($reply['lines_in_error']??0)>0||($reply['status']??null)==='FAILED')return 'rejected';
        if(($reply['status']??null)!=='COMPLETE'||($reply['lines_in_success']??null)!==1)return 'stock_waiting';
        $offers=$this->offers(['sku'=>$payload['sku']]);
        if(!$offers)return 'stock_waiting';
        $item=$offers[0];
        if(count($offers)!==1||($item['shop_sku']??null)!==$payload['sku']||($item['currency_iso_code']??null)!=='TRY'||
            !hash_equals($tag,StockGatewayReceipt::tag($this->config['shopId'],StockGatewayReceipt::code($item['product_sku']??null))))
            throw new MarketplaceStockFailure();
        return ($item['active']??null)===true&&($item['quantity']??null)===$quantity&&MarketplacePrice::cents($item['applicable_pricing']['price']??$item['price']??null)===(int)round($payload['data']['offer']['price']*100)
            ?'approved':'stock_waiting';
    }

    /** Read only the authenticated shop's settings. No grant or draft is created. */
    public function sellerDefaults(array $card,string $categoryName='',int|float|null $desi=null):array
    {
        if($this->provider!=='amazontr'&&!self::mirakl($this->provider))return [];
        $sku=StockGatewayReceipt::code($card['sku']??null);
        $barcode=$card['barcode']??'';
        if(!is_string($barcode)||($barcode!==''&&!InventoryCatalog::validGtin($barcode)))return [];
        if($this->provider==='amazontr')return $this->amazonSellerDefaults($sku,$barcode,$card);

        $shop=StockGatewayReceipt::seller($this->config['shopId']??null);
        $account=$this->get('/api/account');
        if(StockGatewayReceipt::seller($account['shop_id']??null)!==$shop||($account['shop_state']??null)!=='OPEN'||
            ($account['offers_enabled']??true)!==true||($account['currency_iso_code']??null)!=='TRY')
            throw new \DomainException('Pazaryeri mağazası veya teklif durumu doğrulanamadı.');
        [$conditions,$new]=self::sellerChoices($this->get('/api/offers/states'),'offer_states',$shop);
        [$logistics,$classes]=self::sellerChoices($this->get('/api/shipping/logistic_classes'),'logistic_classes',$shop);
        $result=['conditions'=>$conditions,'logistics'=>$logistics];
        $offers=self::sellerRows($this->get('/api/offers',['sku'=>$sku,'max'=>25]),'offers',$shop);
        $offer=$offers[0]??[];
        if(count($offers)>1||($offers&&!self::sameMiraklOffer($offer,$sku,$barcode)))return $result;

        $shipping=$account['shipping']??[];
        if(!is_array($shipping))throw new MarketplaceStockFailure();
        $classes[]=$account['default_logistic_class']??null;
        $classes[]=$shipping['default_logistic_class']??null;
        $classes[]=$shipping['logistic_class_code']??null;
        $logistic=$offer['logistic_class']??$offer['logistic_class_code']??null;
        $condition=$offer['state_code']??$offer['state']['code']??null;
        $class=self::confirmedChoice($logistics,$logistic!==null?[$logistic]:$classes);
        if($this->provider==='mediamarkt'&&$class===null&&$logistic===null&&!array_filter($classes,static fn($code)=>$code!==null)
            &&$desi!==null&&$desi>0&&$desi<=300){
            $packages=[];
            foreach($logistics as $entry){
                if(!preg_match('/\bpaket\b.*?(\d+)\s*[-–]\s*(\d+)\s+desi\b/iu',$entry['label'],$range))continue;
                if($desi>=(int)$range[1]&&$desi<=(int)$range[2])$packages[]=$entry['code'];
            }
            if(count($packages)===1)$class=$packages[0];
        }
        $state=self::confirmedChoice($conditions,$condition!==null?[$condition]:$new);
        if($state!==null)$result['condition']=$state;
        if($class!==null)$result['logisticClass']=$class;
        $days=[];
        foreach([$offer,$shipping,$account] as $index=>$settings){
            foreach(['leadtime_to_ship','lead_time_to_ship','default_leadtime_to_ship','default_lead_time_to_ship'] as $key){
                $value=$settings[$key]??null;
                if($value!==null)$days[]=is_int($value)&&$value>=0&&$value<=30?$value:null;
            }
            if($index===0&&$days)break;
        }
        if(isset($days[0])&&count(array_unique($days,SORT_STRING))===1)$result['leadTime']=$days[0];
        if(!$days&&$this->provider==='teknosa')$result['leadTime']=3;

        $code=$offer['category_code']??$offer['product_category_code']??null;
        if($code!==null&&$code!==''){
            if(!is_string($code)&&!is_int($code))throw new MarketplaceStockFailure();
            $result['categoryId']=self::categoryCode((string)$code);
            $label=$offer['category_label']??$offer['product_category_label']??null;
            if(is_string($label)&&trim($label)!=='')$result['categoryName']=trim($label);
        }elseif(trim($categoryName)!==''){
            $normalize=static fn(string $name):string=>mb_strtolower(str_replace('İ','i',trim($name)),'UTF-8');
            $wanted=$normalize($categoryName);
            $matches=[];
            foreach($this->categories() as $row){
                $path=explode(' / ',$row['path']);
                if($normalize(end($path))===$wanted||$normalize($row['path'])===$wanted)$matches[]=$row;
            }
            if(count($matches)===1){
                $result['categoryId']=self::categoryCode($matches[0]['id']);
                $result['categoryName']=$matches[0]['path'];
            }
        }
        return $result;
    }

    private static function sellerRows(array $response,string $key,string $shop):array
    {
        $rows=$response[$key]??null;
        if(!is_array($rows)||!array_is_list($rows)||($response['total_count']??count($rows))!==count($rows)||
            (isset($response['shop_id'])&&StockGatewayReceipt::seller($response['shop_id'])!==$shop))throw new MarketplaceStockFailure();
        foreach($rows as $row){
            if(!is_array($row)||(isset($row['shop_id'])&&StockGatewayReceipt::seller($row['shop_id'])!==$shop))
                throw new MarketplaceStockFailure();
        }
        return $rows;
    }

    private static function sellerChoices(array $response,string $key,string $shop):array
    {
        $states=$key==='offer_states';
        $choices=[];$defaults=[];
        foreach(self::sellerRows($response,$key,$shop) as $row){
            if(($row['active']??true)!==true||($row['is_active']??true)!==true)continue;
            $code=$row['code']??$row[$states?'state_code':'logistic_class_code']??null;
            if(is_int($code))$code=(string)$code;
            $label=$row['label']??$row['description']??null;
            if(!is_string($code)||!preg_match($states?'/^[A-Za-z0-9_-]{1,30}$/D':'/^[A-Za-z0-9_-]{1,50}$/D',$code)||
                isset($choices[$code])||!is_string($label)||trim($label)===''||mb_strlen($label)>200||preg_match('/[[:cntrl:]]/u',$label))
                throw new MarketplaceStockFailure();
            $choices[$code]=['code'=>$code,'label'=>trim($label)];
            $default=$states?($row['is_new']??in_array(mb_strtolower(str_replace('İ','i',trim($label))),['yeni','new'],true)):
                ($row['is_default']??$row['default']??false);
            if($default===true)$defaults[]=$code;
        }
        return [array_values($choices),$defaults];
    }

    private static function confirmedChoice(array $choices,array $candidates):?string
    {
        $unique=null;
        $codes=array_column($choices,'code');
        foreach($candidates as $candidate){
            if($candidate===null||$candidate==='')continue;
            if(is_array($candidate))$candidate=$candidate['code']??null;
            if(is_int($candidate))$candidate=(string)$candidate;
            if(!in_array($candidate,$codes,true)||($unique!==null&&$unique!==$candidate))return null;
            $unique=$candidate;
        }
        return $unique;
    }

    private static function sameMiraklOffer(array $offer,string $sku,string $barcode):bool
    {
        if(($offer['shop_sku']??null)!==$sku||($offer['currency_iso_code']??'TRY')!=='TRY')return false;
        $references=$offer['product_references']??[];
        if(!is_array($references)||!array_is_list($references))return false;
        foreach($references as $ref){
            if(!is_array($ref))return false;
            if(in_array($ref['reference_type']??null,['EAN','EAN13','GTIN'],true)&&($ref['reference']??null)!==$barcode)return false;
        }
        return ($offer['product_id_type']??null)!=='EAN'||($offer['product_id']??null)===$barcode;
    }

    private function amazonSellerDefaults(string $sku,string $barcode,array $card):array
    {
        $seller=$this->config['sellerId']??null;
        if(!is_string($seller)||!preg_match('/^[A-Z0-9]{1,40}$/D',$seller))throw new \DomainException('Amazon satıcı kimliği doğrulanamadı.');
        $inMarket=static fn($row):bool=>is_array($row)&&($row['marketplaceId']??null)===self::MARKET;
        $asin=null;
        try{
            $listing=$this->http->request('GET',$this->itemUrl($sku,['includedData'=>'summaries,attributes']),$this->headers,null,$this->deadline);
            if(($listing['sku']??null)!==$sku||($listing['sellerId']??$seller)!==$seller)return [];
            $summaries=array_values(array_filter((array)($listing['summaries']??[]),$inMarket));
            if(count($summaries)!==1)return [];
            $ids=$listing['attributes']['externally_assigned_product_identifier']??[];
            if(!is_array($ids)||!array_is_list($ids))return [];
            foreach($ids as $id){
                if(($id['marketplace_id']??self::MARKET)!==self::MARKET)continue;
                $external=$id['value']??null;
                if($external!==$barcode){
                    if(!is_string($external)||!InventoryCatalog::validGtin($external)||$barcode==='')return [];
                    if(InventoryProductMatch::barcode($external)!==InventoryProductMatch::barcode($barcode))
                        return ['conflictBarcode'=>$external];
                }
            }
            $asin=$summaries[0]['asin']??null;
            $type=$summaries[0]['productType']??'';
            if(is_string($type)&&$type!=='')return ['categoryId'=>self::categoryCode($type)];
        }catch(MarketplaceStockFailure $failure){
            if($failure->httpStatus!==404)throw $failure;
        }
        if(strlen($barcode)===13){
            $reply=$this->get('/catalog/2022-04-01/items',['identifiers'=>$barcode,'identifiersType'=>'EAN',
                'includedData'=>'identifiers,productTypes','pageSize'=>20]);
            $items=$reply['items']??null;
            if(!is_array($items)||!array_is_list($items)||($reply['numberOfResults']??null)!==count($items)||
                count($items)>1||!empty($reply['pagination']['nextToken']))return [];
            if($items){
                $entry=$items[0];
                if(!is_string($entry['asin']??null)||!preg_match('/^[A-Z0-9]{10}$/D',$entry['asin'])||
                    ($asin!==null&&$entry['asin']!==$asin))return [];
                $ids=array_values(array_filter((array)($entry['identifiers']??[]),$inMarket));
                $types=array_values(array_filter((array)($entry['productTypes']??[]),$inMarket));
                if(count($ids)!==1||count($types)!==1)return [];
                $eans=array_values(array_filter((array)($ids[0]['identifiers']??[]),static fn($id)=>($id['identifierType']??null)==='EAN'));
                if(count($eans)!==1||($eans[0]['identifier']??null)!==$barcode||!is_string($types[0]['productType']??null))return [];
                return ['categoryId'=>self::categoryCode($types[0]['productType'])];
            }
        }
        $title=trim($card['title']??'');
        if($title==='')return [];
        $types=$this->categories('',$title);
        return count($types)===1?['categoryId'=>self::categoryCode($types[0]['id']),'categoryName'=>$types[0]['label']]:[];
    }
}

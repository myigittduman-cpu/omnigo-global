<?php
declare(strict_types=1);
namespace Omnigo;

/** Reads the product metadata published on supported storefronts. */
final class InventoryProductSource
{
    private const STORES=['hepsiburada.com','n11.com','pttavm.com','pazarama.com','idefix.com','koctas.com.tr',
        'trendyol.com','amazon.com.tr','ciceksepeti.com','mediamarkt.com.tr','teknosa.com'];
    private const MEDIA=['hepsiburada.net','n11scdn.net','pttavm.com','pazarama.com','pazarama.net','pzrmcdn.com','idefix.com','idefix.net',
        'koctas.com.tr','dsmcdn.com','media-amazon.com','ssl-images-amazon.com','ciceksepeti.com','mediaMarkt.com.tr','teknosa.com'];

    private static function allowed(mixed $url,bool $image):bool
    {
        if(!InventoryImageCandidates::valid($url))return false;
        $parts=parse_url($url);
        if(isset($parts['fragment'])||str_contains($url,'\\')||empty($parts['path'])||$parts['path']==='/')return false;
        $host=strtolower($parts['host']);
        foreach(self::STORES as $domain)if($host===$domain||$host==='www.'.$domain)return true;
        if($image)foreach(self::MEDIA as $domain)if($host===strtolower($domain)||str_ends_with($host,'.'.strtolower($domain)))return true;
        return false;
    }

    public function read(mixed $url):array
    {
        if(!self::allowed($url,false))throw new \InvalidArgumentException('Desteklenen bir pazaryerinin HTTPS ürün bağlantısını girin.');
        return self::parse($this->get($url,false));
    }

    public function image(mixed $url):string
    {
        if(!self::allowed($url,true))throw new \InvalidArgumentException('Bu görsel kaynağı desteklenmiyor.');
        return $this->get($url,true);
    }

    private function get(string $url,bool $image):string
    {
        try{
            return (new InventoryImageHttp())->get($url,time()+13,$image?5242880:4194304,static fn($next)=>self::allowed($next,$image));
        }catch(SyncFailure $failure){
            $status=$failure->httpStatus;
            $reason=match($status){
                401,403=>'Pazaryeri ürün bilgisine otomatik erişime izin vermedi',
                404=>'Kaynak ürün sayfası bulunamadı',
                429=>'Pazaryeri geçici erişim sınırına ulaştı',
                default=>'Kaynak pazaryerinden yanıt alınamadı'
            };
            throw new \DomainException($reason.($status>=400?' (HTTP '.$status.')':'').'.');
        }
    }

    public static function parse(string $html):array
    {
        $products=[];
        $walk=static function(mixed $node)use(&$walk,&$products):void{
            if(!is_array($node))return;
            if(array_is_list($node)){
                foreach($node as $child)$walk($child);
                return;
            }
            foreach((array)($node['@type']??[]) as $type){
                if(is_string($type)&&in_array($type,['Product','https://schema.org/Product','http://schema.org/Product'],true)){
                    $products[]=$node;
                    break;
                }
            }
            foreach(['@graph','mainEntity'] as $key)if(isset($node[$key]))$walk($node[$key]);
        };
        preg_match_all('~<script\b[^>]*\btype\s*=\s*["\x27]application/ld\+json["\x27][^>]*>(.*?)</script\s*>~is',$html,$scripts);
        foreach($scripts[1] as $script)$walk(json_decode(trim($script),true,48));
        $products=array_values(array_unique($products,SORT_REGULAR));
        if(count($products)!==1)throw new \DomainException('Sayfadan tek bir ürün doğrulanamadı. Ürünün doğrudan bağlantısını kullanın.');
        $product=$products[0];
        $plain=static fn(mixed $value,int $size)=>is_string($value)
            ?mb_substr(trim(strip_tags(html_entity_decode($value,ENT_QUOTES|ENT_HTML5,'UTF-8'))),0,$size):'';
        $brand=$product['brand']??null;
        $model=$product['model']??null;
        $barcode='';
        foreach(['gtin','gtin13','gtin14','gtin12','gtin8'] as $name){
            $value=$product[$name]??null;
            if(is_string($value)&&InventoryCatalog::validGtin($value)){$barcode=$value;break;}
        }
        $offer=$product['offers']??[];
        if(is_array($offer)&&array_is_list($offer))$offer=count($offer)===1?$offer[0]:[];
        $price=$offer['price']??null;
        $priceCents=null;
        if(($offer['priceCurrency']??null)==='TRY'&&is_scalar($price)&&preg_match('/^\d{1,9}(?:\.\d{1,2})?$/D',(string)$price))
            $priceCents=(int)round((float)$price*100);
        $images=$product['image']??[];
        if(!is_array($images)||!array_is_list($images))$images=[$images];
        $images=array_values(array_unique(array_filter(array_map(static fn($image)=>is_array($image)?($image['contentUrl']??$image['url']??null):$image,$images),
            static fn($url)=>self::allowed($url,true))));
        $title=$plain($product['name']??null,500);
        if($title==='')throw new \DomainException('Kaynak sayfada ürün başlığı bulunamadı.');
        return ['values'=>['title'=>$title,'description0'=>$plain($product['description']??null,8000),
            'brand'=>$plain(is_array($brand)?($brand['name']??null):$brand,180),
            'model'=>$plain(is_array($model)?($model['name']??null):$model,180),'mpn'=>$plain($product['mpn']??null,180),
            'barcode'=>$barcode,'gtin'=>$barcode],'sourceSku'=>$plain($product['sku']??null,180),'images'=>array_slice($images,0,12),'priceCents'=>$priceCents];
    }
}

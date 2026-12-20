<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{N11ListingPublication,TrendyolListingPayload,TrendyolListingPublication};

$checks=0;$posts=[];
function check(bool $test,string $label):void
{
    global $checks;
    if(!$test)throw new RuntimeException($label);
    $checks++;
}
function blocked(callable $attempt,string $expected=''):void
{
    global $posts;
    $before=count($posts);
    try{$attempt();}
    catch(DomainException|InvalidArgumentException $error){
        check(count($posts)===$before&&str_contains($error->getMessage(),$expected),'Unexpected write or incomplete validation: '.$error->getMessage());
        return;
    }
    throw new RuntimeException('Invalid publication accepted.');
}

$card=['sku'=>'TEST-50','barcode'=>'4006381333931'];
$config=['enabled'=>true,'supplierId'=>'42','sellerId'=>'42','apiKey'=>'fixture','apiSecret'=>'fixture'];
$urls=['https://images.example.test/front.jpg','https://images.example.test/back.jpg'];
$draft=['title'=>'Örnek ürün başlığı','description'=>'Teknik açıklama','quantity'=>1,'priceCents'=>14999,
    'vatRate'=>20,'categoryId'=>'51','brandId'=>'5','shippingTemplate'=>'Seller shipping',
    'attributes'=>[['name'=>'10','value'=>'41'],['name'=>'20','value'=>'Steel']]];
$transport=static function(string $method,string $url,array $headers,?string $json)use(&$posts):array{
    $path=parse_url($url,PHP_URL_PATH);
    if($method==='POST')$posts[]=json_decode($json,true,32,JSON_THROW_ON_ERROR);
    if(str_contains($path,'/sellers/42/product/'))return ['status'=>404,'body'=>'{}'];
    $data=match($path){
        '/ms/product-query'=>['totalElements'=>0,'totalPages'=>0,'content'=>[]],
        '/cdn/category/51/attribute'=>['id'=>51,'categoryAttributes'=>[
            ['attributeId'=>10,'attributeName'=>'Renk','isMandatory'=>true,'isCustomValue'=>false,'attributeValues'=>[['id'=>41]]],
            ['attributeId'=>20,'attributeName'=>'Boyut','isMandatory'=>true,'isCustomValue'=>true,'attributeValues'=>[]]]],
        '/ms/product/tasks/product-create'=>['type'=>'PRODUCT_CREATE','status'=>'IN_QUEUE','id'=>50],
        '/integration/product/product-categories'=>['categories'=>[['id'=>51,'name'=>'Category','subCategories'=>[]]]],
        '/integration/product/categories/51/attributes'=>['id'=>51,'categoryAttributes'=>[
            ['attribute'=>['id'=>10,'name'=>'Renk'],'required'=>true,'allowCustom'=>false],
            ['attribute'=>['id'=>20,'name'=>'Boyut'],'required'=>true,'allowCustom'=>true]]],
        '/integration/product/sellers/42/v2/products'=>['batchRequestId'=>'request-20'],
        default=>throw new RuntimeException('Unexpected route: '.$path),
    };
    return ['status'=>200,'body'=>json_encode($data,JSON_THROW_ON_ERROR)];
};
$catalogXml='<Envelope><Body><SearchCatalogResponse><result><status>success</status></result><searchResponses><searchResponse>'.
    '<searchRequest><usc>4006381333931</usc></searchRequest><products><product><catalogId>42</catalogId><categoryId>51</categoryId>'.
    '<productTitle>Sample product</productTitle></product></products></searchResponse></searchResponses></SearchCatalogResponse></Body></Envelope>';
$n11=new N11ListingPublication($transport,static fn()=>['status'=>200,'body'=>$catalogXml]);
$ty=new TrendyolListingPublication($transport);
$sendN11=fn(array $item)=>$n11->submit($config,$item,time()+15);
$sendTy=fn(array $item)=>$ty->submit($config,$item,time()+15);
$catalog=N11ListingPublication::payload($card,array_replace($draft,['title'=>'','attributes'=>[['name'=>'invalid']],
    'sellerFields'=>['catalogId'=>'42','shippingChoice'=>'İkinci şablon','secondShippingTemplate'=>'Other shipping']]),2,[]);
$sendN11($catalog);
$wire=$posts[0]['payload']['skus'][0];
check($wire['catalogId']===42&&$wire['shipmentTemplate']==='Other shipping'&&
    !array_intersect(['images','attributes','title'],array_keys($wire)),'A verified catalogue supplies its own content.');
blocked(fn()=>$sendN11(array_replace($catalog,['catalogId'=>43])));
blocked(fn()=>N11ListingPublication::payload($card,array_replace($draft,['title'=>' ']),2,$urls));
blocked(fn()=>N11ListingPublication::payload($card,array_replace($draft,['description'=>' ']),2,$urls));
blocked(fn()=>N11ListingPublication::payload($card,array_replace($draft,['shippingTemplate'=>' ']),2,$urls));
$draft['attributes'][1]['value']='120';
$item=N11ListingPublication::payload($card,$draft,2,$urls);
$sendN11($item);
$wire=$posts[1]['payload']['skus'][0];
check($wire['images']===[['url'=>$urls[0],'order'=>0],['url'=>$urls[1],'order'=>1]],'n11 image order changed.');
check($wire['attributes']===[['id'=>10,'valueId'=>41],['id'=>20,'customValue'=>'120']],'n11 numeric free text changed.');
blocked(fn()=>$sendN11(array_replace($item,['attributes'=>[]])),'Renk, Boyut');
blocked(fn()=>$sendN11(array_replace($item,['attributes'=>[10=>'41',20=>'   ']])),'Boyut');
blocked(fn()=>$sendN11(array_replace($item,['attributes'=>[10=>'99',20=>'120']])));
blocked(fn()=>$sendN11(array_replace($item,['images'=>array_reverse($item['images'])])));
$draft['attributes'][1]['value']='Steel';
$tyItem=TrendyolListingPayload::fromDraft($card,$draft,'TR',$urls);
$sendTy($tyItem);
check($posts[2]['items'][0]===$tyItem&&array_column($tyItem['images'],'url')===$urls,'Trendyol image order or contents changed.');
blocked(fn()=>$sendTy(array_replace($tyItem,['attributes'=>[]])),'Renk, Boyut');
foreach([['attributeId'=>20],['attributeId'=>20,'attributeValue'=>'  '],['attributeId'=>20,'attributeValueIds'=>[]],
    ['attributeId'=>20,'attributeValueIds'=>[1,2]],['attributeId'=>20,'attributeValue'=>'x','attributeValueIds'=>[1]],
    ['attributeId'=>20,'attributeValueIds'=>[0]],['attributeId'=>10,'attributeValueIds'=>[1]]] as $entry){
    blocked(fn()=>$sendTy(array_replace($tyItem,['attributes'=>[$tyItem['attributes'][0],$entry]])));
}
foreach([[],[['url'=>'http://example.test/photo.jpg','order'=>0]],[['url'=>$urls[0]],['url'=>$urls[0]]],[['url'=>$urls[0]],[]]] as $images){
    blocked(fn()=>$sendTy(array_replace($tyItem,['images'=>$images])));
    blocked(fn()=>$sendN11(array_replace($item,['images'=>$images])));
}
check(count($posts)===3,'Only the three validated submissions should be posted.');
echo "n11 and Trendyol publication checks: $checks passed.\n";

<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{MarketplacePublicationQueue,MarketplaceStockFailure,PazaramaAuthClient,PazaramaListingPublication};

function expectPazaramaFields(bool $ok,string $message):void
{
    if(!$ok)throw new RuntimeException($message);
}
function pazaramaFieldReply(array $data):array
{
    return ['status'=>200,'body'=>json_encode($data,JSON_THROW_ON_ERROR)];
}

$seller='12345678-aaaa-4bbb-8ccc-123456789abc';
$category='12345678-aaaa-4bbb-8ccc-123456789abd';
$color='12345678-aaaa-4bbb-8ccc-123456789abe';
$white='12345678-aaaa-4bbb-8ccc-123456789abf';
$warranty='12345678-aaaa-4bbb-8ccc-123456789ac0';
$twoYears='12345678-aaaa-4bbb-8ccc-123456789ac1';
$material='12345678-aaaa-4bbb-8ccc-123456789ac2';
$rules=[
    ['id'=>$color,'name'=>'Renk','isRequired'=>true,'attributeValues'=>[['id'=>$white,'name'=>'Beyaz']]],
    ['attributeId'=>$warranty,'attributeName'=>'Garanti Süresi','required'=>true,'attributeValues'=>[['id'=>$twoYears,'name'=>'2 Yıl']]],
    ['id'=>$material,'name'=>'Malzeme','isRequired'=>false,'attributeValues'=>[]],
];
$config=['enabled'=>true,'sellerId'=>$seller,'apiKey'=>'fixture','apiSecret'=>'fixture','_publicationApproved'=>true];
$auth=new PazaramaAuthClient(static fn()=>pazaramaFieldReply([
    'access_token'=>'fixture.'.base64_encode(json_encode(['client_seller_id'=>$seller],JSON_THROW_ON_ERROR)).'.fixture',
    'token_type'=>'Bearer','expires_in'=>300,
]));
$writes=[];$pending=[];
$gateway=new PazaramaListingPublication(static function($method,$url,$headers,$body)use(&$writes,&$rules,$category,&$pending){
    $path=parse_url($url,PHP_URL_PATH);
    if($path==='/product/create'&&$method==='POST'){
        $writes[]=json_decode($body,true,32,JSON_THROW_ON_ERROR)['products'][0];
        return pazaramaFieldReply(['success'=>true,'data'=>['batchRequestId'=>'12345678-aaaa-4bbb-8ccc-123456789acc']]);
    }
    expectPazaramaFields($method==='GET','Beklenmeyen istek.');
    return pazaramaFieldReply(match($path){
        '/product/products/approved'=>['success'=>true,'data'=>['nextCursor'=>null,'sellerProducts'=>[]]],
        '/product/products/unapproved'=>['success'=>true,'data'=>$pending,'hasNextPage'=>false],
        '/category/getCategoryWithAttributes'=>['success'=>true,'data'=>['id'=>$category,'attributes'=>$rules]],
        default=>throw new RuntimeException('Beklenmeyen Pazarama isteği.'),
    });
},$auth);
$card=['sku'=>'SAMPLE-SKU','barcode'=>'8421152151167'];
$draft=['title'=>'Test ürünü','description'=>'Örnek açıklama','categoryId'=>$category,'brandId'=>'12345678-aaaa-4bbb-8ccc-123456789acf',
    'quantity'=>2,'priceCents'=>12999,'vatRate'=>20,'sellerFields'=>['barcode'=>'STORE-123']];
$images=['https://example.test/cover.jpg','https://example.test/gallery?image=2&signature=fixture','https://example.test/third.jpg'];
$payload=static fn(array $attributes)=>MarketplacePublicationQueue::listingPayload('pazarama',$card,
    [...$draft,'attributes'=>$attributes],['desi'=>4,'images'=>$images]);
$values=[['name'=>$warranty,'value'=>$twoYears],['name'=>strtoupper($color),'value'=>strtoupper($white)]];
$item=$payload($values);
foreach([[],[['name'=>$color,'value'=>$twoYears]]] as $incomplete){
    try{
        $gateway->submit($config,$payload($incomplete),time()+15);
        throw new RuntimeException('Eksik veya geçersiz özelliklerle ilan gönderilmemeli.');
    }catch(DomainException $error){
        expectPazaramaFields(str_contains($error->getMessage(),'Renk')&&str_contains($error->getMessage(),'Garanti Süresi'),
            'Eksik ve geçersiz alanların tümü adlarıyla bildirilmeli.');
    }
}
foreach([[$rules[0],$rules[1],$rules[0]],[[...$rules[0],'mandatory'=>false],$rules[1]]] as $broken){
    $original=$rules;
    $rules=$broken;
    try{
        $gateway->submit($config,$item,time()+15);
        throw new RuntimeException('Çelişkili veya yinelenen kategori kuralları kabul edilmemeli.');
    }catch(MarketplaceStockFailure){}finally{$rules=$original;}
}
expectPazaramaFields($writes===[],'Doğrulama hatalarında ürün yazımı yapılmamalı.');
$gateway->submit($config,$item,time()+15);
expectPazaramaFields(count($writes)===1&&$writes[0]['attributes']===[
    ['attributeId'=>$color,'attributeValueId'=>$white],['attributeId'=>$warranty,'attributeValueId'=>$twoYears],
],'Kayıtlı kategori seçenekleri yalnız bir kez aktarılmalı.');
expectPazaramaFields($writes[0]['images']===array_map(static fn($url)=>['imageurl'=>$url],$images),
    'Kapak ve diğer görseller imzalı adresleriyle aynı sırada korunmalı.');
expectPazaramaFields($writes[0]['Code']==='STORE-123'&&$writes[0]['stockCode']===$card['sku']&&
    $writes[0]['StockCount']===2&&$writes[0]['SalePrice']===129.99&&$writes[0]['Desi']===4,
    'Otomatik doldurulan kanal alanları korunmalı.');
$pending=[['code'=>'STORE-123','stockCode'=>$card['sku'],'status'=>'Onay Bekliyor-İlk Onay']];
$review=static fn()=>$gateway->review($config,'batch','STORE-123',time()+15,$item);
expectPazaramaFields($review()==='waiting'&&$gateway->pendingApproval(),'Pending item not recognized.');
$pending[0]['stockCode']='OTHER';
try{$review();throw new RuntimeException('Different SKU accepted.');}catch(MarketplaceStockFailure){}
expectPazaramaFields(!$gateway->pendingApproval(),'Stale pending state.');
$pending=[];
expectPazaramaFields($review()==='waiting'&&!$gateway->pendingApproval(),'Missing item is not a confirmed application.');
expectPazaramaFields(count($writes)===1,'Unexpected write during review.');
echo "Pazarama özellikleri ve görsel sırası doğrulandı.\n";

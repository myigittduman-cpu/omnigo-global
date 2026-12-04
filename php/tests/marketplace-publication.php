<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{Database,InventoryProductContent,InventorySchema,MarketplacePublicationQueue,TrendyolListingPublication};

function verify(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'Fiesta Test'),(2,'Diğer')");
$db->run("INSERT INTO users VALUES(1,'admin@example.test','Yetkili','x','admin',NULL)");
$db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(1,'integration_trendyol','{}',?)",[gmdate('c')]);
$key=str_repeat('a',64);$ean='8421152151167';
$db->run('INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,quantity,updated) VALUES (1,?,?,?,?,?,3,?)',[$key,'Örnek ocak','SKU-1',$ean,'',gmdate('c')]);
$path=dirname(__DIR__).'/storage/inventory-images';
$content=new InventoryProductContent($db,new Omnigo\InventoryImageFile($path));
$content->configure(1,$key,['section'=>'listingDraft','version'=>0,'draft'=>['provider'=>'trendyol','title'=>'Örnek ocak','description'=>'Teknik açıklama','categoryId'=>'123',
    'brandId'=>'55','quantity'=>1,'priceCents'=>649000,'vatRate'=>20,'attributes'=>[['name'=>'45','value'=>'119']]]]);
$posts=[];$phase='absent';
$transport=function(string $method,string $url,array $headers,?string $body)use(&$phase,&$posts,$ean):array{
    verify(parse_url($url,PHP_URL_HOST)==='apigw.trendyol.com','Üretim için doğru kanal alan adı.');
    if($method==='POST'){
        $posts[]=json_decode($body,true,16,JSON_THROW_ON_ERROR);
        return ['status'=>200,'body'=>'{"batchRequestId":"example-1"}'];
    }
    if(str_ends_with($url,'/attributes'))$response=['id'=>123,'categoryAttributes'=>[['attribute'=>['id'=>45],'required'=>true,'allowCustom'=>false]]];
    elseif(str_ends_with($url,'/batch-requests/example-1'))$response=['batchRequestId'=>'example-1','batchRequestType'=>'ProductV2OnBoarding','items'=>[['requestItem'=>['barcode'=>$ean],'status'=>'SUCCESS','failureReasons'=>[]]]];
    elseif($phase==='pending')$response=['barcode'=>$ean,'approved'=>false];
    elseif($phase==='approved')$response=['barcode'=>$ean,'approved'=>true,'archived'=>false];
    else return ['status'=>404,'body'=>'{}'];
    return ['status'=>200,'body'=>json_encode($response,JSON_THROW_ON_ERROR)];
};
$queue=new MarketplacePublicationQueue($db,static fn($company)=>['enabled'=>true,'supplierId'=>'42','apiKey'=>'fixture','apiSecret'=>'fixture'],new TrendyolListingPublication($transport));
$input=['provider'=>'trendyol','confirmed'=>true,'version'=>1,'origin'=>'TR','images'=>['https://example.test/image.jpg']];
verify($queue->enqueue(1,$key,1,$input)['state']==='queued','İlan asenkron olarak sıraya alınır.');
verify($queue->enqueue(1,$key,1,$input)['state']==='queued','Aynı barkod ikinci iş oluşturmaz.');
verify($queue->status(2,$key)===null,'Başka mağaza ilan sonucunu okuyamaz.');
verify($queue->tick(time()+20),'Kuyruk aday ilanı işler.');
verify(count($posts)===1&&$posts[0]['items'][0]['barcode']===$ean&&$posts[0]['items'][0]['quantity']===1,'Yalnız seçilen stok kartı ve kayıtlı miktar gönderilir.');
verify($queue->status(1,$key)['state']==='waiting','API işlem numarası satış onayı değildir.');
$db->run("UPDATE marketplace_publications SET due=0 WHERE company_id=1");
$phase='pending';
verify($queue->tick(time()+20)&&$queue->status(1,$key)['state']==='waiting','Onaysız ürünün eksik arşiv alanı onay takibini durdurmaz.');
$db->run("UPDATE marketplace_publications SET due=0 WHERE company_id=1");
$phase='approved';
verify($queue->tick(time()+20)&&$queue->status(1,$key)['state']==='approved','İlan onayı aynı barkodla doğrulanır.');
try{
 (new TrendyolListingPublication($transport))->submit(['enabled'=>true,'supplierId'=>'42','apiKey'=>'fixture','apiSecret'=>'fixture'],$posts[0]['items'][0],time()+10);
 throw new RuntimeException('Listelenmiş ürün gönderilmemeli.');
}catch(DomainException){verify(count($posts)===1,'Listelenmiş barkod için POST gönderilmez.');}
echo "Canlı ilan kuyruğu, aynı barkod koruması, kiracı ayrımı ve onay akışı örnek API yanıtlarıyla doğrulandı.\n";

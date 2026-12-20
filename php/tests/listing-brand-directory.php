<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,HttpError,InventoryCatalog,InventoryCatalogPage,InventoryContentRoutes,InventoryRoutes,InventorySchema,ListingBrandDirectory,PazaramaAuthClient,Security};

function check(bool $value,string $message):void{if(!$value)throw new RuntimeException($message);}
function reply(array $data):array{return ['status'=>200,'body'=>json_encode($data,JSON_THROW_ON_ERROR)];}
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'A'),(2,'B')");
$route=new InventoryRoutes($db,new Security($db,[]));
check(in_array('listing-brands',InventoryContentRoutes::ROUTES,true),'Marka dizini bağlı olmalı.');
foreach([['client',2,'GET',403],['admin',1,'POST',405],['admin',1,'GET',409]] as [$role,$company,$method,$status]){
    $_GET=['company'=>(string)$company,'provider'=>'idefix','query'=>'Ş'];
    try{
        $route->handle('/api/inventory/listing-brands',$method,['id'=>1,'role'=>$role,'company_id'=>1]);
        throw new RuntimeException('Marka yolu işlenmedi.');
    }catch(HttpError $error){check($error->getCode()===$status,'Mağaza, yöntem ve etkin bağlantı doğrulanmalı.');}
}
$_GET=[];
check(ListingBrandDirectory::pair('idefix',5,'Ş')===['id'=>'5','name'=>'Ş'],'Tek harfli markanın doğrulanmış kodu kabul edilmeli.');
$uuid='12345678-aaaa-bbbb-cccc-123456789012';
$token='x.'.base64_encode(json_encode(['client_seller_id'=>$uuid],JSON_THROW_ON_ERROR)).'.x';
$auth=new PazaramaAuthClient(fn()=>reply(['access_token'=>$token,'token_type'=>'Bearer','expires_in'=>3600]));
$config=['enabled'=>true,'supplierId'=>'123','sellerId'=>$uuid,'apiKey'=>'test','apiSecret'=>'test'];
$calls=[];
$response=[];
$directory=new ListingBrandDirectory($db,static function(int $company,string $provider)use(&$config):array{
    check($company===1,'Doğru mağazanın bağlantısı kullanılmalı.');
    return $config;
},static function($method,$url,$headers,$body)use(&$calls,&$response){
    check($method==='GET'&&$body===null,'Yazma isteği yapılmamalı.');
    $calls[]=$url;
    return $response;
},$auth);
foreach([['amazontr','Teka'],['trendyol',[]],['idefix',"\n"],['pazarama',str_repeat('a',181)]] as [$provider,$query]){
    try{$directory->read(1,$provider,$query);throw new RuntimeException('Geçersiz arama kabul edildi.');}
    catch(InvalidArgumentException){}
}
check(!$calls,'Geçersiz arama gönderilmemeli.');
$response=reply(['id'=>48,'title'=>'A & B','bookPublisher'=>false,'description'=>'private']);
$result=$directory->read(1,'idefix','A & B');
check($calls===['https://merchantapi.idefix.com/pim/brand/search-by-name?title=A%20%26%20B'],'İdefix adresi ve sorgu kodlama.');
check($result===['brands'=>[['id'=>'48','name'=>'A & B']],'complete'=>true,'source'=>'marketplace'],'Yalnız ad ve kod dönmeli.');
$response=reply(['id'=>5,'title'=>'Ş','bookPublisher'=>false]);
check($directory->read(1,'idefix','Ş')['brands']===[['id'=>'5','name'=>'Ş']],'Tek harfli markalar da aranabilmeli.');
$response=reply(['id'=>48,'title'=>'Teka','bookPublisher'=>true]);
check(!$directory->read(1,'idefix','Teka')['brands'],'Yayınevi marka değildir.');
$response=reply([['id'=>8,'name'=>'Teka'],['id'=>9,'name'=>'Teka']]);
$result=$directory->read(1,'trendyol','TEKA');
check(in_array('https://apigw.trendyol.com/integration/product/brands/by-name?name=Teka',$calls,true),'Trendyol harf duyarlılığı.');
check($result['complete']&&array_column($result['brands'],'id')===['8','9'],'Aynı adlı farklı kodlar korunmalı.');
$response=reply([['id'=>8,'name'=>'Teka'],['id'=>9,'name'=>'Teka'],['id'=>9,'name'=>'Farklı']]);
$result=$directory->read(1,'trendyol','Teka');
check(!$result['complete']&&array_column($result['brands'],'id')===['8'],'Aynı kodda ad uyuşmazlığı tam eşleşme sayılmamalı.');
$response=reply(['success'=>true,'data'=>[['id'=>$uuid,'name'=>'Teka']]]);
$result=$directory->read(1,'pazarama','Teka');
check(end($calls)==='https://isortagimapi.pazarama.com/brand/getBrands?Page=1&Size=100&name=Teka','Pazarama resmî marka sorgusu.');
check($result===['brands'=>[['id'=>$uuid,'name'=>'Teka']],'complete'=>true,'source'=>'marketplace'],'Pazarama UUID kaybolmamalı.');
$response=reply(['success'=>true,'data'=>array_fill(0,100,['id'=>$uuid,'name'=>'Teka'])]);
check(!$directory->read(1,'pazarama','Teka')['complete'],'Dolu sayfa tüm sonuçlara kanıt değildir.');
$response=reply(['success'=>true,'data'=>[['id'=>9,'name'=>'Teka']]]);
check(!$directory->read(1,'pazarama','Teka')['brands'],'Başka pazaryerinin sayısal kodu kabul edilmemeli.');

$catalog=new InventoryCatalog($db);
$observe=static function(int $company,string $barcode,int $id,string $name='Teka')use($catalog){
    $item=InventoryCatalogPage::normalize('idefix',['products'=>[['barcode'=>$barcode,'vendorStockCode'=>'S-'.$barcode,
        'title'=>'Örnek','inventoryQuantity'=>2,'brandId'=>$id,'matchedProduct'=>['brand'=>$name]]]],0)['items'][0];
    return $catalog->ingest($company,'idefix',$item);
};
$observe(1,'4006381333931',145);
$observe(2,'4006381333931',146);
$observe(1,'9780201379624',147);
$db->run("UPDATE inventory_listings SET evidence=json_set(evidence,'$.catalogRemoved',1) WHERE remote_id='9780201379624'");
$response=['status'=>503,'body'=>'private'];
$before=$db->pdo->query('SELECT total_changes()')->fetchColumn();
$result=$directory->read(1,'idefix','TEKA');
check($result===['brands'=>[['id'=>'145','name'=>'Teka']],'complete'=>false,'source'=>'catalog'],'Katalog önerisi mağaza ve pazaryeriyle sınırlı olmalı.');
check($directory->read(1,'trendyol','Teka')===['brands'=>[],'complete'=>false,'source'=>'unavailable'],'Başka kanaldan marka alınmamalı.');
check($db->pdo->query('SELECT total_changes()')->fetchColumn()===$before,'Marka araması veri yazmamalı.');
$config['environment']='stage';
check(!$directory->read(1,'idefix','Teka')['brands'],'Test ortamı canlı katalogdan öneri almamalı.');
$config['environment']='prod';
$observe(1,'4006381333931',148,'Değişti');
check(!$directory->read(1,'idefix','Teka')['brands'],'Değişmiş marka kodu yeniden kullanılmamalı.');
$config['enabled']=false;
try{$directory->read(1,'idefix','Değişti');throw new RuntimeException('Kapalı bağlantıya izin verildi.');}catch(DomainException){}
echo "Listing brand directory OK\n";

<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/support/MarketplaceStockPilotFixture.php';

use Omnigo\{IntegrationVault,MarketplaceListingSale,MarketplaceStockFailure,MarketplaceStockPilot,MarketplaceStockSchema,PazaramaAuthClient,PazaramaStockGateway};

function expectStatus(bool $condition,string $message):void
{
    if(!$condition)throw new RuntimeException($message);
}

$fixture=new MarketplaceStockPilotFixture();
$db=$fixture->db;
MarketplaceStockSchema::installAccess($db);
$db->run("UPDATE companies SET name='FIESTA ANKASTRE' WHERE id=2");
$db->run('INSERT INTO marketplace_model_access(company_id,enabled) VALUES(2,1)');
$barcode='4006381333931';
$item=$fixture->addListing('pazarama',$barcode,'STATUS-1');
$card=$item['productKey'];
$key=tempnam(sys_get_temp_dir(),'token-key');
$settings=tempnam(sys_get_temp_dir(),'scope');
try{
    file_put_contents($key,random_bytes(32));
    file_put_contents($settings,json_encode(['pazaramaCompanies'=>[2=>hash('sha256','FIESTA ANKASTRE')]],JSON_THROW_ON_ERROR));
    $pilot=MarketplaceStockPilot::load($settings);
    $vault=new IntegrationVault($db,$key);
    $seller='0b13187a-e535-44be-9530-5df03b447f26';
    $vault->save(2,['enabled'=>true,'sellerId'=>$seller,'apiKey'=>'fixture-api-key','apiSecret'=>'fixture-api-secret'],'pazarama');
    $token='test.'.rtrim(strtr(base64_encode(json_encode(['client_seller_id'=>$seller])),'+/','-_'),'=').'.test';
    $auth=new PazaramaAuthClient(static fn()=>['status'=>200,'body'=>json_encode(['access_token'=>$token,'token_type'=>'Bearer','expires_in'=>600])]);
    $product=['state'=>0,'productStatus'=>1,'stockCode'=>'STATUS-1','code'=>$barcode,'stockCount'=>5,'salePrice'=>100,'listPrice'=>120];
    $writes=0;
    $defer=true;
    $gateway=new PazaramaStockGateway(static function($method,$url,$headers,$body)use(&$product,&$writes){
        if($method==='GET')$data=['sellerProducts'=>[$product],'nextCursor'=>null];
        else{
            ++$writes;
            $status=json_decode($body,true)['productItem'];
            $data=['result'=>[['success'=>true]+$status]];
        }
        return ['status'=>200,'body'=>json_encode(['success'=>true,'data'=>$data])];
    },$auth,static function($deadline,$send)use(&$defer){
        if($defer)throw new MarketplaceStockFailure(retryable:true,writeDeferred:true);
        return $send();
    });
    $sale=new MarketplaceListingSale($db,$pilot,$vault,static fn()=>$gateway);
    $blocked=new MarketplaceListingSale($db,MarketplaceStockPilot::load($settings.'.missing'),$vault);
    expectStatus(!$blocked->offers(2,$card)['offers'][0]['writable'],'Pazarama yazma yetkisi gereklidir.');
    expectStatus($sale->offers(2,$card)['offers'][0]['writable'],'Pazarama izni doğrulanamadı.');
    $sale->enqueue(2,$card,['active'=>false]+$item,$fixture->actor);
    $row=$db->one('SELECT * FROM marketplace_listing_transfers');
    $plan=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
    $sale->advance($row,$plan);
    expectStatus($writes===0&&$plan['lines'][0]['state']==='waiting','Gönderilmemiş iş tekrar sıraya alınmalı.');
    $defer=false;
    $sale->advance($row,$plan);
    $sale->advance($row,$plan);
    expectStatus($writes===1&&$plan['lines'][0]['state']==='sending','Yanıt tek başına yeterli değil.');
    $product['productStatus']=0;
    $sale->advance($row,$plan);
    expectStatus($writes===1&&$plan['lines'][0]['state']==='sending','Başka kapalı durumlar satıcı kapatması sayılmamalı.');
    $product['productStatus']=10;
    $copy=$plan;
    $product['stockCount']=0;
    $sale->advance($row,$copy);
    expectStatus($copy['lines'][0]['state']==='uncertain','Değişen stok başarı sayılmamalı.');
    $product['stockCount']=5;
    $sale->advance($row,$plan);
    expectStatus($writes===1&&$plan['lines'][0]['state']==='succeeded','Pazaryerinden tekrar okunmalı.');
    echo "Pazarama satış durumu doğrulandı.\n";
}finally{
    unlink($key);
    unlink($settings);
}

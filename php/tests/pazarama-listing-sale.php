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
    $fixture->addListing('trendyol',$barcode,'STATUS-1',$card);
    $vault->save(2,['enabled'=>true,'apiKey'=>'fixture','apiSecret'=>'fixture'],'n11');
    $fixture->addListing('n11',$barcode,'STATUS-1',$card);
    $offers=array_column($sale->offers(2,$card)['offers'],null,'provider');
    expectStatus(count($offers)===2&&$offers['Pazarama']['key']!==$offers['n11']['key'],'Aynı barkodlu kanallar ayrı seçilmeli.');
    try{
        $sale->enqueue(2,$card,['active'=>false]+$item,$fixture->actor);
        throw new RuntimeException('Ortak barkod tek başına kanal seçmemeli.');
    }catch(OutOfBoundsException){}
    $sale->enqueue(2,$card,['active'=>false,'listingKey'=>$offers['Pazarama']['key']]+$item,$fixture->actor);
    $row=$db->one('SELECT * FROM marketplace_listing_transfers');
    $plan=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
    expectStatus($plan['sale']['provider']==='pazarama'&&$plan['sale']['key']===$item['listingKey'],'Pazarama ilanı seçilmeli.');
    expectStatus($sale->offers(2,$card,$item['requestId'])['status']['listingKey']===$offers['Pazarama']['key'],'İşlem doğru sütuna dönmeli.');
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
    foreach($db->all('SELECT provider,evidence FROM inventory_listings WHERE company_id=? AND listing_key=?',[2,$item['listingKey']]) as $other){
        $active=json_decode($other['evidence'],true,64,JSON_THROW_ON_ERROR)['saleActive'];
        expectStatus((bool)$active===($other['provider']!=='Pazarama'),'Başka kanaldaki satış durumu değişmemeli.');
    }
    $plan['sale']['active']=true;
    $plan['lines'][0]['state']='waiting';
    unset($plan['sale']['before'],$plan['sale']['verifyUntil']);
    $sale->advance($row,$plan);
    $product['productStatus']=1;
    $sale->advance($row,$plan);
    $opened=$db->one("SELECT observed_at,evidence FROM inventory_listings WHERE company_id=2 AND provider='Pazarama' AND listing_key=?",[$item['listingKey']]);
    $proof=json_decode($opened['evidence'],true,64,JSON_THROW_ON_ERROR);
    expectStatus($writes===2&&$plan['lines'][0]['state']==='succeeded'&&$proof['saleActive']===1
        &&$proof['pazaramaSaleCheckedAt']===$opened['observed_at'],'Açılış kanıtı aynı stok gözlemiyle tüm ekranlarda kullanılmalı.');
    echo "Pazarama satış durumu doğrulandı.\n";
}finally{
    unlink($key);
    unlink($settings);
}

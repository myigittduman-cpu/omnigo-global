<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/support/MarketplaceStockPilotFixture.php';

use Omnigo\{HepsiburadaStockGateway,IntegrationVault,MarketplaceListingSale,MarketplaceListingTransfers,MarketplaceStockPilot,MarketplaceStockSchema,PttavmStockGateway,TrendyolStockGateway};

function verifySale(bool $expected,string $message):void{
    if(!$expected)throw new RuntimeException($message);
}

$fixture=new MarketplaceStockPilotFixture();$db=$fixture->db;
MarketplaceStockSchema::installAccess($db);
$db->run("UPDATE companies SET name='FIESTA ANKASTRE' WHERE id=2");
$db->run('INSERT INTO marketplace_model_access(company_id,enabled) VALUES(2,1)');
$key=tempnam(sys_get_temp_dir(),'listing-sale-test-');
try{
    file_put_contents($key,random_bytes(32));
    $vault=new IntegrationVault($db,$key);
    $vault->save(2,['enabled'=>true,'merchantId'=>'01234567-1234-1234-1234-0123456789ab',
        'username'=>'merchant-test','serviceKey'=>'fixture-key','userAgent'=>'Omnigo-Test'],'hepsiburada');
    $active=true;$writes=[];
    $gateway=new HepsiburadaStockGateway(function(string $method,string $url,mixed $body)use(&$active,&$writes):array{
        if($method==='GET')return ['listings'=>[['merchantSku'=>'SKU-32','hepsiburadaSku'=>'HB-product-32',
            'listingId'=>'source-hepsiburada','availableStock'=>5,'price'=>120,'isSalable'=>$active]]];
        $writes[]=[$url,$body];$active=str_ends_with($url,'/activate');
        return [];
    });
    $sale=new MarketplaceListingSale($db,MarketplaceStockPilot::load(),$vault,static fn()=>$gateway);
    verifySale($sale->enabled(2)&&!$sale->enabled(1),'Yalnız yetkili Fiesta ve Terzioğlu mağazaları.');
    $card=$fixture->inputs['hepsiburada']['productKey'];$listing=$fixture->inputs['hepsiburada']['listingKey'];
    $offer=$sale->offers(2,$card)['offers'][0];
    verifySale($offer['active']&&$offer['writable'],'Mevcut Hepsiburada bağlantısı kullanılmalı.');
    $input=['listingKey'=>$listing,'requestId'=>'test-listing-sale-close-001','active'=>false,'confirmed'=>true];
    $queued=$sale->enqueue(2,$card,$input,$fixture->actor);
    verifySale($sale->enqueue(2,$card,$input,$fixture->actor)===$queued&&$writes===[],'Onay aynı komutu tekrar oluşturmamalı.');
    $row=$db->one('SELECT * FROM marketplace_listing_transfers');
    $plan=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
    $sale->advance($row,$plan);
    verifySale(count($writes)===1&&str_ends_with($writes[0][0],'/sku/HB-product-32/deactivate')
        &&json_encode($writes[0][1])==='{}'&&$plan['lines'][0]['state']==='sending','Sadece seçilen ilan ve satış durumu gönderilmeli.');
    $sale->advance($row,$plan);
    verifySale(count($writes)===1&&$plan['lines'][0]['state']==='succeeded','Pazaryerinden geri okuma satışı doğrular. İkinci gönderim yapılmaz.');
    $db->run('UPDATE marketplace_listing_transfers SET payload=?,done=1 WHERE request_id=?',[json_encode($plan,JSON_THROW_ON_ERROR),$input['requestId']]);
    $sent=$sale->offers(2,$card,$input['requestId'])['status'];
    verifySale($sent['done']&&$sent['active']===false&&$sent['state']==='succeeded','Arayüz gerçek sonucu takip etmeli.');

    $next=$sale->enqueue(2,$card,[...$input,'requestId'=>'test-listing-sale-reopen-002','active'=>true],$fixture->actor);
    $candidate=$db->one('SELECT * FROM marketplace_listing_transfers WHERE request_id=?',[$next['requestId']]);
    $blocked=json_decode($candidate['payload'],true);
    $db->run("UPDATE records SET version=version+1 WHERE company_id=2 AND kind='integration_hepsiburada'");
    $sale->advance($candidate,$blocked);
    verifySale(count($writes)===1&&$blocked['lines'][0]['state']==='failed','Bağlantı değiştirilirse aynı ilan yeniden gönderilmez.');
    $db->run('UPDATE marketplace_listing_transfers SET payload=?,done=1,created=1 WHERE request_id=?',
        [json_encode($blocked,JSON_THROW_ON_ERROR),$next['requestId']]);
    $report=(new MarketplaceListingTransfers($db))->status(2,null,0);
    verifySale($report['items'][0]['requestId']===$next['requestId']&&$report['items'][0]['lines'][0]['retryable']
        &&$report['items'][1]['requestId']===$input['requestId'],'Eski hata yeni başarılı gönderimin önünde listelenmeli.');
    verifySale($sale->offers(2,$card)['offers'][0]['active']===false,'Doğrulanan durum tekrar açılan ekranda korunmalı.');

    $vault->save(2,['enabled'=>true,'supplierId'=>'100','apiKey'=>'fixture','apiSecret'=>'fixture'],'trendyol');
    $trListing=$fixture->addListing('trendyol','999900002','SKU-32',$card)['listingKey'];
    $batch=['confirmed'=>true,'changes'=>[
        ['listingKey'=>$listing,'requestId'=>'test-batch-sale-open-001','active'=>true],
        ['listingKey'=>$trListing,'requestId'=>'test-batch-sale-close-002','active'=>false],
    ]];
    $invalid=$batch;$invalid['changes'][1]['listingKey']=hash('sha256','other-card');
    try{
        $sale->enqueueBatch(2,$card,$invalid,$fixture->actor);
        throw new RuntimeException('Başka kartın ilanı gönderilemez.');
    }catch(OutOfBoundsException){}
    verifySale(!$sale->offers(2,$card)['pending'],'Geçersiz satırdaki diğer değişiklikler kuyruğa girmemeli.');
    $accepted=$sale->enqueueBatch(2,$card,$batch,$fixture->actor);
    verifySale(count($accepted['requests'])===2&&$accepted===$sale->enqueueBatch(2,$card,$batch,$fixture->actor),
        'Tek Kaydet iki ilanı bir kez kuyruğa almalı.');
    $anotherCard=$fixture->inputs['n11']['productKey'];
    $page=$sale->page(2,[$card,$anotherCard],array_column($accepted['requests'],'requestId'))['cards'];
    verifySale(count($page[$card]['statuses'])===2&&$page[$card]['pending']&&!$page[$anotherCard]['pending']
        &&!$page[$anotherCard]['statuses'],'İşlem durumları yalnız ilgili stok satırında okunmalı.');

    $pttTransport=static function($method,$url,$headers,$body){
        verifySale($method==='PUT'&&str_ends_with($url,'/35/status')&&json_decode($body,true)===['isActive'=>false],'PttAVM ayrı stok veya fiyat yazmamalı.');
        return ['status'=>200,'body'=>'{"success":true}'];
    };
    (new PttavmStockGateway($pttTransport))->switchSale(['enabled'=>true,'sellerId'=>'21','apiKey'=>'fixture','accessToken'=>'fixture'],
        ['sellerId'=>'21','remoteIds'=>['35']],false,time()+5);
    $trTransport=static function($method,$url,$headers,$body){
        if($method==='PUT'){
            verifySale(str_ends_with($url,'/products/archive-state')&&json_decode($body,true)===['items'=>[['barcode'=>'999900001','archived'=>false]]],
                'Trendyol aynı satış API hesabıyla seçilen barkodu arşivden çıkarmalı.');
            return ['status'=>200,'body'=>'{"batchRequestId":"test-order-archive"}'];
        }
        return ['status'=>200,'body'=>json_encode(['batchRequestId'=>'test-order-archive','batchRequestType'=>'ProductArchiveUpdate','status'=>'COMPLETED',
            'items'=>[['requestItem'=>['barcode'=>'999900001','archived'=>false,'supplierId'=>100],'status'=>'SUCCESS']]])];
    };
    $tr=new TrendyolStockGateway($trTransport);
    $config=['enabled'=>true,'supplierId'=>'100','apiKey'=>'fixture','apiSecret'=>'fixture'];
    $receipt=$tr->switchSale($config,['barcode'=>'999900001','remoteIds'=>['999900001'],'sellerId'=>'100'],true,time()+5);
    verifySale($receipt==='test-order-archive'&&$tr->saleReceipt($config,$receipt,'999900001',true,time()+5)==='done','Trendyol onayı barkod ve hesap bazında doğrulanmalı.');
    echo "Satışa açma ve kapatma, mağaza izolasyonu, tek gönderim ve kayıt sırası doğrulandı.\n";
}finally{unlink($key);}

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
\Omnigo\OrderNotificationSchema::install($db);
$db->run("UPDATE companies SET name='FIESTA ANKASTRE' WHERE id=2");
$db->run('INSERT INTO marketplace_model_access(company_id,enabled) VALUES(2,1)');
$db->run("UPDATE inventory_listings SET evidence=json_set(evidence,'$.identityVerified',json('true')) WHERE company_id=2 AND provider='Hepsiburada'");
$key=tempnam(sys_get_temp_dir(),'listing-sale-test-');
try{
    file_put_contents($key,random_bytes(32));
    $vault=new IntegrationVault($db,$key);
    $vault->save(2,['enabled'=>true,'merchantId'=>'01234567-1234-1234-1234-0123456789ab',
        'username'=>'merchant-test','serviceKey'=>'fixture-key','userAgent'=>'Omnigo-Test'],'hepsiburada');
    $vault->save(2,['enabled'=>true,'apiKey'=>'fixture','apiSecret'=>'fixture'],'n11');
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
    $db->run("INSERT OR REPLACE INTO inventory_catalog_verified_passes VALUES(?,?,?,?)",[2,'idefix',time()-300,time()-100]);
    foreach(['current','old','pool','reference'] as $case){
        $db->run('INSERT INTO inventory_listings VALUES(?,?,?,?,?,?,?,?,?)',[2,$case==='reference'?'Koçtaş':'idefix',hash('sha256',$case),
            $case==='reference'?'catalog-koctas:'.str_repeat('a',64):$case,$card,'test-'.$case,
            $case==='pool'?'{"idefixPoolStatus":"ready_for_sale"}':'{}',$case==='current'?0:null,gmdate('c',time()-($case==='old'?3600:90))]);
    }
    $visible=array_column($sale->offers(2,$card)['offers'],'sku');
    $currentOffer=array_column($sale->offers(2,$card)['offers'],null,'sku')['test-current'];
    verifySale($currentOffer['outOfStock']&&$currentOffer['active']===null,'A zero quantity must not fabricate a disabled listing switch.');
    verifySale(in_array('test-current',$visible,true)&&!array_intersect($visible,['test-old','test-pool','test-reference']),
        'Only current seller offers, including zero stock, should appear in the sale picker.');
    $db->run("DELETE FROM inventory_listings WHERE company_id=2 AND product_key=? AND sku LIKE 'test-%'",[$card]);
    $input=['listingKey'=>$listing,'requestId'=>'test-listing-sale-close-001','active'=>false,'confirmed'=>true];
    $queued=$sale->enqueue(2,$card,$input,$fixture->actor);
    verifySale($sale->enqueue(2,$card,$input,$fixture->actor)===$queued&&$writes===[],'Onay aynı komutu tekrar oluşturmamalı.');
    $row=$db->one('SELECT * FROM marketplace_listing_transfers');
    $plan=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
    $sale->advance($row,$plan);
    verifySale(count($writes)===1&&str_ends_with($writes[0][0],'/sku/HB-product-32/deactivate')
        &&json_encode($writes[0][1])==='{}'&&$plan['lines'][0]['state']==='sending','Sadece seçilen ilan ve satış durumu gönderilmeli.');
    verifySale(!$db->one("SELECT 1 FROM audit WHERE company_id=2 AND action='catalog_readback:Hepsiburada'"),
        'Pazaryerinden onay alınmadan kapanış kaydedilmemeli.');
    $sale->advance($row,$plan);
    verifySale(count($writes)===1&&$plan['lines'][0]['state']==='succeeded','Pazaryerinden geri okuma satışı doğrular. İkinci gönderim yapılmaz.');
    $event=$db->one("SELECT id FROM order_notifications WHERE company_id=2 AND event_type='operation' ORDER BY id DESC LIMIT 1");
    verifySale((bool)$event,'Verified sale change must notify');
    $notice=(new \Omnigo\OperationalNotifications($db))->summary(2,(int)$event['id']);
    verifySale(str_contains($notice['message'],'İşlemi yapan: Yönetici')&&!str_contains($notice['message'],'qa@example.test'),'Original operator display name only');
    $readback=$db->one("SELECT after_value FROM audit WHERE company_id=2 AND action='catalog_readback:Hepsiburada'");
    verifySale($readback&&json_decode($readback['after_value'],true)['changes']['saleActive']===['before'=>true,'after'=>false],
        'Teyitli kapanış miktar kanıtından ayrı kaydedilir.');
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
    $db->run("INSERT INTO companies VALUES(3,'TERZİOĞLU SHOP')");
    $db->run('INSERT INTO marketplace_model_access(company_id,enabled) VALUES(3,1)');
    $db->run("INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,updated)
        SELECT 3,product_key,title,sku,barcode,image_url,updated FROM inventory_products WHERE company_id=2 AND product_key=?",[$card]);
    $db->run("INSERT INTO inventory_listings SELECT 3,provider,listing_key,remote_id,product_key,sku,evidence,source_quantity,observed_at
        FROM inventory_listings WHERE company_id=2 AND listing_key=?",[$trListing]);
    $vault->save(3,['enabled'=>true,'supplierId'=>'200','apiKey'=>'fixture','apiSecret'=>'fixture'],'trendyol');
    $trChange=['listingKey'=>$trListing,'requestId'=>'test-batch-sale-close-002','active'=>false];
    foreach([2,3] as $company){
        $page=$sale->page($company,[$card],[]);
        verifySale($page['excludedProviders']===['Trendyol']&&!in_array('Trendyol',array_column($page['cards'][$card]['offers'],'provider'),true)
            &&!in_array('Trendyol',array_column($sale->offers($company,$card)['offers'],'provider'),true),'Trendyol satış tablosunda listelenmemeli.');
        try{
            $sale->enqueue($company,$card,[...$trChange,'confirmed'=>true],$fixture->actor);
            throw new RuntimeException('Önceki ekran Trendyol ilanını değiştirememeli.');
        }catch(DomainException){}
    }
    $legacyPlan=['sale'=>['provider'=>'trendyol','active'=>false,'sku'=>'SKU-32'],'lines'=>[['state'=>'waiting']]];
    $guardedSale=new MarketplaceListingSale($db,MarketplaceStockPilot::load(),$vault,
        static fn()=>throw new RuntimeException('Bekleyen Trendyol işlemi bağlantıya ulaşmamalı.'));
    $guardedSale->advance(['company_id'=>2],$legacyPlan);
    verifySale($legacyPlan['lines'][0]['state']==='failed','Daha önce sıraya alınan Trendyol yazımı durdurulmalı.');

    $batch=['confirmed'=>true,'changes'=>[
        ['listingKey'=>$listing,'requestId'=>'test-batch-sale-open-001','active'=>true],
        $trChange,
    ]];
    try{
        $sale->enqueueBatch(2,$card,$batch,$fixture->actor);
        throw new RuntimeException('Trendyol içeren toplu satış işlemi engellenmeli.');
    }catch(DomainException){}
    verifySale(!$sale->offers(2,$card)['pending'],'Engellenen satırdaki diğer değişiklikler kuyruğa girmemeli.');

    $vault->save(2,['enabled'=>true,'sellerId'=>'21','apiKey'=>'fixture','accessToken'=>'fixture'],'pttavm');
    $pttListing=$fixture->addListing('pttavm','35','SKU-32',$card)['listingKey'];
    $db->run('UPDATE inventory_listings SET evidence=? WHERE company_id=2 AND listing_key=?',
        [json_encode(['saleActive'=>true,'stockBarcode'=>'999900002'],JSON_THROW_ON_ERROR),$pttListing]);
    $batch['changes'][1]=[...$trChange,'listingKey'=>$pttListing];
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
    verifySale($page[$anotherCard]['offers'][0]['provider']==='n11'&&$page[$anotherCard]['offers'][0]['writable'],
        'Bağlı n11 ilanı açılıp kapatılabilmeli.');

    $pttTransport=static function($method,$url,$headers,$body){
        verifySale($method==='PUT'&&str_ends_with($url,'/35/status')&&json_decode($body,true)===['isActive'=>false],'PttAVM ayrı stok veya fiyat yazmamalı.');
        return ['status'=>200,'body'=>'{"success":true}'];
    };
    (new PttavmStockGateway($pttTransport))->switchSale(['enabled'=>true,'sellerId'=>'21','apiKey'=>'fixture','accessToken'=>'fixture'],
        ['sellerId'=>'21','remoteIds'=>['35']],false,time()+5);
    $trTransport=static function($method,$url,$headers,$body){
        verifySale($method==='GET'&&str_ends_with($url,'/products/batch-requests/test-order-archive'),
            'Trendyol için yalnız önceki işlem sonucu okunabilir.');
        return ['status'=>200,'body'=>json_encode(['batchRequestId'=>'test-order-archive','batchRequestType'=>'ProductArchiveUpdate','status'=>'COMPLETED',
            'items'=>[['requestItem'=>['barcode'=>'999900001','archived'=>false,'supplierId'=>100],'status'=>'SUCCESS']]])];
    };
    $tr=new TrendyolStockGateway($trTransport);
    $config=['enabled'=>true,'supplierId'=>'100','apiKey'=>'fixture','apiSecret'=>'fixture'];
    foreach([false,true] as $active){
        try{
            $tr->switchSale($config,['barcode'=>'999900001','remoteIds'=>['999900001'],'sellerId'=>'100'], $active,time()+5);
            throw new RuntimeException('Trendyol satış durumunda arşiv işlemi kullanılmamalı.');
        }catch(DomainException $e){verifySale(str_contains($e->getMessage(),'stok ve fiyatı'),'Koruma nedeni açık olmalı.');}
    }
    verifySale($tr->saleReceipt($config,'test-order-archive','999900001',true,time()+5)==='done','Trendyol onayı barkod ve hesap bazında doğrulanmalı.');
    echo "Satışa açma ve kapatma, mağaza izolasyonu, tek gönderim ve kayıt sırası doğrulandı.\n";
}finally{unlink($key);}

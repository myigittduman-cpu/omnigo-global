<?php
declare(strict_types=1);require dirname(__DIR__).'/bootstrap.php';require __DIR__.'/support/MarketplaceStockPilotFixture.php';
use Omnigo\{IntegrationVault,MarketplaceStockSchema,ProductStockTransfer,MarketplaceListingTransferWorker};
$f=new MarketplaceStockPilotFixture();$db=$f->db;(new \Omnigo\MarketplacePriceQueue($db))->install();MarketplaceStockSchema::installAccess($db);$db->run('INSERT INTO marketplace_model_access VALUES(2,1)');$card=$f->inputs['hepsiburada']['productKey'];foreach(['n11','trendyol'] as $provider)$db->run('UPDATE inventory_listings SET product_key=? WHERE company_id=2 AND product_key=?',[$card,$f->inputs[$provider]['productKey']]);
$key=tempnam(sys_get_temp_dir(),'product-stock-transfer-');
try{file_put_contents($key,random_bytes(32));$vault=new IntegrationVault($db,$key);foreach(['hepsiburada','n11','trendyol'] as $provider)$vault->save(2,['enabled'=>true],$provider);$db->run("UPDATE records SET updated=? WHERE company_id=2",[gmdate('c',time()-200)]);
$protected=fn()=>serialize([$db->all('SELECT * FROM records'),$db->all('SELECT * FROM inventory_products'),$db->all('SELECT * FROM inventory_listings'),$db->all('SELECT * FROM company_profiles'),$db->all('SELECT * FROM marketplace_model_access')]);$before=$protected();$service=new ProductStockTransfer($db,$vault);$input=['productKey'=>$card,'requestId'=>'product-shared-transfer-001','amount'=>0];$saved=$service->submit(2,$input,$f->actor);if($saved['done']||!$saved['requestId'])throw new RuntimeException('Gönderim sıraya alınmadı.');if($service->submit(2,$input,$f->actor)!==$saved)throw new RuntimeException('Tekrar kayıt aynı işi kullanmalı.');
$status=new \Omnigo\InventoryProductStock($db);
$read=$status->status(2,$input['requestId'],$f->actor);
if($read['requestId']!==$input['requestId']||$read['state']!=='done'||$read['marketplaceTransfer']!==$saved
    ||isset($read['marketplaceTransferRequired'])||!isset($read['stock']['version']))
    throw new RuntimeException('A lost common-stock response must resolve to the original queued transfer.');
foreach([[1,$f->actor],[2,['id'=>99,'role'=>'admin']]] as [$company,$actor]){
    try{
        $status->status($company,$input['requestId'],$actor);
        throw new RuntimeException('A different company or actor read the stock request.');
    }catch(OutOfBoundsException|\Omnigo\HttpError){}
}
if(count($db->all('SELECT * FROM marketplace_listing_transfers'))!==1||$db->one('SELECT * FROM marketplace_stock_requests'))
    throw new RuntimeException('Status checks must not enqueue marketplace writes.');
$payload=json_decode($db->one('SELECT payload FROM marketplace_listing_transfers')['payload'],true);foreach($payload['changes'] as $change)if($change!==['quantity'=>0,'priceCents'=>null])throw new RuntimeException('Ortak sayım yalnız stok gönderir.');if(count($payload['changes'])!==3||$before!==$protected())throw new RuntimeException('Kaynaklar değişti.');
(new MarketplaceListingTransferWorker($db,\Omnigo\MarketplaceStockPilot::load()))->tick();if(count($db->all('SELECT * FROM marketplace_stock_requests'))!==3||count($db->all('SELECT * FROM marketplace_price_jobs'))!==0)throw new RuntimeException('Yalnız stok kuyrukları oluşmalı.');echo "Ortak stok pazaryeri gönderimi: tekrar, sıfır stok, üç hedef, kaynak koruması ve ayrı kuyruk doğrulandı.\n";
}finally{unlink($key);}

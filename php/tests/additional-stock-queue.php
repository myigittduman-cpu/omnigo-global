<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/support/MarketplaceStockPilotFixture.php';
use Omnigo\{MarketplaceStockSchema,MarketplacePriceQueue,MarketplaceProviderWrites,MarketplaceListingTransfers,MarketplaceListingTransferWorker,MarketplaceStockPilot,ActiveMarketplaceListings,HttpError};
$f=new MarketplaceStockPilotFixture();$db=$f->db;$checks=0;
function queue660(bool $ok,string $message):void{global $checks;$checks++;if(!$ok)throw new RuntimeException($message);}
function queueReject660(callable $call,string $message):void{try{$call();}catch(DomainException|InvalidArgumentException|HttpError){queue660(true,$message);return;}throw new RuntimeException($message);}
MarketplaceStockSchema::installAccess($db);$db->run('INSERT INTO marketplace_model_access(company_id,enabled) VALUES(2,1)');
$prices=new MarketplacePriceQueue($db);$prices->install();
foreach(['pttavm'=>'15','koctas'=>'91'] as $provider=>$remote){
 $db->run('INSERT INTO records(company_id,kind,payload,version,updated) VALUES(?,?,?,1,?)',[2,'integration_'.$provider,'{}',gmdate('c',time()-300)]);
 $db->run('INSERT INTO inventory_catalog_jobs(company_id,provider,last_success) VALUES(?,?,?)',[2,$provider,gmdate('c',time()-5)]);
 $db->run("INSERT INTO inventory_catalog_progress(company_id,provider,state,started_at,completed_at) VALUES(?,?,'complete',?,?)",[2,$provider,time()-100,time()-5]);
 $f->inputs[$provider]=$f->addListing($provider,$remote,'SKU-'.$provider);
 $f->gateways[$provider]=new PilotTestGateway($provider,$remote);
 $input=$f->inputs[$provider];
 if($provider==='pttavm'){
  queue660((new ActiveMarketplaceListings($db))->writableProductTargets(2,$input['productKey'])===[],'PttAVM doğrulanmış güncelleme barkodu olmadan açılmaz.');
  $db->run('UPDATE inventory_listings SET evidence=? WHERE company_id=2 AND listing_key=?',[json_encode(['saleActive'=>true,'stockBarcode'=>'supplier-barcode','stockHasVariants'=>false]),$input['listingKey']]);
 }
 queue660(count((new ActiveMarketplaceListings($db))->writableProductTargets(2,$input['productKey']))===1,'Yeni sağlayıcı tekil, güncel ve aktif ilanla açılır.');
 if($provider==='koctas'){
  $db->run('UPDATE inventory_listings SET evidence=? WHERE company_id=2 AND listing_key=?',[json_encode(['saleActive'=>false,'stockWriteEligible'=>true]),$input['listingKey']]);
  queue660(count((new ActiveMarketplaceListings($db))->writableProductTargets(2,$input['productKey']))===1,'Kaynağı doğrulanan kapalı Koçtaş ilanı fiyat/stok için görünür.');
  $db->run('UPDATE inventory_listings SET evidence=? WHERE company_id=2 AND listing_key=?',[json_encode(['saleActive'=>false,'stockWriteEligible'=>false]),$input['listingKey']]);
  queue660((new ActiveMarketplaceListings($db))->writableProductTargets(2,$input['productKey'])===[],'Bilinmeyen kapanma nedeni gönderime açılmaz.');
  $db->run('UPDATE inventory_listings SET evidence=? WHERE company_id=2 AND listing_key=?',[json_encode(['saleActive'=>true,'stockWriteEligible'=>true]),$input['listingKey']]);
 }
 queueReject660(fn()=>$f->queue->submit(2,$input,['id'=>20,'role'=>'client']),'Mağaza kullanıcısı gönderim başlatamaz.');
 $job=$f->queue->submit(2,$input,$f->actor);$same=$f->queue->submit(2,$input,$f->actor);
 queue660($job===$same,'Aynı istek tekrarlandığında yeni iş açılmaz.');
 $f->gateways[$provider]->receiptStatus='done';$f->tick();$f->tick();
 queue660($f->status($job['requestId'])==='succeeded'&&$f->gateways[$provider]->posts===1,'Sıfır stok yalnız bir kez gönderilir ve yeniden okunarak doğrulanır.');
 if($provider==='pttavm'){
  queueReject660(fn()=>$f->queue->submit(2,[...$input,'quantity'=>10000,'requestId'=>'request-ptt-max-00001'],$f->actor),'PttAVM üst sınır kuyruğa alınmadan korunur.');
  queueReject660(fn()=>$f->queue->submit(2,[...$input,'requestId'=>'request-ptt-repeat-00001'],$f->actor),'PttAVM aynı başarılı stok isteği beş dakika dolmadan tekrarlanmaz.');
  queueReject660(fn()=>$prices->add(2,['productKey'=>$input['productKey'],'priceCents'=>100,'requestId'=>'request-ptt-price-00001','confirmed'=>true],$f->actor),'PttAVM asgari fiyatı kuyruğa alınmadan korunur.');
 }
 $saved=$prices->add(2,['productKey'=>$input['productKey'],'priceCents'=>12345,'requestId'=>'request-price-'.$provider.'-00001','confirmed'=>true],$f->actor);
 queue660(count($saved)===1&&$saved[0]['provider']===$provider,'Fiyat yalnız seçilen sağlayıcının kalıcı kuyruğuna alınır.');
 queue660($db->one('SELECT COUNT(*) n FROM marketplace_price_jobs WHERE company_id=1')['n']===0,'Başka mağaza etkilenmez.');
}
queue660(!MarketplaceProviderWrites::idefixApproved($db,2),'GET bağlantısı İdefix yazma onayı sayılmaz.');
$db->run("INSERT INTO records(company_id,kind,payload,version,updated) VALUES(2,'integration_idefix','{}',3,?)",[gmdate('c')]);
$db->run("INSERT INTO records(company_id,kind,payload,version,updated) VALUES(2,'idefix_write_access',?,1,?)",[json_encode(['approved'=>true,'stageVerified'=>true,'connectionVersion'=>3]),gmdate('c')]);
queue660(MarketplaceProviderWrites::idefixApproved($db,2),'Ayrı Stage doğrulaması ve bağlantıya bağlı onay testte tanınır.');
$grant=['approved'=>true,'stageVerified'=>true,'connectionVersion'=>3];
foreach([['revoked'=>true],['expiresAt'=>time()-1],['status'=>'denied'],['cancelled'=>true]] as $flag){
    $db->run("UPDATE records SET payload=? WHERE company_id=2 AND kind='idefix_write_access'",[json_encode($grant+$flag)]);
    queue660(!MarketplaceProviderWrites::idefixApproved($db,2),'Revoked or expired approvals must not authorize writes.');
}
$db->run("UPDATE records SET payload=? WHERE company_id=2 AND kind='idefix_write_access'",[json_encode($grant)]);
$db->run("UPDATE records SET version=4 WHERE company_id=2 AND kind='integration_idefix'");queue660(!MarketplaceProviderWrites::idefixApproved($db,2),'Bağlantı değişirse önceki İdefix onayı başka anahtara taşınmaz.');

$written=false;$pending=true;$posts=0;
$db->run("UPDATE marketplace_price_jobs SET due=9999999999 WHERE provider<>'pttavm'");
$gateway=new \Omnigo\PttavmStockGateway(function($method,$url,$headers,$body,$deadline)use(&$written,&$pending,&$posts){
 if($method==='GET'&&!str_contains($url,'/tracking-result/'))$reply=['urunId'=>15,'urunKodu'=>'SKU-pttavm','shopId'=>51,'barkod'=>'supplier-barcode','miktar'=>0,'aktif'=>true,'kdVli'=>$written?123.45:120,'variantListesi'=>null];
 elseif(str_contains($url,'/stock-prices')){$posts++;$written=true;$reply=['success'=>true,'countOfProductsToBeProcessed'=>1,'trackingId'=>'queue-batch'];}
 else $reply=['trackingId'=>'queue-batch','status'=>$pending?'InProgress':'Completed','productsSubTrackingResult'=>['countOfTotalProducts'=>1,'productBasedInfos'=>[['barcode'=>'supplier-barcode','status'=>'Completed','failureReasons'=>[]]]]];
 return ['status'=>200,'body'=>json_encode($reply,JSON_THROW_ON_ERROR)];
},fn($sku,$id)=>'supplier-barcode');
$worker=new \Omnigo\MarketplacePriceWorker($db,MarketplaceStockPilot::load(),fn()=>['enabled'=>true,'sellerId'=>51,'apiKey'=>'fixture','accessToken'=>'fixture'],fn()=>$gateway);
$tick=function()use($db,$worker){$db->run("UPDATE marketplace_price_jobs SET due=0 WHERE provider='pttavm'");queue660($worker->tick(time()+20),'Bekleyen fiyat işi bulunur.');};
$tick();queue660($db->one("SELECT state FROM marketplace_price_jobs WHERE provider='pttavm'")['state']==='checking'&&$posts===1,'İlk fiyat yazımı kalıcı takip aşamasına geçer.');
$tick();queue660($db->one("SELECT state FROM marketplace_price_jobs WHERE provider='pttavm'")['state']==='checking'&&$posts===1,'Takip sürerken yeni fiyat yazımı veya erken başarı olmaz.');
$pending=false;$tick();queue660($db->one("SELECT state FROM marketplace_price_jobs WHERE provider='pttavm'")['state']==='succeeded'&&$posts===1,'Takip tamamlandıktan sonra gerçek fiyat yeniden okunarak doğrulanır.');
echo "Ek pazaryeri kuyruğu: $checks kontrol geçti.\n";

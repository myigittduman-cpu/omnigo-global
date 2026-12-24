<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/support/MarketplaceStockPilotFixture.php';
use Omnigo\{MarketplacePriceQueue,MarketplacePriceWorker,MarketplaceStockPilot,MarketplaceStockSchema};
$f=new MarketplaceStockPilotFixture();$db=$f->db;
MarketplaceStockSchema::installAccess($db);
$db->run('INSERT INTO marketplace_model_access VALUES(2,1)');
$key=$f->inputs['trendyol']['productKey'];
$db->run("UPDATE inventory_listings SET product_key=? WHERE company_id=2",[$key]);
$q=new MarketplacePriceQueue($db);
$body=['productKey'=>$key,'requestId'=>'example-price-group-1234','confirmed'=>true,'priceCents'=>2100000];
$rows=$q->add(2,$body,$f->actor);
if(count($rows)!==3||$rows!==$q->add(2,$body,$f->actor))throw new RuntimeException('Üç bağımsız ilan veya tekrar güvenliği başarısız.');
try{$q->add(1,$body,$f->actor);throw new RuntimeException('Kapalı mağaza kabul edildi.');}catch(DomainException){}
$sent=[];
$gate=function($provider)use($f,&$sent){return new class($provider,$f,$sent) {
 public function __construct(private string $p,private MarketplaceStockPilotFixture $f,private array &$sent){}
 public function read($cfg,$sku,$deadline){return ['salePriceCents'=>$this->sent[$this->p]??10000]+$this->f->gateways[$this->p]->read($cfg,$sku,$deadline);}
 public function submitPrice($cfg,$listing,$price,$deadline){if(isset($this->sent[$this->p]))throw new RuntimeException('Çift gönderim');$this->sent[$this->p]=$price;return 'example';}
};};
$w=new MarketplacePriceWorker($db,MarketplaceStockPilot::load(),fn($c,$p)=>['enabled'=>true,'company'=>$c,'channel'=>$p],$gate);
for($i=0;$i<7;$i++){$w->tick(time()+30);$db->run('UPDATE marketplace_price_jobs SET due=0');}
if(count($sent)!==3||array_unique(array_column($q->results(2,$body['requestId']),'state'))!==['succeeded'])throw new RuntimeException('Pazaryerinden fiyat doğrulaması başarısız.');
$db->run("UPDATE marketplace_price_jobs SET state='uncertain',due=0 WHERE request_id=? AND provider='n11'",[$body['requestId']]);
if(!$w->tick(time()+30)||array_unique(array_column($q->results(2,$body['requestId']),'state'))!==['succeeded']){
    throw new RuntimeException('n11 fiyatı pazaryerinde eşleştiğinde arka plan kontrolü önceki gönderimi doğrulamalı.');
}
echo "Üç kanala gönderim, tekrar güvenliği, mağaza izolasyonu ve fiyat doğrulaması geçti.\n";

$amazon=$f->addListing('amazontr','AMAZON-32','AMAZON-32');
$now=time();
$db->run("INSERT INTO records(company_id,kind,payload,version,updated) VALUES(2,'integration_amazontr','{}',1,?)",[gmdate('c',$now)]);
$db->run("INSERT INTO inventory_catalog_jobs(company_id,provider,last_success) VALUES(2,'amazontr',?)",[gmdate('c',$now-1900)]);
$db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,?)',[
    \Omnigo\DirectMarketplaceSyncAdapter::stateKey(2,'amazontr','stock'),
    json_encode(['connectionVersion'=>1,'lastCompletedAt'=>gmdate('c',$now-1900),'catalogPassStartedAt'=>$now-5000,'catalogStartedAt'=>$now-1000],JSON_THROW_ON_ERROR),$now,
]);
$db->run('UPDATE inventory_listings SET observed_at=?,evidence=? WHERE company_id=2 AND listing_key=?',[
    gmdate('c',$now-3100),json_encode(['saleActive'=>true,'stockWriteEligible'=>true,'offerPriceCents'=>574900],JSON_THROW_ON_ERROR),$amazon['listingKey'],
]);

$stockReadJob=\Omnigo\DirectMarketplaceTransfers::jobs('amazontr')['stock'];
$db->run("INSERT INTO jobs(company_id,provider,state,next_run) VALUES(2,?,'pending',?)",[$stockReadJob,$now]);
$db->run("UPDATE inventory_catalog_jobs SET error='Geçici katalog hatası' WHERE company_id=2 AND provider='amazontr'");
if(\Omnigo\MarketplaceStockJob::directCatalog($db,2,'amazontr',$now)['state']!=='verified'){
    throw new RuntimeException('Başarılı yeni sayfa okunurken önceki tamamlanan Amazon kataloğu kullanılabilmeli.');
}
$db->run("UPDATE jobs SET state='blocked',error='Pazaryeri yetkisi doğrulanamadı.' WHERE company_id=2 AND provider=?",[$stockReadJob]);
if(\Omnigo\MarketplaceStockJob::directCatalog($db,2,'amazontr',$now)['state']!=='unverified'){
    throw new RuntimeException('Amazon yetki hatasında önceki katalog gönderime açılmamalı.');
}
$db->run("UPDATE jobs SET state='pending',error=NULL WHERE company_id=2 AND provider=?",[$stockReadJob]);
$savedAmazon=$q->add(2,['productKey'=>$amazon['productKey'],'requestId'=>'amazon-price-restore-01','confirmed'=>true,'priceCents'=>574900],$f->actor);
if(count($savedAmazon)!==1||$savedAmazon[0]['provider']!=='amazontr')throw new RuntimeException('Son tamamlanan Amazon katalog turundaki ilan kayboldu.');

$amazonGateway=new class {
    public int $configured=575000,$published=574900,$posts=0,$quantity=1;
    public function read(array $config,string $sku,int $deadline):array
    {
        return ['merchantSku'=>$sku,'remoteIds'=>[$sku],'salePriceCents'=>$this->published,'configuredPriceCents'=>$this->configured,'saleActive'=>$this->quantity>0,'quantity'=>$this->quantity];
    }
    public function submitPrice(array $config,array $listing,int $price,int $deadline):string
    {
        $this->posts++;
        $this->configured=$price;
        return 'amazon-price-receipt';
    }
};
$amazonWorker=new MarketplacePriceWorker($db,MarketplaceStockPilot::load(),fn()=>[],fn()=>$amazonGateway);
$stepAmazon=static function()use($db,$amazonWorker):void{
    $db->run("UPDATE marketplace_price_jobs SET due=0 WHERE provider='amazontr'");
    $amazonWorker->tick(time()+30);
};
$stepAmazon();
$stepAmazon();
if($amazonGateway->posts!==1||$q->results(2,'amazon-price-restore-01')[0]['state']!=='succeeded'){
    throw new RuntimeException('Yayındaki fiyat zaten doğru olsa da Amazon teklif alanı eski değere dönmeli.');
}

$q->add(2,['productKey'=>$amazon['productKey'],'requestId'=>'amazon-price-delayed-01','confirmed'=>true,'priceCents'=>575000],$f->actor);
$stepAmazon();
$stepAmazon();
$waiting=$q->results(2,'amazon-price-delayed-01')[0];
if($waiting['state']!=='checking'||!str_contains($waiting['message']??'','Yayınlanan satış fiyatı')){
    throw new RuntimeException('Amazon kabulü canlı fiyat doğrulaması sayılmamalı.');
}
$db->run("UPDATE marketplace_price_jobs SET attempts=10 WHERE request_id='amazon-price-delayed-01'");
$stepAmazon();
if($amazonGateway->posts!==2||$q->results(2,'amazon-price-delayed-01')[0]['state']!=='checking'){
    throw new RuntimeException('Accepted Amazon prices must stay in read-only verification during publication.');
}
$db->run("UPDATE marketplace_price_jobs SET created=? WHERE request_id='amazon-price-restore-01'",[time()-3800]);
$db->run("UPDATE marketplace_price_jobs SET created=? WHERE request_id='amazon-price-delayed-01'",[time()-3700]);
$stepAmazon();
if($amazonGateway->posts!==2||$q->results(2,'amazon-price-delayed-01')[0]['state']!=='uncertain'){
    throw new RuntimeException('An overdue offer must not be marked as verified.');
}
$amazonGateway->published=575000;
$stepAmazon();
if($amazonGateway->posts!==2||$q->results(2,'amazon-price-delayed-01')[0]['state']!=='succeeded'){
    throw new RuntimeException('Amazon iki fiyatı eşitleyince işlem ikinci yazma olmadan doğrulanmalı.');
}
$amazonListing=static fn()=> $db->one('SELECT observed_at,evidence FROM inventory_listings WHERE company_id=2 AND listing_key=?',[$amazon['listingKey']]);
$verified=$amazonListing();
$evidence=json_decode($verified['evidence'],true,32,JSON_THROW_ON_ERROR);
if($evidence['offerPriceCents']!==575000||$evidence['saleActive']!==true||$verified['observed_at']!==gmdate('c',$now-3100)){
    throw new RuntimeException('Doğrulanmış fiyat diğer ilan verileri ve katalog tarihi korunarak hemen görünmeli.');
}
$restore=$q->add(2,['productKey'=>$amazon['productKey'],'requestId'=>'amazon-price-restore-02','confirmed'=>true,'priceCents'=>574900],$f->actor);
if(count($restore)!==1)throw new RuntimeException('Güncel ilan fiyatından eski değere geri dönülebilmeli.');
$stepAmazon();
$amazonGateway->published=574900;
$future=gmdate('c',time()+10);
$db->run('UPDATE inventory_listings SET observed_at=?,evidence=? WHERE company_id=2 AND listing_key=?',[
    $future,json_encode([...$evidence,'offerPriceCents'=>575100],JSON_THROW_ON_ERROR),$amazon['listingKey'],
]);
$stepAmazon();
$newer=$amazonListing();
if($q->results(2,'amazon-price-restore-02')[0]['state']!=='succeeded'||$newer['observed_at']!==$future
    ||json_decode($newer['evidence'],true,32,JSON_THROW_ON_ERROR)['offerPriceCents']!==575100){
    throw new RuntimeException('Daha yeni katalog gözlemi bir fiyat doğrulaması tarafından ezilmemeli.');
}

$q->add(2,['productKey'=>$amazon['productKey'],'requestId'=>'amazon-price-closed-0001','confirmed'=>true,'priceCents'=>575000],$f->actor);
$stepAmazon();
$amazonGateway->quantity=0;
$db->run("UPDATE marketplace_price_jobs SET created=? WHERE request_id='amazon-price-closed-0001'",[time()-3700]);
$stepAmazon();
$closed=$q->results(2,'amazon-price-closed-0001')[0];
if($amazonGateway->posts!==4||$closed['state']!=='failed'||$closed['message']!==MarketplacePriceWorker::AMAZON_CLOSED){
    throw new RuntimeException('A closed offer must not become a verified price or trigger a second write.');
}

echo "Amazon katalog kapsamı, kayıtlı fiyat geri dönüşü ve yayınlanan fiyat doğrulaması geçti.\n";

$ptt=$f->addListing('pttavm','PTT-32','SKU-PTT-32');
$db->run("INSERT INTO records(company_id,kind,payload,version,updated) VALUES(2,'integration_pttavm','{}',1,?)",[gmdate('c')]);
$receipt='ptt-price-receipt';
$db->run("INSERT INTO marketplace_price_jobs(company_id,request_id,listing_key,product_key,provider,sku,remote_id,price,
    actor_id,connection_version,state,due,created,attempts,receipt) VALUES(2,?,?,?,'pttavm','SKU-PTT-32','PTT-32',280000,10,1,'uncertain',0,?,10,?)",
    ['ptt-price-mismatch',$ptt['listingKey'],$ptt['productKey'],time()-17*86400,$receipt]);
$pttGateway=new class implements \Omnigo\MarketplaceAsyncPriceGateway {
    public string $tracking='pending';
    public function priceStatus(array $configuration,string $receipt,int $price,int $deadline):string{return $this->tracking;}
    public function read(array $configuration,string $sku,int $deadline):array
    {
        return ['merchantSku'=>$sku,'remoteIds'=>['PTT-32'],'salePriceCents'=>279900,'saleActive'=>true];
    }
};
$db->run("UPDATE companies SET name='VIZYONA' WHERE id=2");
$pttWorker=new MarketplacePriceWorker($db,MarketplaceStockPilot::load(),fn()=>['enabled'=>true],fn()=>$pttGateway);
$pttWorker->tick(time()+30);
if($q->results(2,'ptt-price-mismatch')[0]['state']!=='uncertain')
    throw new RuntimeException('Sonucu beklenen PTT fiyat işlemi kesin hataya dönüşmemeli.');
if((int)$db->one("SELECT due FROM marketplace_price_jobs WHERE request_id='ptt-price-mismatch'")['due']<time()+86000)
    throw new RuntimeException('Old pending receipts should be checked at most once per day.');
$pttGateway->tracking='done';
$db->run("UPDATE marketplace_price_jobs SET message='Yetki veya mağaza bağlantısı değişti.' WHERE request_id='ptt-price-mismatch'");
$pttWorker->tick(time()+30);
$pttResult=$q->results(2,'ptt-price-mismatch')[0];
if($pttResult['state']!=='failed'||$pttResult['message']!==MarketplacePriceWorker::PTT_PRICE_DIFFERENT)
    throw new RuntimeException('Tamamlanan PTT işleminin yayındaki fiyat farkı kaydedilmeli.');

$db->run("UPDATE companies SET name='FIESTA ANKASTRE' WHERE id=2");
$drafts=['hepsiburada'=>['sellerFields'=>['stockOnly'=>true]],'n11'=>['sellerFields'=>['stockOnly'=>false]]];
$db->run('INSERT INTO inventory_product_content(company_id,product_key,payload,version) VALUES(2,?,?,1)',
    [$key,json_encode(['listingDrafts'=>$drafts],JSON_THROW_ON_ERROR)]);
$manual=[...$body,'requestId'=>'manual-price-filter-001'];
$filtered=$q->add(2,$manual,$f->actor);
if(array_column($filtered,'provider')!==['n11','trendyol'])throw new RuntimeException('Sadece adet güncellenen ilan toplu fiyata eklendi.');
$db->run('UPDATE inventory_product_content SET payload=? WHERE company_id=2 AND product_key=?',['{}',$key]);
if($q->add(2,$manual,$f->actor)!==$filtered)throw new RuntimeException('Tercih değişikliği önceki gönderimin hedeflerini değiştirdi.');

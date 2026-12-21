<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{AccountSettingsSchema,Database,HepsiburadaPublicationCheck as Check,InventorySchema,
    MarketplacePublicationAccess,MarketplacePublicationQueue};

function verifyHbCheck(bool $ok,string $message):void
{
    if(!$ok)throw new RuntimeException($message);
}

function denyHbCheck(Closure $operation):void
{
    try{$operation();}catch(DomainException){return;}
    throw new RuntimeException('Beklenmeyen Hepsiburada gönderim izni.');
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$schema=file_get_contents(__DIR__.'/schema.sqlite.sql');
if($schema===false)throw new RuntimeException('SQLite test şeması okunamadı.');
$db->pdo->exec($schema);
InventorySchema::install($db);
AccountSettingsSchema::install($db);
$db->run("INSERT INTO companies VALUES(7,'FIESTA ANKASTRE'),(8,'TERZİOĞLU SHOP'),(9,'VİZYONA')");
$db->run("INSERT INTO users VALUES (1,'owner@example.test','Admin','x','admin',NULL),
    (2,'customer@example.test','Customer','x','client',7),(3,'paused@example.test','Paused','x','admin',NULL)");
$db->run('INSERT INTO account_controls(user_id,active) VALUES(3,0)');
$config=['enabled'=>true,'environment'=>'production','merchantId'=>'00000000-0000-4000-8000-000000000001',
    'username'=>'test_user','serviceKey'=>'fixture','userAgent'=>'example_dev'];
foreach([7,8,9] as $company){
    $db->run("INSERT INTO records(company_id,kind,payload,version,updated) VALUES(?,'integration_hepsiburada','{}',3,?)",
        [$company,gmdate('c')]);
}
$queue=new MarketplacePublicationQueue($db,static fn():array=>$config);
$identity=Check::automatic($db,7,3,$config);
verifyHbCheck(is_string($identity)&&$identity!=='','Mağaza bağlantısı belirlenemedi.');
$status=static fn():array=>Check::evidence($db,7,3,$identity);
$initial=[Check::OFFER=>'unverified',Check::IMPORT=>'unverified'];
verifyHbCheck($status()===$initial,'Bağlantı bilgisi gönderim kanıtı olamaz.');
verifyHbCheck($queue->connectionStatus(7,'hepsiburada')===null&&$queue->hepsiburadaVerification(7)===$initial,
    'İlk gönderime uygun olmak doğrulanmış erişim sayılmamalı.');
$db->run("INSERT INTO company_profiles(company_id,payload,version) VALUES(7,'{}',1)");
$key=str_repeat('e',64);
$db->run("INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,quantity,updated) VALUES(7,?,'Example','EXAMPLE-9','','',3,?)",[$key,gmdate('c')]);
$sample=['sku'=>'EXAMPLE-9','quantity'=>3,'priceCents'=>11099,'barcode'=>'EXAMPLE-REF','catalogSku'=>'HBCV0000ABCDEF',
    'productName'=>'Example','connectionVersion'=>3,'catalogConfirmed'=>true,'confirmed'=>true];
$sample['catalogProof']=['sku'=>$sample['catalogSku'],'gtin'=>$sample['barcode'],'name'=>'Example',
    'url'=>'https://www.hepsiburada.com/example-p-HBCV0000ABCDEF','checkedAt'=>time()];
foreach(['Pazarama','idefix'] as $provider){
    $evidence=['sourceTitle'=>'Example','sourceBarcode'=>'EXAMPLE-REF','identityVerified'=>true,'model'=>$provider==='idefix'?'HBCV0000ABCDEF':''];
    $db->run("INSERT INTO inventory_listings(company_id,provider,listing_key,remote_id,product_key,sku,evidence,source_quantity,observed_at)
        VALUES(7,?,?,'REF',?,'EXAMPLE-9',?,3,?)",[$provider,hash('sha256',$provider),$key,json_encode($evidence,JSON_THROW_ON_ERROR),gmdate('c')]);
}
foreach([['connectionVersion'=>2],['confirmed'=>false],['catalogConfirmed'=>false],['sku'=>'OTHER'],['barcode'=>'OTHER'],['catalogSku'=>'HBCV0000OTHER']] as $change)
    denyHbCheck(static fn()=>$queue->enqueueHepsiburadaOffer(7,$key,1,array_replace($sample,$change)));
foreach([['sku'=>'WRONG'],['gtin'=>'OTHER'],['checkedAt'=>time()-1900],['url'=>'https://example.test/product']] as $bad)
    denyHbCheck(static fn()=>$queue->enqueueHepsiburadaOffer(7,$key,1,[...$sample,'catalogProof'=>array_replace($sample['catalogProof'],$bad)]));
$directory=new Omnigo\HepsiburadaBarcodeDirectory($db);
$catalogRow=['code'=>'HBCV0000ABCDEF','title'=>'Example','page'=>['EXAMPLE-REF','00012','İ-001'],'seller'=>['00012'],
    'variant'=>'HBCV0000ABCDEF','primary'=>'00012','checkedAt'=>time()];
$otherRow=array_replace($catalogRow,['code'=>'HBV0000OTHER','variant'=>'HBV0000OTHER','page'=>['example-ref','12'],'primary'=>'12','seller'=>[]]);
$read=['startedAt'=>time()-10,'expected'=>2,'rows'=>[$catalogRow,$otherRow]];
denyHbCheck(static fn()=>$directory->import(7,3,$config,$read));
denyHbCheck(static fn()=>$directory->import(8,1,$config,$read));
denyHbCheck(static fn()=>$directory->import(7,1,$config,array_replace($read,['expected'=>3])));
$wrongVariant=$read;
$wrongVariant['rows'][0]['variant']='HBV0000OTHER';
denyHbCheck(static fn()=>$directory->import(7,1,$config,$wrongVariant));
verifyHbCheck(!$directory->available(7),'Eksik katalog kaydedilmemeli.');
verifyHbCheck($directory->import(7,1,$config,$read)===2&&$directory->available(7),'Dizin kaydedilemedi.');
denyHbCheck(static fn()=>$directory->import(7,1,$config,$read));
denyHbCheck(static fn()=>$directory->forProduct(9,$config,$key));
denyHbCheck(static fn()=>$directory->forProduct(7,array_replace($config,['username'=>'different_user']),$key));
$found=$directory->forProduct(7,$config,$key);
verifyHbCheck($found['sources']===['EXAMPLE-REF']&&count($found['items'])===1&&$found['items'][0]['barcodes']===['00012','EXAMPLE-REF','İ-001'],
    'Kaynak barkodu yalnızca tam eşleşen seçeneği bulmalı.');
$read['startedAt']++;
$read['rows'][1]['seller']=['EXAMPLE-REF'];
$directory->import(7,1,$config,$read);
verifyHbCheck(count($directory->forProduct(7,$config,$key)['items'])===2&&!$db->one('SELECT 1 FROM marketplace_publications'),
    'Birden fazla sonuç satışa açılmadan incelenebilmeli.');
$deleted=json_encode(['identityVerified'=>true,'deleted'=>true,'sourceBarcode'=>'12'],JSON_THROW_ON_ERROR);
$db->run("INSERT INTO inventory_listings(company_id,provider,listing_key,remote_id,product_key,sku,evidence,source_quantity,observed_at)
    VALUES(7,'n11',?,'OLD',?,'EXAMPLE-9',?,3,?)",[hash('sha256','old'),$key,$deleted,gmdate('c')]);
verifyHbCheck($directory->forProduct(7,$config,$key)['sources']===['EXAMPLE-REF'],'Silinen ilanın barkodu eşleştirilmemeli.');
denyHbCheck(static fn()=>$queue->enqueueHepsiburadaOffer(7,$key,1,array_replace($sample,['barcode'=>'00012',
    'catalogProof'=>array_replace($sample['catalogProof'],['gtin'=>'00012'])])));
$queued=$queue->enqueueHepsiburadaOffer(7,$key,1,$sample);
verifyHbCheck($queued['state']==='queued'&&$queue->enqueueHepsiburadaOffer(7,$key,1,$sample)===$queued,'Kuyruk işlemi tekil kalmalı.');
verifyHbCheck($db->one("SELECT barcode FROM inventory_products WHERE company_id=7 AND product_key=?",[$key])['barcode']==='','Stok kartı değişmemeli.');
$raw=$db->one("SELECT payload FROM marketplace_publications WHERE company_id=7 AND product_key=?",[$key]);
$saved=json_decode($raw['payload'],true,32,JSON_THROW_ON_ERROR);
$saved['_hbIssue']='Catalog mismatch';
$db->run("UPDATE marketplace_publications SET state='rejected',receipt='TRACK-1',payload=? WHERE company_id=7 AND product_key=?",
    [json_encode($saved,JSON_THROW_ON_ERROR),$key]);
$sample['catalogProof']+=['sellerCatalogSku'=>'HBC0000EXAMPLE','sellerBarcode'=>$sample['barcode'],
    'productId'=>'HBC0000EXAMPLE','singleVariant'=>true];
verifyHbCheck($queue->enqueueHepsiburadaOffer(7,$key,1,$sample)['state']==='rejected','Takip numarasız yeniden gönderim yapılamaz.');
$sample['rejectedReceipt']='TRACK-1';
foreach([['productId'=>'WRONG'],['sellerBarcode'=>'WRONG'],['singleVariant'=>false]] as $bad)
    denyHbCheck(static fn()=>$queue->enqueueHepsiburadaOffer(7,$key,1,[...$sample,'catalogProof'=>array_replace($sample['catalogProof'],$bad)]));
verifyHbCheck($queue->enqueueHepsiburadaOffer(7,$key,1,$sample)['state']==='queued','Satıcı kodu düzeltmesi kuyruğa alınamadı.');
$raw=$db->one("SELECT payload FROM marketplace_publications WHERE company_id=7 AND product_key=?",[$key]);
verifyHbCheck(json_decode($raw['payload'],true,32,JSON_THROW_ON_ERROR)['_hbPrevious']['receipt']==='TRACK-1','Ret geçmişi kayboldu.');
$prior=json_decode($raw['payload'],true,32,JSON_THROW_ON_ERROR);
$prior['_hbIssue']='Catalog mismatch';
$prior['catalogProof']['checkedAt']=time()-120;
$db->run("UPDATE marketplace_publications SET state='rejected',receipt='TRACK-2',created=?,payload=? WHERE company_id=7 AND product_key=?",
    [time()-110,json_encode($prior,JSON_THROW_ON_ERROR),$key]);
$again=$sample;
unset($again['catalogProof']['sellerCatalogSku']);
$again['rejectedReceipt']='TRACK-2';
$again['reconfirmVariant']=true;
$again['catalogProof']['checkedAt']=time();
foreach([['reconfirmVariant'=>false],['rejectedReceipt'=>'TRACK-1'],['catalogProof'=>[...$again['catalogProof'],'productId'=>'OTHER']],
    ['catalogProof'=>[...$again['catalogProof'],'checkedAt'=>time()-140]],['catalogProof'=>[...$again['catalogProof'],'sellerBarcode'=>'OTHER']]] as $bad)
    verifyHbCheck($queue->enqueueHepsiburadaOffer(7,$key,1,array_replace($again,$bad))['state']==='rejected','Eski veya yanlış kod ile tekrar denendi.');
verifyHbCheck($queue->enqueueHepsiburadaOffer(7,$key,1,$again)['state']==='queued','Doğrulanan varyant kuyruğa alınamadı.');
$readLatest=static fn()=>json_decode($db->one("SELECT payload FROM marketplace_publications WHERE company_id=7 AND product_key=?",[$key])['payload'],true,32,JSON_THROW_ON_ERROR);
$latest=$readLatest();
verifyHbCheck($latest['_hbPrevious']['receipt']==='TRACK-2'&&$latest['_hbPrevious']['previous']['receipt']==='TRACK-1'&&
    $latest['_hbPrevious']['requestSku']===$sample['catalogProof']['sellerCatalogSku']&&!isset($latest['catalogProof']['sellerCatalogSku']),
    'Doğrulanan varyant veya ret geçmişi değişti.');
$latest['_hbIssue']='Catalog mismatch';
$db->run("UPDATE marketplace_publications SET state='rejected',receipt='TRACK-3',payload=? WHERE company_id=7 AND product_key=?",
    [json_encode($latest,JSON_THROW_ON_ERROR),$key]);
verifyHbCheck($queue->enqueueHepsiburadaOffer(7,$key,1,[...$again,'rejectedReceipt'=>'TRACK-3'])['state']==='rejected','Tekrar döngüsü başladı.');

$db->run("DELETE FROM marketplace_publications WHERE company_id=7 AND product_key=?",[$key]);
foreach([8,9] as $other){
    verifyHbCheck(Check::automatic($db,$other,3,$config)===null&&$queue->connectionStatus($other,'hepsiburada')!==null&&
        $queue->hepsiburadaVerification($other)===[],
        'Diğer mağazaların bağlantıları otomatik olarak etkinleşmemeli.');
}
foreach([['environment'=>'sandbox'],['enabled'=>false],['merchantId'=>''],['serviceKey'=>'']] as $change){
    verifyHbCheck(Check::automatic($db,7,3,array_replace($config,$change))===null,'Geçersiz bağlantı kabul edildi.');
}
verifyHbCheck(Check::automatic($db,7,0,$config)===null,'Sürümsüz bağlantı kabul edildi.');
$offer=['fastListing'=>true,'catalogSku'=>'HBCV0000ABCDEF'];
foreach([0,2,3,999] as $actor)denyHbCheck(static fn()=>Check::bind($db,7,$actor,3,$config,$offer));
$bound=Check::bind($db,7,1,3,$config,$offer);
verifyHbCheck(($bound['_hbConnection']??null)===$identity&&$status()===$initial,'İlk onay tek başına kanıt sayılamaz.');
Check::requireBinding($db,7,3,$config,$bound);
denyHbCheck(static fn()=>Check::requireBinding($db,7,3,$config,$offer));
denyHbCheck(static fn()=>Check::requireBinding($db,8,3,$config,$bound));
denyHbCheck(static fn()=>Check::requireBinding($db,7,4,$config,$bound));
foreach([['merchantId'=>'00000000-0000-4000-8000-000000000002'],['username'=>'other'],['userAgent'=>'other_dev']] as $change){
    denyHbCheck(static fn()=>Check::requireBinding($db,7,3,array_replace($config,$change),$bound));
}

$record=static function(array $item,string $state,string $receipt='',int $company=7,int $version=3,string $provider='hepsiburada')use($db):void{
    static $sequence=0;
    ++$sequence;
    $db->run('INSERT INTO marketplace_publications
        (company_id,provider,barcode,product_key,actor_id,connection_version,payload,state,receipt,due,created)
        VALUES (?,?,?,?,1,?,?,?,?,0,?)',[$company,$provider,'EXAMPLE-'.$sequence,str_repeat('a',64),$version,
            json_encode($item,JSON_THROW_ON_ERROR),$state,$receipt,$sequence]);
};
$record($bound,'approved','OTHER-COMPANY',company:8);
$record($bound,'approved','OTHER-CHANNEL',provider:'n11');
$record($bound,'approved','OLD-CONNECTION',version:2);
$record([...$bound,'_hbConnection'=>'other'],'approved','OTHER-MERCHANT');
$record($offer,'approved','UNBOUND');
$record($bound,'approved');
$record($bound,'rejected','PRODUCT-REJECTION');
verifyHbCheck($status()===$initial,'Firma, pazaryeri, sürüm, onay veya makbuz uyuşmadan doğrulama yapılamaz.');
$record([...$bound,'_hbIssue'=>'Catalog mismatch'],'rejected');
verifyHbCheck($status()===$initial,'Takip numarası olmadan istek alınmış sayılmamalı.');
$record([...$bound,'_hbIssue'=>'Catalog mismatch'],'rejected','RECEIVED-REJECTED');
verifyHbCheck($status()===[Check::OFFER=>'received',Check::IMPORT=>'unverified'],'Alınan istek satışa açılış kanıtı sayılmamalı.');
verifyHbCheck(Check::bind($db,7,1,3,$config,$offer)===$bound,'Katalog reddi diğer ürünleri durdurmamalı.');
$record($bound,'waiting','PENDING');
verifyHbCheck($status()===[Check::OFFER=>'pending',Check::IMPORT=>'unverified'],'Bekleyen hızlı ilan bağımsız olmalı.');
denyHbCheck(static fn()=>Check::bind($db,7,1,3,$config,$offer));
$import=Check::bind($db,7,1,3,$config,['categoryId'=>10]);
$record($bound,'approved','CONFIRMED');
verifyHbCheck($status()===[Check::OFFER=>'verified',Check::IMPORT=>'unverified'],'Hızlı ilan onayı yeni katalog izni sayılmamalı.');
verifyHbCheck(Check::bind($db,7,1,3,$config,$offer)===$bound,'Doğrulanmış bağlantı kullanılabilmeli.');
verifyHbCheck(Check::evidence($db,7,4,Check::identity($db,7,4,$config))===$initial,'Yeni bağlantı eski kanıtı devralmamalı.');
$record([...$import,'_hbAcceptedReceipt'=>'DIFFERENT'],'waiting','IMPORT-A');
verifyHbCheck($status()[Check::IMPORT]==='pending','A different receipt cannot confirm submission.');
denyHbCheck(static fn()=>Check::bind($db,7,1,3,$config,$import));
$record([...$import,'_hbAcceptedReceipt'=>'IMPORT-B'],'waiting','IMPORT-B');
verifyHbCheck($status()[Check::IMPORT]==='accepted','Import acceptance must not imply sale approval.');
Check::bind($db,7,1,3,$config,['categoryId'=>11]);
$record($import,'waiting','IMPORT-C');
verifyHbCheck($status()[Check::IMPORT]==='accepted','A later pending application must not erase acceptance.');
$record($import,'approved','IMPORT-CONFIRMED');
$record([...$bound,'_hbDenied'=>true],'rejected');
verifyHbCheck($status()===[Check::OFFER=>'denied',Check::IMPORT=>'verified'],'Son yetki reddi sadece ilgili işlemi durdurmalı.');
denyHbCheck(static fn()=>Check::bind($db,7,1,3,$config,$offer));
Check::bind($db,7,1,3,$config,['categoryId'=>10]);
verifyHbCheck($queue->hepsiburadaVerification(7)===$status(),'Kuyruk işlem sonuçlarını ayrı göstermeli.');
$db->run("UPDATE records SET version=4 WHERE company_id=7 AND kind='integration_hepsiburada'");
verifyHbCheck($queue->hepsiburadaVerification(7)===$initial,'Bağlantı değişince önceki gönderim kanıtı kullanılmamalı.');
$db->run("UPDATE records SET version=3 WHERE company_id=7 AND kind='integration_hepsiburada'");

$grant=['approved'=>true,'connectionVersion'=>3,'integrator'=>'example_dev','stageVerified'=>true];
$preference=MarketplacePublicationAccess::preferenceKey(7,'hepsiburada');
$legacyConfig=[...$config,'userAgent'=>'vizyona_dev'];
$currentConfig=[...$config,'userAgent'=>'omnigo_dev'];
$legacyQueue=new MarketplacePublicationQueue($db,static fn():array=>$legacyConfig);
$currentQueue=new MarketplacePublicationQueue($db,static fn():array=>$currentConfig);
verifyHbCheck(Check::integratorName($db,7,3,$legacyConfig,'vizyona_dev')==='omnigo_dev'&&
    Check::integratorName($db,7,3,[...$legacyConfig,'environment'=>'sandbox'],'vizyona_dev')==='vizyona_dev',
    'Takma ad yalnızca canlı Fiesta bağlantısında kullanılmalı.');
verifyHbCheck(Check::identity($db,7,3,$legacyConfig)!==Check::identity($db,7,3,$currentConfig)&&
    $legacyQueue->hepsiburadaVerification(7)===[...$initial,'integrator'=>'omnigo_dev']&&
    $legacyQueue->hepsiburadaVerification(7)===$currentQueue->hepsiburadaVerification(7),'Takma ad bağlantı kanıtı oluşturmamalı.');
foreach(['omnigo_dev','vizyona_dev'] as $label){
    foreach([[],['approved'=>false],['connectionVersion'=>2],['stageVerified'=>false],['integrator'=>'unrelated_dev']] as $change){
        $decision=array_replace($grant,['integrator'=>$label],$change);
        foreach([7,8,9] as $store){
            $pref=MarketplacePublicationAccess::preferenceKey($store,'hepsiburada');
            $db->run('INSERT OR REPLACE INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,0)',
                [$pref,json_encode($decision,JSON_THROW_ON_ERROR)]);
            foreach(['vizyona_dev'=>$legacyQueue,'omnigo_dev'=>$currentQueue] as $agent=>$testQueue){
                $valid=$change===[]&&($store===7||$label===$agent);
                verifyHbCheck(($testQueue->connectionStatus($store,'hepsiburada')===null)===$valid,
                    'Ad eşlemesi mağaza, sürüm veya yetki sınırını değiştirdi.');
            }
            $db->run('DELETE FROM application_preferences WHERE preference_key=?',[$pref]);
        }
    }
}
foreach([['approved'=>false],['connectionVersion'=>2],['integrator'=>'other_dev'],['stageVerified'=>false]] as $change){
    $db->run('INSERT OR REPLACE INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,0)',
        [$preference,json_encode(array_replace($grant,$change),JSON_THROW_ON_ERROR)]);
    verifyHbCheck(Check::automatic($db,7,3,$config)===null&&$queue->connectionStatus(7,'hepsiburada')!==null,
        'Eski veya olumsuz tercih otomatik izinle aşılamaz.');
    denyHbCheck(static fn()=>Check::requireBinding($db,7,3,$config,$import));
}
$db->run('UPDATE application_preferences SET preference_value=? WHERE preference_key=?',[json_encode($grant,JSON_THROW_ON_ERROR),$preference]);
verifyHbCheck($queue->connectionStatus(7,'hepsiburada')===null,'Geçerli açık onay korunmalı.');
$db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(7,'hepsiburada_publication_access',?,?)",
    [json_encode(['approved'=>false],JSON_THROW_ON_ERROR),gmdate('c')]);
verifyHbCheck(Check::automatic($db,7,3,$config)===null&&$queue->connectionStatus(7,'hepsiburada')!==null,
    'Eski kayıt sistemindeki açık ret tercihlerden öncelikli olmalı.');
$db->run('DELETE FROM application_preferences WHERE preference_key=?',[$preference]);
$db->run("UPDATE records SET payload='invalid' WHERE company_id=7 AND kind='hepsiburada_publication_access'");
verifyHbCheck(Check::automatic($db,7,3,$config)===null&&$queue->connectionStatus(7,'hepsiburada')!==null,
    'Okunamayan açık karar otomatik izne dönüştürülmemeli.');
echo "Hepsiburada mağaza, kullanıcı, bağlantı ve gönderim kanıtı kontrolleri geçti.\n";

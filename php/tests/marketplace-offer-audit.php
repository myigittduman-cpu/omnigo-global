<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,MarketplaceOfferAudit as Audit,CompetitorOfferCache as Cache,MarketplaceCatalog};
function expectAudit(bool $ok): void { if (!$ok) throw new RuntimeException('Unexpected audit result'); }
$title='ABC1234 Çamaşır Makinesi 9 kg Beyaz';
$product=['title'=>$title,'barcode'=>'4006381333931'];
$offer=['active'=>true,'currency'=>'TRY','priceCents'=>500,'sellerId'=>'mine'];
$other=['sellerId'=>'other','priceCents'=>800]+$offer;
$entry=['title'=>$title,'gtin'=>$product['barcode'],'sku'=>'SKU','complete'=>true,'offers'=>[$offer,$other]];
$quote=Audit::quote($entry,$product,'mine');
expectAudit($quote['lowestCompetitorCents']===800 && $quote['autoPricingAllowed']===false);
foreach ([['complete'=>false],['offers'=>[$other]],['offers'=>[$offer,['sellerId'=>null]+$other]],
    ['offers'=>[$offer,['currency'=>'USD']+$other]],['offers'=>[$offer,['priceCents'=>0]+$other]],
    ['gtin'=>'5012345678900'],['title'=>'ABC2333 Çamaşır Makinesi 9 kg Beyaz']] as $bad) {
    expectAudit(Audit::quote($bad+$entry,$product,'mine')===null);
}
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->run('CREATE TABLE records(id INTEGER,company_id INTEGER,kind TEXT,version INTEGER)');
$db->run('CREATE TABLE application_preferences(preference_key TEXT,version INTEGER,updated INTEGER)');
$db->run('CREATE TABLE inventory_listings(company_id INTEGER,provider TEXT,product_key TEXT,listing_key TEXT,remote_id TEXT,source_quantity INTEGER,sku TEXT,evidence TEXT)');
$db->run('CREATE TABLE inventory_products(company_id INTEGER,product_key TEXT,title TEXT,barcode TEXT)');
$db->run('INSERT INTO inventory_products VALUES(1,?,?,?)',['k',$title,$product['barcode']]);
$dir=sys_get_temp_dir().'/market-check-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
$key=hash('sha256','listing');
try {
    $cache=new Cache($db,$dir);
    $audit=new Audit($db,$cache,$dir);
    foreach (Cache::FEED_CHANNELS as $i=>$p) {
        $label=MarketplaceCatalog::LABELS[$p];
        $db->run('INSERT INTO records VALUES(?,1,?,1)',[$i+1,'integration_'.$p]);
        $evidence=['sourceTitle'=>$title,'barcode'=>$product['barcode'],'identityVerified'=>true,'saleActive'=>true];
        $db->run('INSERT INTO inventory_listings VALUES(1,?,?,?,?,1,?,?)',[$label,'k',$key,'r','SKU',json_encode($evidence)]);
        $scope=['companyId'=>1,'provider'=>$p,'revision'=>$cache->revision(1,$p),'sellerId'=>'mine'];
        $data=$scope+['observedAt'=>time(),'products'=>[$key=>$entry]];
        foreach ([['companyId'=>2],['provider'=>'wrong'],['sellerId'=>'wrong'],['revision'=>'wrong'],['observedAt'=>time()-21601]] as $bad) {
            try { Audit::validate($scope,$bad+$data,1,$p,$scope['revision'],time()); throw new RuntimeException(); }
            catch (DomainException) {}
        }
        expectAudit($audit->scan(1,$p)['source']==='waiting');
        foreach (['binding.json'=>$scope,'json'=>$data] as $suffix=>$payload) {
            $file=$dir.'/1-'.$p.'.'.$suffix;
            file_put_contents($file,json_encode($payload,JSON_THROW_ON_ERROR));
            chmod($file,0600);
        }
        $result=$audit->scan(1,$p);
        expectAudit($result['priced']===1);
        $page=['ready'=>true,'provider'=>$label,'filter'=>'active','showPrices'=>true,'items'=>[['listingKey'=>$key,'quantity'=>1,'status'=>'active']]];
        $out=$cache->decorate(1,$page);
        expectAudit($out['competitorSource']==='ready' && $out['items'][0]['competitorCents']===800);
        expectAudit(!isset($cache->decorate(2,$page)['items'][0]['competitorCents']));
        expectAudit(!isset($cache->decorate(1,['showPrices'=>false]+$page)['items'][0]['competitorCents']));
    }
} finally {
    foreach (glob($dir.'/*') as $file) unlink($file);
    rmdir($dir);
}
echo "Marketplace audit passed\n";

<?php
declare(strict_types=1);

use Omnigo\{CompetitorOfferCache,CompetitorOfferSummary,Database};
require_once dirname(__DIR__).'/bootstrap.php';

$checks=0;
$check=static function(bool $ok,string $reason) use (&$checks):void {
    ++$checks;
    if (!$ok) throw new RuntimeException('Failed: '.$reason);
};
$db=new Database(['dsn'=>'sqlite::memory:']);
// No credential columns are available to this test.
$db->run('CREATE TABLE records(id INTEGER PRIMARY KEY, company_id INTEGER, kind TEXT, version INTEGER)');
$db->run('CREATE TABLE application_preferences(preference_key TEXT PRIMARY KEY,version INTEGER,updated INTEGER)');
$db->run("INSERT INTO records VALUES (1,7,'integration_trendyol',1),(2,8,'integration_trendyol',1),
    (3,7,'integration_amazontr',1),(4,7,'integration_teknosa',1),(5,7,'integration_hepsiburada',1)");
$dir=sys_get_temp_dir().'/omnigo-offer-'.bin2hex(random_bytes(12));
$cache=new CompetitorOfferCache($db,$dir);
$a=hash('sha256','item-a');
$b=hash('sha256','item-b');
$at=time()-60;
$summary=static fn(int $price):array=>CompetitorOfferSummary::summarize('trendyol',[
    'buyboxInfo'=>[['barcode'=>'SECRET-BARCODE','buyboxOrder'=>1,'buyboxPrice'=>1,'secondBuyboxPrice'=>$price]],
],'SECRET-BARCODE');
$offer=$summary(123);
$offer['offers'][0]['sellerName']='PRIVATE-SELLER';
$offer['request']='PRIVATE-HEADER';
$page=['provider'=>'Trendyol','ready'=>true,'filter'=>'active','showPrices'=>true,'items'=>[
    ['listingKey'=>$a,'status'=>'active','quantity'=>1,'priceCents'=>3000],
    ['listingKey'=>$b,'status'=>'active','quantity'=>2,'priceCents'=>4000],
]];
$price=static fn(array $p,int $index=0):?int=>$p['items'][$index]['competitorCents']??null;
try {
    $rev=$cache->revision(7,'trendyol');
    $check(is_string($rev)&&strlen($rev)===64,'valid imported revision');
    $check($cache->revision(7,'../trendyol')===null && $cache->revision(0,'trendyol')===null,'invalid scope');
    $check($cache->revision(7,'teknosa')===null,'no legacy Teknosa');
    $check($cache->revision(8,'trendyol')!==$rev,'separate store revisions');
    $check($cache->decorate(7,$page)===$page && !is_dir($dir),'no file created by read');
    $cache->save(7,'trendyol',$rev,[$a=>$offer],$at);
    $cache->save(7,'trendyol',$rev,[$b=>$summary(55)],$at);
    $out=$cache->decorate(7,$page);
    $check($price($out)===12300 && $price($out,1)===5500,'successive batches');
    $check($out['items'][0]['ownOfferRank']===1 && $out['items'][0]['buyboxWon']===true
        && !isset($out['items'][0]['competitorDeltaCents']) && !isset($out['items'][0]['buyboxChange']),'first rank without change');
    $check($out['items'][0]['competitorAt']===gmdate('c',$at) && $out['items'][0]['priceCents']===3000,'own price unchanged');
    $paths=glob($dir.'/*.json');
    $check(count($paths)===1 && !glob($dir.'/*.tmp'),'atomic snapshot');
    $path=$paths[0];
    $raw=file_get_contents($path);
    $check(!str_contains($raw,'PRIVATE') && !str_contains($raw,'SECRET') && !str_contains($raw,'rank'),'redacted');
    $check($cache->decorate(8,$page)===$page,'no cross-store access');
    $other=['provider'=>'Hepsiburada']+$page;
    $check($cache->decorate(7,$other)===$other,'no cross-provider access');
    foreach ([['ready'=>false],['filter'=>'unknown'],['showPrices'=>false],['showPrices'=>1],['provider'=>'../trendyol']] as $override) {
        $filtered=$cache->decorate(7,$override+$out);
        $check(!isset($filtered['items'][0]['competitorCents'])&&!isset($filtered['items'][0]['competitorAt']),'denied or stale view');
    }
    foreach ([['status'=>'unknown'],['quantity'=>0],['quantity'=>-1],['listingKey'=>'../../other']] as $override) {
        $filtered=$cache->decorate(7,['items'=>[$override+$out['items'][0]]]+$out);
        $check($price($filtered)===null,'invalid row');
    }
    $cache->save(7,'trendyol',$rev,[$a=>$summary(99)],$at-1);
    $cache->save(7,'trendyol',$rev,[$a=>$summary(99)],time()+3600);
    $check($price($cache->decorate(7,$page))===12300,'old and future saves ignored');
    foreach ([null, ['autoPricingAllowed'=>true]+$offer, ['lowestCompetitorCents'=>12000]+$offer,
        ['offers'=>[['priceCents'=>12300,'relationship'=>'uncertain']]]+$offer,
        ['lowestCompetitorCents'=>null]+$offer] as $bad) {
        $cache->save(7,'trendyol',$rev,[$a=>$bad],$at+1);
        $view=$cache->decorate(7,$page);
        $check($price($view)===null && $price($view,1)===5500,'invalid or unverified summary clears only its own key');
        $cache->save(7,'trendyol',$rev,[$a=>$offer],$at+1);
    }
    foreach (['{',str_repeat('x',524289),
        json_encode(['revision'=>$rev,'items'=>[$a=>[100,time()-21600]]]),
        json_encode(['revision'=>$rev,'items'=>[$a=>[100,time()+3600]]]),
        json_encode(['revision'=>$rev,'items'=>[$a=>['100',$at]]]),
        json_encode(['revision'=>$rev,'items'=>[$a=>[-1,$at]]])] as $bad) {
        file_put_contents($path,$bad);
        $check($cache->decorate(7,$page)===$page,'malformed/expired cache ignored');
    }
    file_put_contents($path,json_encode(['revision'=>$rev,'items'=>[$a=>[12300,$at]]],JSON_THROW_ON_ERROR));
    $row=$cache->decorate(7,$page)['items'][0];
    $check($row['competitorCents']===12300 && !isset($row['buyboxWon']) && !isset($row['ownOfferRank']),'legacy price row');
    $cache->save(7,'trendyol',$rev,[$a=>['ownRank'=>2]+$summary(119)],$at+1);
    $row=$cache->decorate(7,$page)['items'][0];
    $check($row['buyboxWon']===false && !isset($row['buyboxChange']) && $row['competitorDeltaCents']===-400,'known price but no previous rank');
    $cache->save(7,'trendyol',$rev,[$a=>$summary(119)],$at+2);
    $cache->save(7,'trendyol',$rev,[$a=>$summary(119)],$at+3);
    $row=$cache->decorate(7,$page)['items'][0];
    $check($row['buyboxChange']==='won' && $row['buyboxChangedAt']===gmdate('c',$at+2)
        && $row['competitorDeltaCents']===-400 && $row['competitorAt']===gmdate('c',$at+3),'independent event timestamps');
    $cache->save(7,'trendyol',$rev,[$a=>['ownRank'=>3]+$summary(120)],$at+4);
    $cache->save(7,'trendyol',$rev,[$a=>$summary(600)],$at+3);
    $row=$cache->decorate(7,$page)['items'][0];
    $check($row['buyboxChange']==='lost' && !$row['buyboxWon'] && $row['buyboxChangedAt']===gmdate('c',$at+4)
        && $row['competitorDeltaCents']===100 && $row['ownOfferRank']===3,'loss and price rise survive delayed writer');
    $hidden=$cache->decorate(7,['showPrices'=>false,'items'=>[$row]]+$page);
    $check($hidden['items'][0]===$page['items'][0],'never leak rank or delta on denied page');
    $unknown=['autoPricingAllowed'=>false,'offers'=>[],'lowestCompetitorCents'=>null];
    $cache->save(7,'trendyol',$rev,[$a=>['ownRank'=>3]+$unknown],$at+5);
    $row=$cache->decorate(7,$page)['items'][0];
    $check($row['buyboxChange']==='lost' && $row['competitorAt']===gmdate('c',$at+5)
        && !isset($row['competitorCents']) && !isset($row['competitorDeltaCents']),'known rank without competitor');
    $cache->save(7,'trendyol',$rev,[$a=>['ownRank'=>null,'ownBuyBoxWinner'=>true]+$summary(124)],$at+6);
    $row=$cache->decorate(7,$page)['items'][0];
    $check(!isset($row['buyboxWon']) && !isset($row['buyboxChange']) && !isset($row['competitorDeltaCents']),'unknown trend rank breaks chain');
    $cache->save(7,'trendyol',$rev,[$a=>$summary(124)],$at+7);
    $check(!isset($cache->decorate(7,$page)['items'][0]['buyboxChange']),'no comparison across ambiguous prior state');
    $cache->save(7,'trendyol',$rev,[$a=>['ownRank'=>2]+$summary(125)],$at+7);
    $row=$cache->decorate(7,$page)['items'][0];
    $check(!isset($row['competitorDeltaCents']) && !isset($row['buyboxChange']),'same-second conflict is not proof of change');
    $cache->save(7,'trendyol',$rev,[$a=>$unknown],$at+8);
    $check($cache->decorate(7,$page)===$page,'nothing is displayed when all signals become uncertain');
    foreach ([time()-21601,time()+60] as $invalidAt) {
        file_put_contents($path,json_encode(['revision'=>$rev,'items'=>[$a=>[12300,$at,2,false,$invalidAt,-400,$invalidAt]]]));
        $row=$cache->decorate(7,$page)['items'][0];
        $check($row['buyboxWon']===false && !isset($row['buyboxChange']) && !isset($row['competitorDeltaCents']),'expired or future events excluded');
    }
    file_put_contents($path,json_encode(['revision'=>$rev,'items'=>[$a=>[12000,time()-21601,2,false,null,null,null]]]));
    $cache->save(7,'trendyol',$rev,[$a=>$offer],$at);
    $row=$cache->decorate(7,$page)['items'][0];
    $check(!isset($row['buyboxChange']) && !isset($row['competitorDeltaCents']),'stale comparator discarded');
    file_put_contents($path,$raw);
    $db->run('UPDATE records SET version=2 WHERE id=1');
    $new=$cache->revision(7,'trendyol');
    $check($new!==$rev && $cache->decorate(7,$page)===$page,'old data after reconnect hidden');
    $cache->save(7,'trendyol',$new,[$a=>$summary(7)],$at);
    $cache->save(7,'trendyol',$rev,[$a=>$offer],$at+1);
    $check($price($cache->decorate(7,$page))===700,'late writer cannot restore stale connection');
    $db->run("INSERT INTO records VALUES (9,7,'integration_trendyol',3)");
    $check($cache->revision(7,'trendyol')===null && $cache->decorate(7,$page)===$page,'ambiguous record');
    $db->run('DELETE FROM records WHERE id IN (1,9)');
    $check($cache->decorate(7,$page)===$page,'removed connection');
    $db->run("INSERT INTO records VALUES (10,7,'integration_trendyol',2)");
    $check($cache->revision(7,'trendyol')!==$new,'replacement record with same version');
    $legacy=$cache->revision(7,'amazontr');
    $check(is_string($legacy),'direct legacy record');
    $db->run("INSERT INTO application_preferences VALUES ('direct_marketplace:7:amazontr',1,100)");
    $direct=$cache->revision(7,'amazontr');
    $check(is_string($direct)&&$direct!==$legacy,'direct preference takes precedence');
    $amazon=['provider'=>'Amazon Türkiye']+$page;
    $cache->save(7,'amazontr',$direct,[$a=>$offer],$at);
    $check($price($cache->decorate(7,$amazon))===12300,'direct offer');
    $check(!isset($cache->decorate(7,$amazon)['items'][0]['buyboxWon']),'Amazon does not infer winner from rank');
    $cache->save(7,'amazontr',$direct,[$a=>['ownBuyBoxWinner'=>false]+$unknown],$at+1);
    $row=$cache->decorate(7,$amazon)['items'][0];
    $check($row['buyboxWon']===false && !isset($row['buyboxChange']) && !isset($row['competitorCents']),'Amazon explicit false with no price');
    $cache->save(7,'amazontr',$direct,[$a=>['ownBuyBoxWinner'=>true]+$unknown],$at+2);
    $row=$cache->decorate(7,$amazon)['items'][0];
    $check($row['buyboxWon'] && $row['buyboxChange']==='won' && !isset($row['competitorDeltaCents']),'Amazon winner only');
    $cache->save(7,'amazontr',$direct,[$a=>['ownBuyBoxWinner'=>'false']+$unknown],$at+3);
    $check($cache->decorate(7,$amazon)===$amazon,'string is not boolean');
    $cache->save(7,'amazontr',$direct,[$a=>['ownBuyBoxWinner'=>true]+$offer],$at+4);
    $db->run('UPDATE application_preferences SET version=2');
    $check($cache->decorate(7,$amazon)===$amazon,'direct version changed');
    $current=$cache->revision(7,'amazontr');
    $batch=[];
    for ($i=0;$i<4100;++$i) $batch[hash('sha256','capacity-'.$i)]=$offer;
    $cache->save(7,'amazontr',$current,$batch,$at);
    $cache->save(7,'amazontr',$current,array_fill_keys(array_keys($batch),['ownBuyBoxWinner'=>false]+$summary(1000000000)),$at+1);
    $cache->save(7,'amazontr',$current,array_fill_keys(array_keys($batch),['ownBuyBoxWinner'=>true]+$summary(9999999)),$at+2);
    $cache->save(7,'amazontr',$current,[$a=>$offer],$at+3);
    $check($price($cache->decorate(7,$amazon))===12300,'most recent entry retained');
    foreach (glob($dir.'/*.json') as $file) {
        clearstatcache(true,$file);
        $check(filesize($file)<=524288 && count(json_decode(file_get_contents($file),true)['items'])<=4096,'bounded files');
    }
    $db->run('DROP TABLE application_preferences');
    $check($cache->decorate(7,$amazon)===$amazon,'database failure does not break inventory');
    echo "Competitor offer cache: $checks checks passed.\n";
} finally {
    foreach (glob($dir.'/*')?:[] as $file) unlink($file);
    if (is_dir($dir)) rmdir($dir);
}

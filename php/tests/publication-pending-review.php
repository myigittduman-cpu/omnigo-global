<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,DirectMarketplaceSyncAdapter,MarketplacePublicationQueue,PublicationPendingReview,MarketplacePublicationAccess};

function pendingCheck(bool $ok,string $message):void
{
    if(!$ok)throw new RuntimeException($message);
}
$db=new Database(['dsn'=>'sqlite::memory:']);
$schema=file_get_contents(__DIR__.'/schema.sqlite.sql');
if($schema===false)throw new RuntimeException('Fixture unavailable.');
$db->pdo->exec($schema);
$db->run("INSERT INTO companies VALUES(7,'FIESTA ANKASTRE'),(8,'OTHER')");
$db->run('CREATE TABLE inventory_catalog_jobs(company_id INT,provider TEXT,last_success TEXT,error TEXT)');
MarketplacePublicationQueue::install($db);
$now=time();
$p='ciceksepeti';
$key=DirectMarketplaceSyncAdapter::stateKey(7,$p,'stock');
$write=static function(string $key,array $data)use($db):void{
    $db->run("INSERT OR REPLACE INTO application_preferences VALUES(?,?,3,1)",[$key,json_encode($data,JSON_THROW_ON_ERROR)]);
};
$write('direct_marketplace:7:'.$p,[]);
$write(MarketplacePublicationAccess::preferenceKey(7,$p),['approved'=>true,'connectionVersion'=>3,'integrator'=>'omnigo_dev','stageVerified'=>true]);
$state=['connectionVersion'=>3,'lastCompletedAt'=>gmdate('c',$now-5),'catalogPassStartedAt'=>$now-60,'catalogFullCoverage'=>true,'catalogPending'=>[]];
$db->run("INSERT INTO inventory_catalog_jobs VALUES(7,?,?,NULL)",[$p,$state['lastCompletedAt']]);
for($i=0;$i<170;++$i){
    $pair=['sku'=>'S'.$i,'barcode'=>'CODE'.$i];
    $state['catalogPending'][]=$pair;
    if($i===161)$pair['sku']='different';
    if($i===162)$pair['barcode']='different';
    $db->run("INSERT INTO marketplace_publications VALUES(?,?,?,?,1,?,?,?,?,?,?)",
        [$i===163?8:7,$p,'CODE'.$i,hash('sha256','S'.$i),$i===164?2:3,json_encode($pair,JSON_THROW_ON_ERROR),
            $i===165?'queued':'waiting',$i===166?'':'receipt'.$i,$i===167?$now+70:$now-15,$i>=168?$now-5:$now-240]);
}
$review=new PublicationPendingReview($db);
$queue=new MarketplacePublicationQueue($db);
foreach([['catalogFullCoverage'=>false],['connectionVersion'=>4],['catalogPassStartedAt'=>$now-1805],
    ['catalogPending'=>[...$state['catalogPending'],$state['catalogPending'][0]]]] as $invalid){
    $write($key,$invalid+$state);
    pendingCheck($review->refresh(7,$now)===0,'Partial, stale, ambiguous or mismatched snapshot reused.');
}
$write($key,$state);
pendingCheck($review->refresh(8,$now)===0,'Company boundary failed.');
pendingCheck($review->refresh(7,$now)===161,'Unexpected number of deferred polls.');
pendingCheck($review->refresh(7,$now)===0,'Same snapshot must be idempotent.');
pendingCheck((int)$db->one('SELECT COUNT(*) n FROM marketplace_publications WHERE due=? AND state=?',[$now+1740,'waiting'])['n']===161,'Ineligible rows changed.');
pendingCheck((int)$db->one("SELECT COUNT(*) n FROM marketplace_publications WHERE state='waiting'")['n']===169,'A poll changed a publication status.');
pendingCheck(isset($queue->status(7,hash('sha256','S1'),$p)['message']),'Confirmed pending status missing.');
pendingCheck(!isset($queue->status(7,hash('sha256','S162'),$p)['message']),'Wrong identity shown as confirmed.');
pendingCheck(!$queue->reconcilePttavm(8,hash('sha256','S1'),time()+20),'Cross-company recheck permitted.');
foreach(['hepsiburada'=>['_hbConnection'=>'connection','_hbAcceptedReceipt'=>'job'],
    'pazarama'=>['_pzPendingReceipt'=>'job'],'n11'=>['_n11Review'=>['productId'=>'10','receipt'=>'job']]] as $provider=>$proof){
    pendingCheck(PublicationPendingReview::acknowledged($provider,$proof,'job'),'Valid acknowledgement ignored.');
    pendingCheck(!PublicationPendingReview::acknowledged($provider,$proof,'other'),'Unrelated acknowledgement accepted.');
    pendingCheck(!PublicationPendingReview::acknowledged($provider,$proof,''),'Empty acknowledgement accepted.');
}
pendingCheck(!PublicationPendingReview::acknowledged('hepsiburada',['_hbAcceptedReceipt'=>'job'],'job'),'Unbound receipt accepted.');
$pz=['product'=>['Code'=>'code','stockCode'=>'sku'],'barcode'=>'code'];
$pz['_pzPendingIdentity']=PublicationPendingReview::pazaramaReviewIdentity($pz,'');
pendingCheck(PublicationPendingReview::acknowledged('pazarama',$pz,''),'Missing provider receipt should use confirmed pending identity.');
$pz['product']['stockCode']='other';
pendingCheck(!PublicationPendingReview::acknowledged('pazarama',$pz,''),'Mismatched seller SKU accepted.');
$row=$db->one("SELECT * FROM marketplace_publications WHERE company_id=7 AND barcode='CODE1'");
$payload=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
pendingCheck($review->retryAt(7,$row,$payload,$now)===$now+1740,'Regular poll must reuse the same complete pass.');
pendingCheck($review->retryAt(8,$row,$payload,$now)===null,'Other store affected.');
pendingCheck($review->retryAt(7,['state'=>'queued']+$row,$payload,$now)===null,'Write was delayed.');
$db->run("UPDATE inventory_catalog_jobs SET error='retry' WHERE company_id=7");
$stockJob=Omnigo\DirectMarketplaceTransfers::jobs($p)['stock'];
$db->run("INSERT INTO jobs(company_id,provider,state,next_run,error) VALUES(7,?,'pending',?,'retry')",[$stockJob,$now+300]);
pendingCheck($review->retryAt(7,$row,$payload,$now)===$now+390,'Per-item poll must yield to catalogue retry.');
$db->run("UPDATE marketplace_publications SET due=? WHERE company_id=7 AND provider=? AND barcode='CODE1'",[$now-10,$p]);
$changed=$review->refresh(7,$now);
pendingCheck($changed>0&&$review->refresh(7,$now)===0,'Catalogue backoff must cover all due receipts once.');
pendingCheck((int)$db->one("SELECT due FROM marketplace_publications WHERE company_id=7 AND barcode='CODE1'")['due']===$now+390,'Incorrect shared retry.');
pendingCheck((int)$db->one("SELECT due FROM marketplace_publications WHERE company_id=7 AND barcode='CODE167'")['due']===$now+70,'Active lease was changed.');
pendingCheck((int)$db->one("SELECT due FROM marketplace_publications WHERE company_id=7 AND barcode='CODE165'")['due']===$now-15,'Queued write was changed.');
pendingCheck($review->retryAt(7,['connection_version'=>1]+$row,$payload,$now)===null,'Stale connection delayed.');
$db->run("UPDATE jobs SET state='running',error=NULL WHERE company_id=7");
pendingCheck($review->retryAt(7,$row,$payload,$now)===$now+90,'Active pass must have priority.');
$db->run("UPDATE jobs SET state='pending' WHERE company_id=7");
pendingCheck($review->retryAt(7,$row,$payload,$now)===null,'Healthy nonmatching pass blocked.');
echo "Publication review coverage, identity and repeat safety verified.\n";

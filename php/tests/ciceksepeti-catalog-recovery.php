<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{Database,DirectMarketplaceSyncAdapter,DirectMarketplaceTransfers,InventorySchema,MarketplaceStockJob};

$db=new Database(['dsn'=>'sqlite::memory:']);
$schema=file_get_contents(__DIR__.'/schema.sqlite.sql');
if($schema===false)throw new RuntimeException('SQLite schema could not be read.');
$db->pdo->exec($schema);
InventorySchema::install($db);
$now=1800000000;
$done=$now-900;
$start=$done-180;
$provider='ciceksepeti';
$stockJob=DirectMarketplaceTransfers::jobs($provider)['stock'];
$key=DirectMarketplaceSyncAdapter::stateKey(1,$provider,'stock');
$db->run("INSERT INTO companies VALUES(1,'Test A'),(2,'Test B')");
$db->run("INSERT INTO application_preferences(preference_key,preference_value,version,updated)
    VALUES('direct_marketplace:1:ciceksepeti','{}',3,?),(?,'{}',1,?)",[$start,$key,$now]);
$db->run("INSERT INTO inventory_catalog_jobs(company_id,provider,last_success,error) VALUES(1,?,?,'Previous read failed')",
    [$provider,gmdate('c',$done)]);
// Neither a different store's successful retry nor another job in this store can authorize recovery.
$db->run("INSERT INTO jobs(company_id,provider,state,next_run) VALUES(2,?,'pending',?),(1,?,'running',?)",
    [$stockJob,$now,DirectMarketplaceTransfers::jobs($provider)['orders'],$now]);
$checkpoint=[
    'connectionVersion'=>3,'catalogFullCoverage'=>true,'catalogPassStartedAt'=>$start,
    'lastCompletedAt'=>gmdate('c',$done),'catalogStartedAt'=>$now-20,'page'=>1,
];
$check=static function(string $scenario,bool $verified,array $changes=[],int $elapsed=0)
    use($db,$checkpoint,$key,$provider,$now,$start):void{
    $payload=json_encode(array_replace($checkpoint,$changes),JSON_THROW_ON_ERROR);
    $db->run('UPDATE application_preferences SET preference_value=? WHERE preference_key=?',[$payload,$key]);
    $read=MarketplaceStockJob::directCatalogRead($db,1,$provider,$now+$elapsed,true);
    $expected=$verified?'verified':'unverified';
    $cutoff=$verified?$start:null;
    if($read['state']!==$expected||$read['complete']!==$verified||$read['startedAt']!==$cutoff||$read['cutoffAt']!==$cutoff)
        throw new RuntimeException('Unexpected catalogue coverage: '.$scenario);
};
$check('no retry by this store and provider',false);
$db->run("INSERT INTO jobs(company_id,provider,state,next_run) VALUES(1,?,'pending',?)",[$stockJob,$now]);
$check('retry succeeded and next page is pending',true);
$check('earliest page expired',false,['catalogPassStartedAt'=>$now-1801]);
$check('previous read expired',false,[],901);
$check('connection changed',false,['connectionVersion'=>2]);
$check('previous pass incomplete',false,['catalogFullCoverage'=>false,'catalogLastVerifiedStart'=>$start]);
$check('retry has not begun',false,['catalogStartedAt'=>null]);
$check('retry not newer than completion',false,['catalogStartedAt'=>$done]);
$check('catalogue and checkpoint disagree',false,['lastCompletedAt'=>gmdate('c',$done+1)]);
$db->run("UPDATE jobs SET state='running' WHERE company_id=1 AND provider=?",[$stockJob]);
$check('retry is reading the next page',true);
$db->run("UPDATE jobs SET error='Failed again' WHERE company_id=1 AND provider=?",[$stockJob]);
$check('retry still failing',false);
$db->run("UPDATE jobs SET state='blocked',error=NULL WHERE company_id=1 AND provider=?",[$stockJob]);
$check('blocked retry',false);
$limit=\Omnigo\SyncQueue::FLOWER_CATALOG_RATE_LIMIT;
$db->run("UPDATE inventory_catalog_jobs SET error=? WHERE company_id=1 AND provider=?",[$limit,$provider]);
$db->run("UPDATE jobs SET state='pending',error=? WHERE company_id=1 AND provider=?",[$limit,$stockJob]);
$check('active products retain a fresh verified pass while rate limited',true,['catalogStartedAt'=>null]);
if(MarketplaceStockJob::directCatalogRead($db,1,$provider,$now)['state']==='verified')
    throw new RuntimeException('Rate-limited pass was incorrectly authorized for other uses');
$check('first page expired while rate limited',false,['catalogPassStartedAt'=>$now-1801]);
$check('partial pass while rate limited',false,['catalogFullCoverage'=>false]);
$check('switched account while rate limited',false,['connectionVersion'=>4]);
echo "Çiçeksepeti katalog kurtarma kontrolleri geçti.\n";

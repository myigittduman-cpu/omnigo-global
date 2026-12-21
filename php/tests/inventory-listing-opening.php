<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/support/MarketplaceStockPilotFixture.php';

use Omnigo\{BackupSchemaExtension,IntegrationVault,InventoryCatalog,InventoryCommonStockDispatch,MarketplaceListingTransfers,MarketplaceStockSchema,RecentOrderSchema};

function check(bool $ok,string $why):void
{
    if(!$ok)throw new RuntimeException($why);
}

$fixture=new MarketplaceStockPilotFixture();
$db=$fixture->db;
$db->run("UPDATE companies SET name='FIESTA ANKASTRE' WHERE id=2");
MarketplaceStockSchema::installAccess($db);
$db->run('INSERT INTO marketplace_model_access VALUES(2,1)');
MarketplaceListingTransfers::install($db);
RecentOrderSchema::install($db);
$key=tempnam(sys_get_temp_dir(),'opening-vault-');
try{
    file_put_contents($key,random_bytes(32));
    $vault=new IntegrationVault($db,$key);
    foreach(['hepsiburada','n11','trendyol'] as $provider)$vault->save(2,['enabled'=>true],$provider);
    $db->run("UPDATE records SET updated=? WHERE company_id=2 AND kind LIKE 'integration_%'",[gmdate('c',time()-200)]);
    $catalog=new InventoryCatalog($db);
    $dispatch=new InventoryCommonStockDispatch($db,$vault);
    $ingest=fn(string $provider,int $quantity,bool $active=true)=>$catalog->ingest(2,$provider,
        ['id'=>'new-'.$provider,'title'=>'Example','sku'=>'NEW-1','quantity'=>$quantity,'saleActive'=>$active,'offerPriceCents'=>12345]);
    $card=$ingest('Hepsiburada',3);
    check(!$dispatch->tick(),'The first listing has no source');
    check($card===$ingest('n11',1),'Both offers must share one card');
    $pending=fn()=>$db->one("SELECT * FROM inventory_change_events WHERE state='listing_stock'");
    check($pending()!==null,'An opening must be durable');
    check(BackupSchemaExtension::restoredRow('inventory_change_events',$pending())['state']==='cancelled','Restores must not replay openings');
    check($dispatch->tick(),'Opening must be picked up');
    $plans=fn()=>$db->all("SELECT * FROM marketplace_listing_transfers ORDER BY created");
    check(count($plans())===1&&!$pending(),'Only one transfer must be queued');
    $plan=json_decode($plans()[0]['payload'],true,64,JSON_THROW_ON_ERROR);
    check($plan['changes']===['n11'=>['quantity'=>3,'priceCents'=>null]]&&array_keys($plan['targets'])===['n11'],'Only n11 stock should change');
    $db->run('UPDATE marketplace_listing_transfers SET done=1');
    $ingest('n11',3);
    $ingest('n11',1);
    check(!$dispatch->tick(),'Ordinary quantity changes must not trigger an opening');
    $ingest('n11',0,false);
    $ingest('n11',8);
    $db->run("UPDATE inventory_catalog_jobs SET last_success=? WHERE provider='hepsiburada'",[gmdate('c',time()-7200)]);
    check($dispatch->tick()&&count($plans())===1&&$pending(),'Stale sources defer');
    $db->run("UPDATE inventory_catalog_jobs SET last_success=?",[gmdate('c')]);
    $db->run("UPDATE inventory_change_events SET created=? WHERE state='listing_stock'",[gmdate('c')]);
    $ingest('Hepsiburada',0);
    check($dispatch->tick()&&count($plans())===2,'Reopening should pick up fresh zero');
    check(json_decode($plans()[1]['payload'],true)['changes']['n11']['quantity']===0,'Do not skip zero');
    $db->run('UPDATE marketplace_listing_transfers SET done=1');
    $ingest('n11',2);
    $ingest('Trendyol',4);
    check($dispatch->tick()&&count($plans())===2,'Disagreeing peers must not be copied');
    echo "Opening stock checks passed.\n";
}finally{
    if(is_file($key))unlink($key);
}

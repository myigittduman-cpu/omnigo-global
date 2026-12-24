<?php
declare(strict_types=1);
use Omnigo\{CompetitorOfferCache,Database,InventorySchema,InventoryProgress,MarketplacePriceQueue,SmartPriceSource};
require dirname(__DIR__).'/bootstrap.php';

function expectSource(bool $condition,string $message):void{
    if(!$condition)throw new RuntimeException($message);
}
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
$db->run("INSERT INTO companies VALUES(2,'Fixture'),(3,'Other')");
$now=time();
$label='Hepsiburada';
$db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(2,'channels',?,?),(2,'integration_hepsiburada','{}',?)",
    [json_encode(['name'=>$label,'status'=>'active','selected'=>true]),gmdate('c',$now),gmdate('c',$now-400)]);
$db->run("INSERT INTO inventory_catalog_jobs(company_id,provider,last_success) VALUES(2,'hepsiburada',?)",[gmdate('c',$now)]);
InventoryProgress::recordVerifiedPass($db,2,'hepsiburada',$now-120,$now);
$key=static fn(int $id):string=>hash('sha256','sku-'.$id);
foreach(range(1,105) as $id){
    $evidence=['identityVerified'=>$id!==5,'saleActive'=>$id!==6,'offerPriceCents'=>10000,'campaignActive'=>$id===4,'sourceTitle'=>'Example'];
    $db->run('INSERT INTO inventory_listings(company_id,provider,listing_key,remote_id,product_key,sku,evidence,source_quantity,observed_at)
        VALUES(?,?,?,?,?,?,?,?,?)',[$id===7?3:2,$label,$key($id),'remote-'.$id,$key($id),'sku-'.$id,
            json_encode($evidence),$id===8?0:4,gmdate('c',$id===9?$now-7200:$now)]);
}
$dir=sys_get_temp_dir().'/smart-prices-'.bin2hex(random_bytes(10));
$cache=new CompetitorOfferCache($db,$dir);
$source=new SmartPriceSource($db,$cache);
try{
    $revision=$cache->revision(2,'hepsiburada');
    $cache->save(2,'hepsiburada',$revision,[$key(1)=>['autoPricingAllowed'=>false,'lowestCompetitorCents'=>9500,
        'offers'=>[['relationship'=>'competitor','identity'=>'identified','priceCents'=>9500]]]],$now-5);
    $db->run('PRAGMA query_only=ON');
    $rows=$source->rows(2,$label,array_map($key,[1,2,4,5,6,7,8,9,105]));
    expectSource(count($rows)===4&&isset($rows[$key(105)]),'Only current active listings, scoped to requested keys');
    $row=$rows[$key(1)];
    expectSource($row['priceCents']===10000&&$row['competitorCents']===9500&&$row['blocked']==='','Verified offer');
    expectSource($rows[$key(4)]['blocked']!==''&&$rows[$key(2)]['competitorCents']===null,'Campaign and missing competitor');
    expectSource(!$source->rows(3,$label,[$key(1)])&&!$source->rows(2,'n11',[$key(1)]),'Company and channel separation');
    expectSource(!$source->rows(2,$label,array_map($key,range(1,51)))&&!$source->rows(2,$label,['x']),'Batch limits');
    $db->run('PRAGMA query_only=OFF');
    (new MarketplacePriceQueue($db))->install();
    $db->run("INSERT INTO marketplace_price_jobs(company_id,request_id,listing_key,product_key,provider,sku,remote_id,price,actor_id,connection_version,state,due,created)
        VALUES(2,'sample',?,?,'hepsiburada','sku-1','remote-1',12000,1,1,'uncertain',0,?)",[$key(1),$key(1),$now]);
    $db->run("UPDATE records SET version=version+1 WHERE kind='integration_hepsiburada'");
    $db->run('PRAGMA query_only=ON');
    $row=$source->rows(2,$label,[$key(1)])[$key(1)];
    expectSource($row['blocked']!==''&&$row['competitorCents']===null,'Unverified price and stale connection blocked');
    echo "Smart price source checks passed.\n";
}finally{
    foreach(glob($dir.'/*')?:[] as $file)unlink($file);
    if(is_dir($dir))rmdir($dir);
}

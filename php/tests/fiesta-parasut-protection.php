<?php
declare(strict_types=1);
use Omnigo\{Database,FiestaParasutCards,InventoryCatalog,InventoryCommonStock,InventoryHistory,InventorySchema,InventoryStock,
    MarketplaceListingTransfers,MarketplaceStockGateway,MarketplaceStockPolicy,MarketplaceStockQueue,
    MarketplaceStockSchema,MarketplaceStockWorker};
require dirname(__DIR__).'/bootstrap.php';

function verifyProtection(bool $ok,string $reason):void
{
    if(!$ok)throw new RuntimeException($reason);
}
function rejectLegacy(Closure $action):void
{
    try{$action();}
    catch(DomainException $error){
        if(str_contains($error->getMessage(),'Paraşüt'))return;
        throw $error;
    }
    throw new RuntimeException('An independent stock writer was allowed.');
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->run('CREATE TABLE companies(id INTEGER PRIMARY KEY,name TEXT)');
$db->run("INSERT INTO companies VALUES(4,'FIESTA ANKASTRE'),(8,'TERZİOĞLU SHOP')");
verifyProtection(FiestaParasutCards::protectedStock($db,4),'Missing registry table must fail closed.');
verifyProtection(!FiestaParasutCards::protectedStock($db,8),'Another tenant was affected by a registry failure.');
$db->run('CREATE TABLE application_preferences(preference_key TEXT PRIMARY KEY,preference_value TEXT,version INTEGER,updated INTEGER)');
$db->run('CREATE TABLE company_profiles(company_id INTEGER PRIMARY KEY,payload TEXT)');
InventorySchema::install($db);
MarketplaceStockSchema::install($db);
MarketplaceStockSchema::installAccess($db);
MarketplaceListingTransfers::install($db);
$db->run('INSERT INTO marketplace_model_access(company_id,enabled) VALUES(4,1)');
verifyProtection(!FiestaParasutCards::trial(4),'Run this test in a sandbox without production files.');
verifyProtection(!FiestaParasutCards::protectedStock($db,4),'An empty store cannot be marked as migrated.');
foreach(['fiesta-parasut-archive:v1','fiesta-parasut-native:v1'] as $scope){
    $db->run('DELETE FROM application_preferences');
    $db->run('INSERT INTO application_preferences VALUES(?,?,1,0)',[hash('sha256',$scope),'damaged']);
    verifyProtection(FiestaParasutCards::protectedStock($db,4),'Missing files must not disable protection for '.$scope);
    verifyProtection(!FiestaParasutCards::protectedStock($db,8),'A marker crossed tenants.');
}
$common=new InventoryCommonStock($db);
verifyProtection(!$common->enabled(4)&&$common->enabled(8),'Marketplace stock source isolation failed.');
$code=hash('sha256','native-card');
$secondary=hash('sha256','marketplace-only');
$now=gmdate('c');
$db->run("INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,updated,quantity)
    VALUES (4,?,'ERP','ABC','','',?,7)",[$code,$now]);
$catalog=new InventoryCatalog($db);
$catalog->saveProduct(4,$code,'External','ABC','12345678',$now);
$catalog->saveProduct(4,$secondary,'Secondary','DEF','',$now);
verifyProtection((bool)$db->one('SELECT 1 FROM inventory_removed_products WHERE company_id=4 AND product_key=?',[$secondary]),
    'A marketplace-only product became a second visible stock card.');
$stock=new InventoryStock($db);
$admin=['id'=>9,'role'=>'admin'];
$request='stock-protection-01';
rejectLegacy(fn()=>$stock->change(4,$code,$request,1,'set',0,9,'Test'));
rejectLegacy(fn()=>$stock->write(4,['product_key'=>$code],$code,'set',-7,0,$code,9,'Test'));
$policy=new MarketplaceStockPolicy($db);
$queue=new MarketplaceStockQueue($db,$policy);
rejectLegacy(fn()=>$queue->submit(4,[],$admin));
rejectLegacy(fn()=>$queue->retry(4,$request,$admin));
$listing=new MarketplaceListingTransfers($db);
$input=['cardKey'=>$code,'requestId'=>$request,'confirmed'=>true];
rejectLegacy(fn()=>$listing->submit(4,$input+['quantity'=>0],$admin));
rejectLegacy(fn()=>$listing->submit(4,$input+['changes'=>[['provider'=>'Hepsiburada','quantity'=>5,'priceCents'=>100]]],$admin));
$prior=['lines'=>[['provider'=>'Hepsiburada','state'=>'failed','details'=>[['state'=>'failed','kind'=>'stock','sku'=>'ABC']]]]];
$cutoff=time()-120;
$registry=hash('sha256','fiesta-parasut-archive:v1');
$oldId='stock-protection-old';
$insertTransfer=static function(int $company,string $id,string $state,int $when)use($db,$code,$prior):void{
    $plan=$prior;
    $plan['lines'][0]['state']=$state;
    $plan['lines'][0]['details'][0]['state']=$state;
    $db->run('INSERT INTO marketplace_listing_transfers VALUES(?,?,?,9,0,NULL,?,?,0,?)',
        [$company,$id,$code,json_encode($plan,JSON_THROW_ON_ERROR),(int)($state!=='waiting'),$when*1000000]);
};
$insertTransfer(4,$oldId,'failed',$cutoff-1);
$insertTransfer(4,'older-successful-transfer','succeeded',$cutoff-2);
$insertTransfer(4,'older-pending-transfer','waiting',$cutoff-3);
$insertTransfer(4,$request,'failed',$cutoff+2);
$insertTransfer(4,'current-successful-transfer','succeeded',$cutoff+1);
$insertTransfer(8,'another-store-transfer','failed',$cutoff-1);
$retry=static fn(string $id)=>$listing->retry(4,['confirmed'=>true,'provider'=>'Hepsiburada','previousId'=>$id,'requestId'=>'stock-protection-02'],$admin);
$hidden=static function()use($listing,$code,$retry,$oldId):void{
    verifyProtection($listing->latest(4,$code,$oldId,[])['requestId']===null,'A known archived request ID leaked.');
    try{$retry($oldId);}catch(OutOfBoundsException){return;}
    throw new RuntimeException('An archived transfer could be retried.');
};
foreach([null,0,'bad-date'] as $date){
    if($date!==null)$db->run('INSERT OR REPLACE INTO application_preferences VALUES(?,?,1,?)',[$registry,'damaged',$date]);
    foreach(['completed','incomplete',null] as $group)
        verifyProtection(!$listing->status(4,null,0,$group)['items'],'Unverified migration exposed transfer lines.');
    verifyProtection($listing->latest(4,$code,null,[])['requestId']===null,'Latest transfer exposed despite missing migration date.');
    $hidden();
}
$db->run('UPDATE application_preferences SET updated=? WHERE preference_key=?',[$cutoff,$registry]);
$hidden();
verifyProtection($listing->latest(4,$code,null,[])['requestId']===$request,'Latest current transfer was lost.');
foreach(['completed'=>'current-successful-transfer','incomplete'=>$request] as $group=>$id){
    $visible=$listing->status(4,$code,0,$group);
    verifyProtection(array_column($visible['items'],'requestId')===[$id]&&$visible['pending']===0,'Archived transfer leaked into '.$group);
}
verifyProtection(count($listing->status(8,null,0)['items'])===1,'Transfer history changed for another store.');
rejectLegacy(fn()=>$retry($request));
verifyProtection(!$db->one('SELECT 1 FROM marketplace_stock_requests'),'A legacy write reached the outbox.');
$db->run("INSERT INTO marketplace_stock_requests(company_id,request_id,product_key,listing_key,sku,remote_id,quantity,source_quantity,connection_version,request_hash,state,actor_id,created,updated)
    VALUES(4,?,?,?,'ABC','ID',0,7,1,?,'queued',9,?,?)",[$request,$code,$code,$code,$now,$now]);
$gateway=new class implements MarketplaceStockGateway {
    public function read(array $configuration,string $sku,int $deadline):array{throw new RuntimeException('Unexpected read.');}
    public function submit(array $configuration,array $listing,int $quantity,int $deadline):string{throw new RuntimeException('Unexpected send.');}
    public function status(array $configuration,string $receipt,int $deadline):string{throw new RuntimeException('Unexpected poll.');}
};
$worker=new MarketplaceStockWorker($db,$policy,$gateway,static fn()=>throw new RuntimeException('Unexpected dispatch.'));
verifyProtection(!$worker->tick(time()+30),'Protected queue item was selected.');
verifyProtection((bool)$db->one("SELECT 1 FROM marketplace_stock_requests WHERE company_id=4 AND state='queued' AND lease_until=0"),
    'An old waiting job was changed.');
verifyProtection((bool)$db->one("SELECT 1 FROM inventory_products WHERE company_id=4 AND product_key=? AND title='ERP' AND barcode='' AND quantity=7",[$code]),
    'The ERP stock card was overwritten.');
verifyProtection(!$db->one('SELECT 1 FROM inventory_ledger'),'A legacy adjustment mutated the stock ledger.');
$db->run('CREATE TABLE users(id INTEGER PRIMARY KEY,name TEXT)');
$addHistory=static function(string $id,string $kind,string $card,int $when)use($db):void{
    $db->run('INSERT INTO inventory_ledger(company_id,event_key,product_key,kind,delta,quantity_after,request_hash,actor_id,note,created) VALUES(4,?,?,?,1,7,?,9,?,?)',
        [hash('sha256',$id),$card,$kind,$card,$id,gmdate('c',$when)]);
};
$addHistory('before','initialize',$code,$cutoff-1);
$addHistory('hidden-card','set',$secondary,$cutoff+2);
$addHistory('native','parasut_snapshot',$code,$cutoff-2);
$addHistory('after','website_return',$code,$cutoff+1);
$history=new InventoryHistory($db);
$rows=$history->listing(4,page:0);
verifyProtection(array_column($rows['items'],'note')===['after','native'],'Stock history did not retain only current visible cards.');
$db->run('DELETE FROM application_preferences WHERE preference_key=?',[$registry]);
verifyProtection(array_column($history->listing(4,marketplace:true)['items'],'note')===['native'],'Unverified migration exposed old stock history.');
verifyProtection((int)$db->one('SELECT COUNT(*) n FROM inventory_ledger')['n']===4,'History was physically removed.');
echo "Fiesta Paraşüt stock protection OK\n";

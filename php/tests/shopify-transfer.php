<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,DirectMarketplaceConnections,DirectMarketplaceReadClient,DirectMarketplaceStore,DirectMarketplaceSyncAdapter,HttpError,InventoryCatalog,InventorySchema,InventorySource,MarketplaceStockJob,RecentOrderSchema};
function check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
foreach(['matched','different','unknown','ambiguous','unverified','no_scope'] as $case){
    $reader=new \Omnigo\ShopifyRead('',static function(string $query,array $variables)use($case){
        check(!str_contains($query,'mutation'),'No Shopify writes during inventory verification');
        $id='gid://shopify/ProductVariant/123';
        if(isset($variables['ids'])){
            check($case!=='no_scope'&&$variables['ids']===[$id],'Scoped inventory IDs');
            if($case==='unverified')throw new \Omnigo\SyncFailure(403);
            $loc=['id'=>'gid://shopify/Location/55','isActive'=>true,'fulfillsOnlineOrders'=>true];
            $level=['location'=>$loc,'quantities'=>[['name'=>'available','quantity'=>$case==='different'?2:0]]];
            $levels=['pageInfo'=>['hasNextPage'=>false],'nodes'=>$case==='unknown'?[]:[$level]];
            return ['locations'=>['nodes'=>$case==='ambiguous'?[$loc,$loc]:[$loc],'pageInfo'=>['hasNextPage'=>false]],
                'nodes'=>[['id'=>$id,'inventoryQuantity'=>0,'inventoryItem'=>['tracked'=>true,'inventoryLevels'=>$levels]]]];
        }
        return ['currentAppInstallation'=>['accessScopes'=>$case==='no_scope'?[]:[['handle'=>'read_inventory']]],
            'shop'=>['currencyCode'=>'TRY'],'productVariants'=>['pageInfo'=>['hasNextPage'=>false,'endCursor'=>null],
            'nodes'=>[['id'=>$id,'displayName'=>'Test','inventoryQuantity'=>0,'inventoryItem'=>['tracked'=>true]]]]];
    });
    $result=$reader->scanProducts([]);
    $audit=$result['locationCheck'];
    check($result['catalogCount']===1&&!isset($audit['key'])&&!isset($result['locationDraft']),'No location identity retained');
    check(($audit[$case]??null)===1||$audit['status']===$case,'Location check '.$case);
}
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
RecentOrderSchema::install($db);
$db->run("INSERT INTO companies VALUES(4,'FIESTA ANKASTRE'),(1,'Vizyona'),(5,'Other')");
$db->run("INSERT INTO users VALUES(1,'admin@example.test','Test','-', 'admin',NULL)");
$db->run('INSERT INTO inventory_tracking(company_id,started_at) VALUES(4,?)',[gmdate('c')]);
$key=tempnam(sys_get_temp_dir(),'shop-test');
file_put_contents($key,random_bytes(32));
try{
    $store=new DirectMarketplaceStore($db,$key);
    $probe=new DirectMarketplaceReadClient(static function($url,$headers,$deadline,$body){
        if(str_ends_with($url,'/access_token'))return ['access_token'=>'test'];
        check(str_contains(json_decode($body,true,flags:JSON_THROW_ON_ERROR)['query'],'orders(first:1)'),'Credentials verify order access only');
        return ['data'=>['orders'=>['nodes'=>[]]]];
    });
    $connections=new DirectMarketplaceConnections($db,$store,$probe);
    check(!in_array('shopify',array_column($connections->listing(1),'provider'),true),'Vizyona visibility');
    try{$connections->status(1,'shopify');throw new RuntimeException('Vizyona route');}catch(HttpError $e){check($e->getCode()===404,'Store scope');}
    $actor=['id'=>1,'role'=>'admin'];
    $connections->saveStore(4,'shopify',['action'=>'add','storeName'=>'Fixture','version'=>0],$actor);
    $fields=['shopDomain'=>'fixture.myshopify.com','clientId'=>'test','clientSecret'=>'fixture-secret'];
    $setup=$connections->saveAndSchedule(4,'shopify',$fields+['version'=>1],$actor);
    $client=['role'=>'client','company_id'=>4];
    $access=['pages'=>['orders'=>'shown'],'grants'=>['orders'=>['view'=>true]]];
    check(\Omnigo\ShopifyPageScope::visible($db,4,$client,$access,$connections),'Client with a visible Shopify section');
    check(!\Omnigo\ShopifyPageScope::visible($db,4,$client,[],$connections),'Client without a Shopify section');
    check(!\Omnigo\ShopifyPageScope::visible($db,5,$client,$access,$connections),'Shopify navigation cannot cross stores');
    check($setup['transfer']['stock']['state']==='unused','Shopify shows order-only transfer scope');
    $health=new \Omnigo\DirectMarketplaceHealth($db,$store);
    $card=static fn()=>array_column($health->cards(4,'Fixture'),null,'provider')['shopify'];
    $row=$card();
    check($row['services']['catalog']['status']==='waiting'&&$row['transfers']['catalog']['status']==='unused','Read scheduled, no automatic stock transfer');
    check($row['services']['questions']['status']==='seller_panel'&&!$row['updatesEnabled'],'Shopify Inbox is external');
    $db->run('INSERT INTO company_profiles(company_id,payload,version) VALUES(4,?,1)',[json_encode(['setupOptions'=>['live'=>['orders']]])]);
    check($card()['services']['catalog']['status']==='unused','No on-demand access outside File Center scope');
    $calls=0;$duplicate=false;$changeVersion=false;
    $scan=new DirectMarketplaceSyncAdapter($db,$store,'shopify','workspaceCatalog',new DirectMarketplaceReadClient(
        static function($url,$headers,$deadline,$body)use(&$calls,&$duplicate,&$changeVersion,$db){
            ++$calls;
            if(str_ends_with($url,'/access_token'))return ['access_token'=>'fixture-token'];
            $req=json_decode($body,true,flags:JSON_THROW_ON_ERROR);
            check(str_contains($req['query'],'productVariants(')&&!str_contains($req['query'],'mutation')
                &&!str_contains($req['query'],'locationId'),'Read-only catalogue');
            $first=$req['variables']['after']===null;
            $id=$first||$duplicate?'1':'2';
            if($changeVersion)$db->run("UPDATE application_preferences SET version=version+1 WHERE preference_key='direct_marketplace:4:shopify'");
            return ['data'=>['shop'=>['currencyCode'=>'TRY'],'productVariants'=>[
                'nodes'=>[['id'=>'gid://shopify/ProductVariant/'.$id,'displayName'=>'PrivateName','sku'=>'SecretSku',
                    'inventoryItem'=>['tracked'=>true],'inventoryQuantity'=>0]],
                'pageInfo'=>['hasNextPage'=>$first,'endCursor'=>$first?'page2':null],
            ]]];
        }
    ));
    $step=static fn()=>$scan->syncReadOnly(4,time()+20);
    $step();
    check($calls===0,'File Center must be enabled before requesting access');
    $db->run('DELETE FROM company_profiles WHERE company_id=4');
    $step();
    $partial=$card()['services']['catalog'];
    check($partial['status']==='running'&&$partial['lastSuccessAt']===null&&$scan->nextDelay()===60,'Partial reads wait for next page');
    $duplicate=true;
    try{$step();throw new RuntimeException('Duplicate variant accepted');}
    catch(\Omnigo\SyncFailure $error){check($error->httpStatus===502,'Duplicate recovery');}
    check($card()['services']['catalog']['lastSuccessAt']===null,'No completion from a duplicate');
    $duplicate=false;
    $step();$step();
    $complete=$card()['services']['catalog'];
    check($complete['status']==='ready'&&$complete['count']===2&&$scan->nextDelay()===900,'Full catalogue confirmed');
    $snapshot=static fn()=>$db->one("SELECT preference_value FROM application_preferences WHERE preference_key='direct_sync:4:shopify:workspaceCatalog'")['preference_value'];
    $completedSnapshot=$snapshot();
    check(!preg_match('/PrivateName|SecretSku|ProductVariant|page2|catalogDraftKeys/',$completedSnapshot),'No product data persisted');
    $setSnapshot=static fn(string $value)=>$db->run("UPDATE application_preferences SET preference_value=? WHERE preference_key='direct_sync:4:shopify:workspaceCatalog'",[$value]);
    $stale=json_decode($completedSnapshot,true,flags:JSON_THROW_ON_ERROR);
    $stale['lastCompletedAt']=gmdate('c',time()-3600);
    $setSnapshot(json_encode($stale,JSON_THROW_ON_ERROR));
    check($card()['services']['catalog']['status']==='stale','Old evidence is not green');
    $setSnapshot($completedSnapshot);
    $changeVersion=true;
    try{$step();throw new RuntimeException('Stale version accepted');}
    catch(\Omnigo\SyncFailure $error){check($error->httpStatus===409,'Revision guard');}
    check($snapshot()===$completedSnapshot&&$card()['services']['catalog']['lastSuccessAt']===null,'Stale proof discarded');
    $db->run("UPDATE application_preferences SET version=version-1 WHERE preference_key='direct_marketplace:4:shopify'");
    check(in_array('shopify',array_column($connections->listing(5),'provider'),true),'Customer opt-in');
    $connections->saveStore(5,'shopify',['action'=>'add','storeName'=>'Other','version'=>0],$actor);
    try{$connections->saveAndSchedule(5,'shopify',$fields+['version'=>1],$actor);throw new RuntimeException('Shared store');}
    catch(HttpError $e){check($e->getCode()===409,'Shop already linked');}
    $catalog=new InventoryCatalog($db);
    $card=$catalog->ingest(4,'n11',['id'=>'source','title'=>'Existing','sku'=>'AAA','barcode'=>'4006381333931','quantity'=>4]);
    $end=['hasNextPage'=>false,'endCursor'=>null];
    $transport=static function($url,$headers,$deadline,$body)use($end){
        if(str_ends_with($url,'/access_token'))return ['access_token'=>'fixture-token'];
        $request=json_decode($body,true,flags:JSON_THROW_ON_ERROR);
        if(str_contains($request['query'],'orders(first:10')){
            check(str_contains($request['query'],'sortKey:UPDATED_AT')&&str_contains($request['variables']['filter'],'updated_at:'),'Normal reads still use modification dates');
        }
        check(!str_contains($request['query'],'productVariants'),'No request for the shared product catalogue');
        $line=['id'=>'line-1','title'=>'Fixture','sku'=>'AAA','quantity'=>2];
        if(str_contains($request['query'],'order(id:'))return ['data'=>['order'=>['lineItems'=>['pageInfo'=>$end,'nodes'=>[[...$line,'id'=>'line-2']]]]]];
        return ['data'=>['orders'=>['pageInfo'=>$end,'nodes'=>[['id'=>'gid://shopify/Order/1','name'=>'#1001','createdAt'=>'2026-01-01T00:00:00Z',
            'cancelledAt'=>null,'displayFulfillmentStatus'=>'UNFULFILLED','currentTotalPriceSet'=>['shopMoney'=>['amount'=>'51.62','currencyCode'=>'TRY']],
            'lineItems'=>['pageInfo'=>['hasNextPage'=>true,'endCursor'=>'abc'],'nodes'=>[$line]]]]]]];
    };
    foreach(['orders','stock','orders','stock'] as $type){
        (new DirectMarketplaceSyncAdapter($db,$store,'shopify',$type,new DirectMarketplaceReadClient($transport)))->syncReadOnly(4,time()+30);
    }
    $orders=$db->all("SELECT payload FROM recent_orders WHERE provider='shopify'");
    check(json_decode($orders[0]['payload'],true)['orderNumbers']===['#1001'],'Order display number');
    check(count($orders)===1 && count(json_decode($orders[0]['payload'],true)['products'])===2,'Order pagination/replay');
    $sample=['id'=>'sale','createdAt'=>gmdate('c',time()-3600),'cancelledAt'=>null,'displayFulfillmentStatus'=>'FULFILLED','lineItems'=>['nodes'=>[]],
        'totalReceivedSet'=>['shopMoney'=>['amount'=>'1750.00','currencyCode'=>'TRY']],
        'totalRefundedSet'=>['shopMoney'=>['amount'=>'100.00','currencyCode'=>'TRY']]];
    $source=[];
    foreach(['paid'=>false,'sandbox'=>true,'unknown'=>null,'cancelled'=>false] as $id=>$test){
        $input=array_replace($sample,['id'=>$id,'test'=>$test,'cancelledAt'=>$id==='cancelled'?gmdate('c'):null]);
        $input['lineItems']['pageInfo']=$end;
        $source[]=$input;
        $mapped=\Omnigo\DirectMarketplacePages::orders('shopify',['nodes'=>[$input],'pageInfo'=>$end],0)['items'][0];
        $db->run("INSERT INTO recent_orders(company_id,provider,external_id,payload,updated) VALUES(4,'shopify',?,?,?)",[$id,json_encode($mapped,JSON_THROW_ON_ERROR),gmdate('c')]);
    }
    $sales=iterator_to_array(\Omnigo\ShopifySales::rows($db,4,'2000-01-01','2100-01-01'));
    $sales=array_column(array_map(fn($row)=>json_decode($row['payload'],true),$sales),null,'externalId');
    check(count($sales)===2 && $sales['paid']['grossCents']===175000 && $sales['paid']['returnCents']===10000,'Real receipts and refunds');
    check($sales['cancelled']['cancelCents']===175000 && $sales['cancelled']['returnCents']===0,'Cancelled receipt deducted once');
    $auditClient=new DirectMarketplaceReadClient(static function($url,$headers,$deadline,$body)use(&$source,$end){
        if(str_ends_with($url,'/access_token'))return ['access_token'=>'fixture-token'];
        $request=json_decode($body,true,flags:JSON_THROW_ON_ERROR);
        check(str_contains($request['query'],'sortKey:CREATED_AT')&&substr_count($request['variables']['filter'],'created_at:')===2,'Creation range for independent comparison');
        return ['data'=>['orders'=>['pageInfo'=>$end,'nodes'=>$source]]];
    });
    $reader=new DirectMarketplaceSyncAdapter($db,$store,'shopify','reconciliation',$auditClient);
    $transfer=new \Omnigo\DirectMarketplaceTransfers($db,$store);
    check($transfer->status(4,'shopify')['reconciliation']['state']==='pending','Shopify comparison scheduled');
    $reader->syncReadOnly(4,time()+30);
    $result=$transfer->status(4,'shopify')['reconciliation']['comparison'];
    check($result['matchedCount']===4&&$result['total']===0,'Matching Shopify records');
    $source[0]['totalRefundedSet']['shopMoney']['amount']='100.01';
    $reader->syncReadOnly(4,time()+30);
    $result=$transfer->status(4,'shopify')['reconciliation']['comparison'];
    check($result['counts']['amount']===1&&$result['matchedCount']===3,'One-cent refund difference detected');
    $dashboard=(new \Omnigo\MarketplaceSalesSummary($db))->dashboard(4,[['name'=>'Shopify']],gmdate('Y-m'),new DateTimeImmutable('+1 hour'));
    $month=$dashboard['channels'][0]['periods']['month'];
    check($month['orders']===2 && $month['salesTurnoverCents']===175000 && $month['amountCents']===165000,'Paid sale counted once; test and cancelled receipts excluded from sales');
    check($db->all("SELECT * FROM inventory_listings WHERE provider='Shopify'")===[],'No link even when SKU and GTIN match');
    check($db->all("SELECT 1 FROM jobs WHERE company_id=4 AND provider='Shopify Stok'")===[],'No Shopify inventory job scheduled');
    check(!\Omnigo\CustomerSetupSelection::jobEnabled($db,4,'Shopify Stok'),'Legacy Shopify inventory jobs cannot run');
    check(!MarketplaceStockJob::writeScope($db,4,'shopify')&&MarketplaceStockJob::connectionVersion($db,4,'shopify')===null,'Legacy send attempts are disabled');
    check(MarketplaceStockJob::origin('pilot:shopify:historical-request')==='shopify','Historical requests still have a display label');
    check((new InventorySource($db))->batch(4,0)===[],'Shopify orders never enter the shared stock ledger');
    check($db->all('SELECT product_key FROM inventory_products')===[['product_key'=>$card]],'Existing stock card is preserved');
    $db->run("INSERT INTO inventory_listings(company_id,provider,listing_key,remote_id,product_key,sku,evidence,source_quantity,observed_at)
        VALUES(4,'Shopify','legacy','variant',?,'AAA','{}',3,?)",[$card,gmdate('c')]);
    $snapshots=(new \Omnigo\InventorySourceStock($db))->forKeys(4,[$card]);
    check(array_column($snapshots[$card],'provider')===['n11'],'A stored Shopify variant cannot contribute stock to an existing card');
    echo "Shopify: order access, replay, accounting and shared stock isolation OK.\n";
}finally{unlink($key);}

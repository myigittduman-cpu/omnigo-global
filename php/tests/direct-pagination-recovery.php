<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{Database,DeliverySchema,DirectMarketplaceConnections,DirectMarketplacePages,DirectMarketplaceReadClient,DirectMarketplaceStore,
    DirectMarketplaceSyncAdapter,DirectMarketplaceTransfers,InventorySchema,RecentOrderSchema,SyncFailure,SyncQueue};

function check(bool $ok,string $message):void
{
    if(!$ok)throw new RuntimeException($message);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
RecentOrderSchema::install($db);
DeliverySchema::install($db);
InventorySchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'FIESTA ANKASTRE'),(2,'Other')");
$db->run("INSERT INTO users VALUES(1,'admin@example.test','Test','-', 'admin',NULL)");
$db->run('INSERT INTO inventory_tracking(company_id,started_at) VALUES(1,?)',[gmdate('c')]);
$key=tempnam(sys_get_temp_dir(),'page-retry-');
try{
    file_put_contents($key,random_bytes(32));
    $store=new DirectMarketplaceStore($db,$key);
    $settings=new DirectMarketplaceConnections($db,$store);
    $transfer=new DirectMarketplaceTransfers($db,$store);
    $actor=['id'=>1,'role'=>'admin'];
    foreach([
        'amazontr'=>['clientId'=>'example-client','clientSecret'=>'example-secret','refreshToken'=>'example-refresh','sellerId'=>'ASELLER001'],
        'ciceksepeti'=>['sellerId'=>'231','apiKey'=>'example-flowers','environment'=>'production'],
        'mediamarkt'=>['apiHost'=>'https://mediamarktsaturn.mirakl.net','shopId'=>'42','apiKey'=>'example-media'],
        'teknosa'=>['shopId'=>'123','apiKey'=>'example-teknosa'],
    ] as $provider=>$config){
        $settings->saveStore(1,$provider,['action'=>'add','storeName'=>'Fixture','version'=>0],$actor);
        $settings->saveAndSchedule(1,$provider,$config+['version'=>1],$actor);
    }
    $read=static function(string $type,string $provider='amazontr')use($db):array{
        $row=$db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',[
            DirectMarketplaceSyncAdapter::stateKey(1,$provider,$type)]);
        return json_decode($row['preference_value']??'{}',true,64,JSON_THROW_ON_ERROR);
    };
    $requests=[];
    $run=static function(string $type,array|int $response,string $provider='amazontr')use($db,$store,$transfer,&$requests):array{
        $reader=new DirectMarketplaceReadClient(static function(string $url)use($response,&$requests):array{
            if(parse_url($url,PHP_URL_PATH)==='/auth/o2/token')return ['access_token'=>'test-token'];
            parse_str(parse_url($url,PHP_URL_QUERY)??'',$query);
            $requests[]=$query;
            if(is_int($response))throw new SyncFailure($response);
            return $response;
        });
        $job=DirectMarketplaceTransfers::allJobs($provider)[$type];
        $db->run('UPDATE jobs SET next_run=0 WHERE company_id=1 AND provider=?',[$job]);
        $queue=new SyncQueue($db,[$job=>new DirectMarketplaceSyncAdapter($db,$store,$provider,$type,$reader)]);
        check($queue->runOne(null,[$job],time()+30,company:1),'Job was not claimed.');
        return $transfer->status(1,$provider)[$type];
    };
    $order=['orderId'=>'A-1','createdTime'=>gmdate('c',time()-3600),'salesChannel'=>['marketplaceId'=>'A33AVAJ2PDY3EV'],
        'fulfillment'=>['fulfillmentStatus'=>'UNSHIPPED'],'proceeds'=>['grandTotal'=>['amount'=>'14.99','currencyCode'=>'TRY']],
        'orderItems'=>[['orderItemId'=>'A-line','product'=>['sellerSku'=>'A-SKU','title'=>'Item'],'quantityOrdered'=>1]]];
    $run('orders',['orders'=>[$order],'pagination'=>['nextToken'=>'expired']]);
    $first=$read('orders');
    check($first['page']===1&&$first['cursor']==='expired','Order checkpoint not committed.');
    foreach([429,503,403] as $status){
        $run('orders',$status);
        check($read('orders')===$first,'A temporary failure or permission denial lost the checkpoint.');
    }
    $retry=$run('orders',400);
    $reset=$read('orders');
    check($retry['state']==='pending'&&$retry['partial']&&$retry['error']!==null&&$retry['lastSuccessAt']===null
        &&$reset['page']===0&&!isset($reset['cursor'])&&!isset($reset['lastThrough']),'Expired order token did not trigger retry.');
    $run('orders',['orders'=>[$order],'pagination'=>['nextToken'=>'fresh']]);
    $query=end($requests);
    check(!isset($query['paginationToken'])&&$query['lastUpdatedAfter']===$requests[0]['lastUpdatedAfter']
        &&$query['lastUpdatedBefore']===$requests[0]['lastUpdatedBefore'],'The order window changed during replay.');
    $done=$run('orders',['orders'=>[]]);
    check(!$done['partial']&&$done['error']===null&&$read('orders')['lastThrough']===$first['through']
        &&end($requests)['paginationToken']==='fresh','The replay did not finish on the new cursor.');
    check(count($db->all('SELECT id FROM recent_orders'))===1,'Replayed order duplicated.');

    $offer=static fn(string $sku):array=>['sku'=>$sku,'summaries'=>[['marketplaceId'=>'A33AVAJ2PDY3EV',
        'itemName'=>'Item '.$sku,'status'=>['BUYABLE']]],'fulfillmentAvailability'=>[['fulfillmentChannelCode'=>'DEFAULT','quantity'=>4]]];
    $a=$offer('A-SKU');$b=$offer('B-SKU');
    $short=['numberOfResults'=>2,'items'=>[$a]];
    $incomplete=$run('stock',$short);
    check($incomplete['partial']&&$incomplete['lastSuccessAt']===null&&str_contains($incomplete['error'],'Katalog')
        &&!$read('stock')['catalogFullCoverage'],'A truncated catalogue was reported as complete.');
    $firstPage=$short+['pagination'=>['nextToken'=>'old']];
    $run('stock',$firstPage);
    $run('stock',410);
    check(end($requests)['pageToken']==='old'&&$read('stock')['page']===0&&!isset($read('stock')['cursor'])
        &&!isset($read('stock')['catalogDraftKeys']),'Expired catalogue token retained.');
    $run('stock',$firstPage);
    check(!isset(end($requests)['pageToken']),'The invalid catalogue cursor was reused.');
    $done=$run('stock',['numberOfResults'=>2,'items'=>[$b]]);
    check(!$done['partial']&&$done['error']===null&&$read('stock')['catalogFullCoverage']
        &&!isset($read('stock')['catalogDraftKeys']),'A replay of the complete feed did not recover.');
    $previous=$read('stock')['lastCompletedAt'];
    $listings=$db->all("SELECT remote_id FROM inventory_listings WHERE company_id=1 AND provider='Amazon Türkiye' ORDER BY remote_id");
    check(count($listings)===2,'Replay duplicated or lost offers.');
    foreach([$short,['numberOfResults'=>3,'items'=>[$b]],['numberOfResults'=>2,'items'=>[$b],'pagination'=>['nextToken'=>'old']],
        ['items'=>[]],['numberOfResults'=>0,'items'=>[$a]]] as $invalid){
        $run('stock',$firstPage);
        $bad=$run('stock',$invalid);
        $catalogJob=$db->one("SELECT last_success,error FROM inventory_catalog_jobs WHERE company_id=1 AND provider='amazontr'");
        check($bad['partial']&&$bad['error']!==null&&$bad['lastSuccessAt']===$previous
            &&$catalogJob['last_success']===$previous&&$catalogJob['error']!==null&&!$read('stock')['catalogFullCoverage'],
            'Duplicate, missing or inconsistent pages advanced the success checkpoint.');
        check($db->all("SELECT remote_id FROM inventory_listings WHERE company_id=1 AND provider='Amazon Türkiye' ORDER BY remote_id")===$listings,
            'Incomplete replay removed offers.');
    }
    $done=$run('stock',['numberOfResults'=>2,'items'=>[$a,$b]]);
    check(!$done['partial']&&$done['error']===null&&$read('stock')['catalogFullCoverage'],'Complete retry stayed partial.');
    $state=$read('stock')+['page'=>49,'cursor'=>'last','catalogStartedAt'=>time(),'catalogExpectedOffers'=>1001];
    for($i=0;$i<980;$i++)$state['catalogDraftKeys'][hash('sha256',json_encode('SKU-'.$i,JSON_THROW_ON_ERROR))]=true;
    $db->run('UPDATE application_preferences SET preference_value=? WHERE preference_key=?',[
        json_encode($state,JSON_THROW_ON_ERROR),DirectMarketplaceSyncAdapter::stateKey(1,'amazontr','stock')]);
    $count=count($requests);
    $now=time();
    $last=array_map(static fn(int $i):array=>$offer('SKU-'.$i),range(980,999));
    $limited=$run('stock',['numberOfResults'=>1001,'items'=>$last,'pagination'=>['nextToken'=>'past-limit']]);
    $job=$db->one('SELECT next_run FROM jobs WHERE company_id=1 AND provider=?',[DirectMarketplaceTransfers::jobs('amazontr')['stock']]);
    check(count($requests)===$count+1&&$job['next_run']>=$now+900&&!isset($read('stock')['cursor'])&&$limited['partial']
        &&$limited['lastSuccessAt']===$state['lastCompletedAt']&&!$read('stock')['catalogFullCoverage']
        &&$db->one("SELECT 1 FROM inventory_listings WHERE company_id=1 AND remote_id='SKU-999'"),
        'An over-limit query must retain the last available page without issuing extra requests or certifying absence.');
    $shopify=DirectMarketplacePages::catalog('shopify',['nodes'=>[],'pageInfo'=>['hasNextPage'=>false]],0);
    check($shopify['reportedOfferCount']===null&&$shopify['expectedOfferCount']===null
        &&!DirectMarketplaceTransfers::readsCatalog('shopify'),'The disabled Shopify catalogue cannot infer counts.');
    $mirakl=['offer_id'=>42,'shop_sku'=>'MM-1','product_title'=>'Test','quantity'=>1,'active'=>true,'price'=>10,'currency_iso_code'=>'TRY'];
    foreach(['mediamarkt','teknosa'] as $provider){
        $status=$run('stock',['total_count'=>2,'offers'=>[$mirakl,$mirakl]],$provider);
        check($status['partial']&&$status['error']!==null&&$status['lastSuccessAt']===null,'Duplicate Mirakl offers passed.');
        $status=$run('stock',['total_count'=>1,'offers'=>[$mirakl]],$provider);
        check(!$status['partial']&&$status['error']===null&&!$read('stock',$provider)['catalogFullCoverage'],
            'An active-only feed must not certify absence.');
    }
    $pending=['productCode'=>null,'stockCode'=>'P-1','barcode'=>'123','isActive'=>false,'productStatusType'=>2];
    $bad=$run('stock',['totalCount'=>2,'products'=>[$pending,$pending]],'ciceksepeti');
    check($bad['partial']&&$bad['lastSuccessAt']===null,'Duplicate pending rows passed.');
    $done=$run('stock',['totalCount'=>1,'products'=>[$pending]],'ciceksepeti');
    check(!$done['partial']&&$done['pendingApprovalCount']===1,'Pending product not counted exactly once.');
    check(!$db->one("SELECT 1 FROM application_preferences WHERE preference_key LIKE 'direct_sync:2:%'"),'Store boundary crossed.');
    $start=time();
    $run('requests',['orders'=>[]]);
    $next=static function(string $type)use($db):int{
        return (int)$db->one('SELECT next_run FROM jobs WHERE company_id=1 AND provider=?',
            [DirectMarketplaceTransfers::allJobs('amazontr')[$type]])['next_run'];
    };
    check($next('requests')>=$start+600&&$next('requests')<=time()+600,'Fiesta cancellation refresh');
    foreach(['amazonReturns'=>900,'amazonFbaReturns'=>21600] as $type=>$delay){
        $start=time();
        $run($type,['reportId'=>'report-01']);
        check($next($type)>=$start+60&&$next($type)<=time()+60,'Poll pending report');
        $start=time();
        $run($type,['reportType'=>$type==='amazonReturns'?Omnigo\AmazonReturnReport::TYPE:Omnigo\AmazonReturnReport::FBA_TYPE,
            'processingStatus'=>'CANCELLED']);
        check($next($type)>=$start+$delay&&$next($type)<=time()+$delay,'Schedule a new report for '.$type);
        check($read($type)['returnReportStatus']==='cancelled'&&!isset($read($type)['returnScan']),'Release terminal ID');
    }
    $cards=(new Omnigo\DirectMarketplaceHealth($db,$store))->cards(1,'FIESTA ANKASTRE');
    $amazon=array_column($cards,null,'provider')['amazontr'];
    check($amazon['services']['requests']['status']==='probe','A cancelled report must not certify zero returns');
    $warehouse=['payload'=>['inventorySummaries'=>[['totalQuantity'=>0,'inventoryDetails'=>['fulfillableQuantity'=>0]]]]];
    $catalog=['numberOfResults'=>2,'items'=>[$a,$b]];
    $reader=new DirectMarketplaceReadClient(static function(string $url)use(&$warehouse,&$catalog):array{
        if(parse_url($url,PHP_URL_PATH)==='/auth/o2/token')return ['access_token'=>'test-token'];
        if(str_contains($url,'/fba/inventory/'))return $warehouse;
        return $catalog;
    });
    $scan=new DirectMarketplaceSyncAdapter($db,$store,'amazontr','stock',$reader);
    $db->run("UPDATE recent_orders SET payload=? WHERE company_id=1 AND provider='amazontr'",[json_encode(['stockFulfillment'=>'MERCHANT'])]);
    $put=static function(string $type,array $state)use($db):void{
        $db->run('UPDATE application_preferences SET preference_value=? WHERE preference_key=?',
            [json_encode($state,JSON_THROW_ON_ERROR),DirectMarketplaceSyncAdapter::stateKey(1,'amazontr',$type)]);
    };
    $db->run("UPDATE jobs SET error=NULL,state='pending',attempts=0 WHERE company_id=1 AND provider=?",[DirectMarketplaceTransfers::allJobs('amazontr')['stock']]);
    $put('stock',['connectionVersion'=>$store->version(1,'amazontr')]);
    $put('amazonReturns',['connectionVersion'=>$store->version(1,'amazontr'),'lastCompletedAt'=>gmdate('c')]);
    $status=static function()use($db,$store):string{
        $cards=(new Omnigo\DirectMarketplaceHealth($db,$store))->cards(1,'FIESTA ANKASTRE');
        return array_column($cards,null,'provider')['amazontr']['services']['requests']['status'];
    };
    check($status()==='probe','Missing inventory proof');
    $scan->syncReadOnly(1,time()+30);
    check($status()==='ready','Confirmed merchant-only fulfillment');
    $proof=$read('stock');
    $put('stock',['merchantOnlyAt'=>time()-7300]+$proof);
    check($status()==='probe','Stale proof');
    $put('stock',$proof);
    $db->run("UPDATE recent_orders SET payload=? WHERE company_id=1 AND provider='amazontr'",[json_encode(['stockFulfillment'=>'AMAZON'])]);
    check($status()==='probe','A warehouse order invalidates seller-only coverage');
    $db->run("UPDATE recent_orders SET payload=? WHERE company_id=1 AND provider='amazontr'",[json_encode(['stockFulfillment'=>'MERCHANT'])]);
    $warehouse['payload']['inventorySummaries'][0]['inventoryDetails']['inboundWorkingQuantity']=1;
    $scan->syncReadOnly(1,time()+30);
    check($status()==='probe','Inbound units require FBA coverage');
    $warehouse=['payload'=>['inventorySummaries'=>[]],'pagination'=>['nextToken'=>'more']];
    $scan->syncReadOnly(1,time()+30);
    check($status()==='probe','Partial inventory cannot certify absence');
    unset($warehouse['pagination']);
    $catalog['items'][1]['summaries'][0]['fnSku']='fba';
    $scan->syncReadOnly(1,time()+30);
    check($status()==='probe','FBA listing must restore the warning');
    echo "Direct pagination recovery and distinct catalogue coverage passed.\n";
}finally{
    if(is_file($key))unlink($key);
}

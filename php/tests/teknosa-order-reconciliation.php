<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{Database,DirectMarketplaceConnections,DirectMarketplaceReadClient,DirectMarketplaceStore,DirectMarketplaceSyncAdapter,DirectMarketplaceTransfers,DirectOrderReconciliation,InventorySchema,RecentOrderSchema};

function checkTeknosa(bool $ok,string $message):void
{
    if(!$ok)throw new RuntimeException($message);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
RecentOrderSchema::install($db);
InventorySchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'FIESTA ANKASTRE'),(2,'Other')");
$db->run('INSERT INTO inventory_tracking(company_id,started_at) VALUES(1,?)',[gmdate('c')]);
$db->run("INSERT INTO users VALUES(1,'admin@example.test','Test','-', 'admin',NULL)");
$key=tempnam(sys_get_temp_dir(),'teknosa-check-');
if(!$key)throw new RuntimeException('Cannot create test key');
try{
    if(file_put_contents($key,random_bytes(32))!==32)throw new RuntimeException('Cannot write test key');
    $store=new DirectMarketplaceStore($db,$key);
    $settings=new DirectMarketplaceConnections($db,$store);
    $transfer=new DirectMarketplaceTransfers($db,$store);
    $actor=['id'=>1,'role'=>'admin'];
    $settings->saveStore(1,'teknosa',['action'=>'add','storeName'=>'Test','version'=>0],$actor);
    $settings->saveAndSchedule(1,'teknosa',['shopId'=>'42','apiKey'=>bin2hex(random_bytes(16)),'version'=>1],$actor);
    $job=DirectMarketplaceTransfers::serviceJobs('teknosa')['reconciliation'];
    checkTeknosa(isset(DirectMarketplaceTransfers::adapters($db,$store)[$job]),'Worker registration');
    checkTeknosa($transfer->status(1,'teknosa')['reconciliation']['state']==='pending','New connection');
    $db->run('DELETE FROM jobs WHERE provider=?',[$job]);
    foreach(DirectOrderReconciliation::PROFILES as $provider){
        $db->run("INSERT INTO jobs(company_id,provider,next_run) VALUES(2,?,0)",[DirectMarketplaceTransfers::jobs($provider)['orders']]);
    }
    DirectMarketplaceTransfers::scheduleNewReadJobs($db);
    DirectMarketplaceTransfers::scheduleNewReadJobs($db);
    $rows=$db->all('SELECT company_id FROM jobs WHERE provider=?',[$job]);
    checkTeknosa(count($rows)===2,'Existing connections in both companies scheduled once');
    foreach(DirectOrderReconciliation::PROFILES as $provider){
        $name=DirectMarketplaceTransfers::serviceJobs($provider)['reconciliation'];
        checkTeknosa(count($db->all('SELECT id FROM jobs WHERE company_id=2 AND provider=?',[$name]))===1,'Missing reconciliation for '.$provider);
    }
    $created=gmdate('c',time()-3600);
    $item=['order_id'=>'test','created_date'=>$created,'order_state'=>'SHIPPED','total_price'=>'100.09',
        'currency_iso_code'=>'TRY','order_lines'=>[['order_line_id'=>'line','offer_sku'=>'SKU','quantity'=>1]]];
    $creation=false;
    $client=new DirectMarketplaceReadClient(static function(string $url)use(&$creation,&$item):array{
        parse_str(parse_url($url,PHP_URL_QUERY),$q);
        checkTeknosa(parse_url($url,PHP_URL_HOST)==='teknosatr-prod.mirakl.net'&&parse_url($url,PHP_URL_PATH)==='/api/orders'
            &&$q['shop_id']==='42'&&$q['order_tax_mode']==='TAX_INCLUDED','Scoped Mirakl order read');
        if($creation){
            checkTeknosa(!isset($q['start_update_date'])&&!isset($q['end_update_date'])
                &&strtotime($q['end_date'])-strtotime($q['start_date'])===DirectOrderReconciliation::WINDOW,'Creation window');
        }else checkTeknosa(isset($q['start_update_date'],$q['end_update_date'])&&!isset($q['start_date']),'Update window');
        return ['orders'=>[$item],'total_count'=>1];
    });
    $db->run('DELETE FROM jobs WHERE provider=?',[$job]);
    (new DirectMarketplaceSyncAdapter($db,$store,'teknosa','orders',$client))->syncReadOnly(1,time()+10);
    checkTeknosa($transfer->status(1,'teknosa')['reconciliation']['state']==='pending','Order completion enqueues check');
    $creation=true;
    $reader=new DirectMarketplaceSyncAdapter($db,$store,'teknosa','reconciliation',$client);
    $reader->syncReadOnly(1,time()+10);
    $result=$transfer->status(1,'teknosa')['reconciliation']['comparison'];
    checkTeknosa($result['state']==='healthy'&&$result['matchedCount']===1&&$result['amountChecked']===1,'Verified amount');
    $item['total_price']='100.10';
    $reader->syncReadOnly(1,time()+10);
    $result=$transfer->status(1,'teknosa')['reconciliation']['comparison'];
    checkTeknosa($result['state']==='issue'&&$result['counts']['amount']===1,'Amount discrepancy');
    $saved=json_decode($db->one("SELECT payload FROM recent_orders WHERE company_id=1 AND provider='teknosa'")['payload'],true,64,JSON_THROW_ON_ERROR);
    checkTeknosa($saved['grossCents']===10009,'Reconciliation does not overwrite sales');
    $item['total_price']='100.09';
    $item['order_lines'][0]=['order_line_id'=>'line','offer_sku'=>'SKU','quantity'=>2,'price'=>'100.09',
        'order_line_state'=>'RECEIVED','cancelations'=>[],'refunds'=>[]];
    $item['order_state']='RECEIVED';
    $creation=false;
    (new DirectMarketplaceSyncAdapter($db,$store,'teknosa','orders',$client))->syncReadOnly(1,time()+10);
    $creation=true;
    $item['order_lines'][0]['refunds'][]=['amount'=>'40.02','quantity'=>1,'refund_state'=>'REFUNDED'];
    $reader->syncReadOnly(1,time()+10);
    $result=$transfer->status(1,'teknosa')['reconciliation']['comparison'];
    checkTeknosa($result['counts']['amount']===1&&$result['matchedCount']===0,'Changed refund with unchanged order status and price');
}finally{unlink($key);}
echo "Teknosa order reconciliation passed.\n";

$failed=['state'=>'issue','total'=>1,'from'=>'2026-01-01T00:00:00+00:00','through'=>'2026-01-08T00:00:00+00:00'];
$newer=['state'=>'healthy','total'=>0,'from'=>'2026-01-12T00:00:00+00:00','through'=>'2026-01-19T00:00:00+00:00'];
$state=[];
DirectOrderReconciliation::record($state,$failed);
checkTeknosa($state['retryRange'],'Failed comparison must be revisited');
$state['rechecking']=true;
DirectOrderReconciliation::record($state,$failed);
checkTeknosa(!$state['retryRange'],'Keep the current comparison running');
DirectOrderReconciliation::record($state,$newer);
checkTeknosa($state['comparison']['total']===1,'A clean new week cannot clear a previous issue');
$state['rechecking']=true;
DirectOrderReconciliation::record($state,array_replace($failed,['state'=>'healthy','total'=>0]));
checkTeknosa(!isset($state['openRanges'])&&$state['comparison']['through']===$newer['through']&&$state['comparison']['total']===0,'Recheck preserves live watermark');

$state=[];
foreach(['00','06','12'] as $hour){
    $shifted=array_replace($failed,['from'=>"2026-01-01T{$hour}:00:00+00:00",'through'=>"2026-01-08T{$hour}:00:00+00:00"]);
    DirectOrderReconciliation::record($state,$shifted);
}
checkTeknosa(count($state['openRanges'])===2,'Keep both boundaries of same-day issues');
$state['rechecking']=true;
DirectOrderReconciliation::record($state,array_replace($failed,['state'=>'healthy','total'=>0]));
DirectOrderReconciliation::record($state,$newer);
checkTeknosa($state['comparison']['from']===$shifted['from']&&$state['comparison']['total']===1,'A later same-day issue must stay visible');
$state['rechecking']=true;
DirectOrderReconciliation::record($state,array_replace($shifted,['state'=>'healthy','total'=>0]));
checkTeknosa(!isset($state['openRanges'])&&$state['comparison']['through']===$newer['through'],'Remove only after both boundaries are covered');

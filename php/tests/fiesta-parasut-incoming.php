<?php
declare(strict_types=1);
use Omnigo\{CustomerSetupSelection,Database,DeliveryCipher,DeliveryRepository,DirectMarketplaceStore,DirectMarketplaceSyncAdapter,
    DirectMarketplaceTransfers,IntegrationVault,InventoryActivationRequest,InventoryCatalog,InventoryCatalogEnrollment,
    InventoryCatalogPage,InventoryCatalogQueue,InventoryLiveSkuIdentity,InventoryMetadataQueue,InventoryProgress,InventorySchema,
    InventorySettings,NewInventoryRecords,NewRecordRun,NewRecordWorker,ReadOnlyAdapter,SyncFailure,SyncQueue,TrendyolCatalogProgress};
require dirname(__DIR__).'/bootstrap.php';

function checkIncoming(bool $ok,string $reason):void
{
    if(!$ok)throw new RuntimeException($reason);
}
$db=new Database(['dsn'=>'sqlite::memory:']);
$schema=file_get_contents(__DIR__.'/schema.sqlite.sql');
if($schema===false)throw new RuntimeException('Test schema unavailable.');
$db->pdo->exec($schema);
InventorySchema::install($db);
NewRecordRun::install($db);
$db->run("INSERT INTO companies VALUES(4,'FIESTA ANKASTRE'),(8,'Other')");
$db->run("INSERT INTO users VALUES(10,'admin@example.test','Admin','','admin',NULL)");
$db->run("INSERT INTO application_preferences VALUES(?,'locked',1,?)",[hash('sha256','fiesta-parasut-native:v1'),time()]);
$file=tempnam(sys_get_temp_dir(),'catalog-guard-');
if($file===false)throw new RuntimeException('Cannot create test fixture.');
try{
    if(file_put_contents($file,random_bytes(32))!==32)throw new RuntimeException('Cannot initialize test fixture.');
    $vault=new IntegrationVault($db,$file);
    $direct=new DirectMarketplaceStore($db,$file);
    $progress=new InventoryProgress($db);
    $jobs=new InventoryCatalogEnrollment($db);
    foreach([4,8] as $company){
        $db->run('INSERT INTO company_profiles(company_id,payload) VALUES(?,?)',[$company,json_encode(['workspacePolicy'=>['inventory'=>['mode'=>'both']]],JSON_THROW_ON_ERROR)]);
        $db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(?,'channels',?,?)",[$company,json_encode(['name'=>'n11','status'=>'active','selected'=>true],JSON_THROW_ON_ERROR),gmdate('c')]);
        $vault->save($company,['enabled'=>true,'revision'=>'v1','startDate'=>'2026-06-01'],'n11');
        (new InventorySettings($db))->ensureJob($company);
        $db->run('INSERT INTO inventory_tracking(company_id,started_at) VALUES(?,?)',[$company,gmdate('c')]);
        checkIncoming($jobs->ensure($company,'n11',true)===($company===8),'Enrollment crossed tenants.');
        $sources=NewRecordWorker::sources($db,$vault,$company);
        checkIncoming(in_array('orders:n11',$sources,true)&&in_array('catalog:n11',$sources,true)===($company===8),'Order or manual stock selection changed.');
    }
    checkIncoming((new InventoryActivationRequest($db))->request(4,10,1,['n11'])==='disabled','Activation reopened inventory.');
    foreach(InventoryCatalogPage::SUPPORTED as $name){
        $progress->ensure(4,$name);
        checkIncoming(!$db->one('SELECT 1 FROM inventory_catalog_jobs WHERE company_id=4'),'A catalog job was created.');
    }
    $db->run("INSERT INTO inventory_catalog_jobs(company_id,provider) VALUES(4,'n11')");
    $db->run("INSERT INTO inventory_catalog_progress(company_id,provider) VALUES(4,'n11')");
    (new InventoryCatalogQueue($db,$vault))->tick(4,time()+15);
    checkIncoming(!$progress->claim(4,'n11')&&$progress->claim(8,'n11')!==null,'A disabled catalog was leased.');
    checkIncoming(!$db->one("SELECT 1 FROM inventory_catalog_progress WHERE company_id=4 AND (lease_token IS NOT NULL OR pages_done>0 OR state='retry')"),'A suspended lease was altered.');
    $metadata=new InventoryMetadataQueue($db,$vault);
    $metadata->tick(4,time()+15);
    checkIncoming($metadata->claim(4)===null,'Metadata sync was opened.');
    checkIncoming(!(new TrendyolCatalogProgress($db,$vault))->commit(4,[],[],'v1'),'A delayed Trendyol reply entered the catalog.');
    $reader=new NewInventoryRecords($db,$vault,static fn()=>throw new RuntimeException('An external catalog read was attempted.'));
    try{$reader->step(4,'n11',[],time()+10);throw new RuntimeException('Manual inventory import accepted.');}
    catch(SyncFailure $error){checkIncoming($error->httpStatus===403,'Manual import was not explicitly blocked.');}
    $run=new NewRecordRun($db);
    $run->start(4,10,['catalog:n11']);
    $worker=new NewRecordWorker($db,$vault,new DeliveryRepository($db,DeliveryCipher::withKey(random_bytes(32))));
    checkIncoming($worker->runOne(time()+15)&&$run->status(4)['run']['sources'][0]['state']==='skipped','Old manual read was retried.');
    $catalog=new InventoryCatalog($db);
    $item=['id'=>'external','sku'=>'ABC','title'=>'Untrusted','quantity'=>9];
    $catalog->observe(4,'n11',$item);
    checkIncoming($catalog->ingestNew(4,'n11',$item)===null&&$catalog->ingestReplay(4,'n11',$item)===null,'Catalog replay was accepted.');
    try{$catalog->ingest(4,'n11',$item);throw new RuntimeException('Legacy importer accepted source quantity.');}
    catch(DomainException $error){checkIncoming(str_contains($error->getMessage(),'Paraşüt'),'Unexpected rejection.');}
    checkIncoming(!$db->one('SELECT 1 FROM inventory_products WHERE company_id=4'),'External product created.');
    $reference=$catalog->ingest(4,'n11',['id'=>'order-sku:'.InventoryLiveSkuIdentity::skuKey('ABC'),'sku'=>'ABC','title'=>'Order line','quantity'=>null]);
    checkIncoming((bool)$db->one('SELECT 1 FROM inventory_removed_products WHERE company_id=4 AND product_key=?',[$reference]),'Order reference lost or visible.');
    $probe=new class implements ReadOnlyAdapter {
        public array $calls=[];
        public function syncReadOnly(int $companyId,int $deadline):void{$this->calls[]=$companyId;}
    };
    $stockJobs=[];
    foreach(array_keys(DirectMarketplaceTransfers::LABELS) as $provider){
        foreach(DirectMarketplaceTransfers::allJobs($provider) as $type=>$job){
            if(in_array($type,['stock','workspaceCatalog'],true)){
                $stockJobs[$job]=$probe;
                checkIncoming(!CustomerSetupSelection::jobEnabled($db,4,$job),'Direct incoming job was enabled.');
                (new DirectMarketplaceSyncAdapter($db,$direct,$provider,$type))->syncReadOnly(4,time()+20);
            }elseif(!in_array($type,['productQuestions','orderQuestions'],true)){
                checkIncoming(CustomerSetupSelection::jobEnabled($db,4,$job),'Non-stock service disabled: '.$job);
            }
        }
    }
    $orderJob=DirectMarketplaceTransfers::jobs('amazontr')['orders'];
    $queue=new SyncQueue($db,$stockJobs+[$orderJob=>$probe]);
    foreach(array_keys($stockJobs) as $job)$queue->enqueue(4,$job);
    $queue->enqueue(4,$orderJob);
    checkIncoming($queue->runOne(null,array_keys($stockJobs+[$orderJob=>$probe]),time()+20,company:4),'A due order did not run.');
    checkIncoming(!$queue->runOne(null,array_keys($stockJobs),time()+20,company:4)&&$probe->calls===[4],'A direct stock job was leased.');
    checkIncoming(!$db->one('SELECT 1 FROM jobs WHERE company_id=4 AND provider<>? AND attempts<>0',[$orderJob]),'Disabled jobs consumed attempts.');
    echo "Fiesta incoming catalog guard OK\n";
}finally{
    if(is_file($file))unlink($file);
}

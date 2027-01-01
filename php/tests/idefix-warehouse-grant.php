<?php
declare(strict_types=1);

namespace Omnigo {
    // Test the source switch without writing credentials or snapshots in shared storage.
    final class FiestaParasutCards
    {
        public static bool $available=true;
        public static function protectedStock(Database $db,int $id):bool{return $id===4;}
        public static function trial(int $id):bool{return $id===4&&self::$available;}
    }

    final class FiestaParasutInventory
    {
        public static bool $fresh=true;
        public static function local():self{return new self();}
        public function snapshot():array{return ['company'=>4];}
        public static function current(array $snapshot,int $now):bool{return $snapshot['company']===4&&self::$fresh;}
    }
}

namespace {
use Omnigo\{AccountSettingsSchema,Database,FiestaParasutCards,FiestaParasutInventory,IdefixActivation,IdefixStockGrant,
    IdefixStockReconcile,IntegrationVault,InventoryCommonStock,MarketplaceStockSchema,StockGatewayReceipt};
require dirname(__DIR__).'/bootstrap.php';

function confirmWarehouseGrant(bool $ok,string $description):void
{
    if(!$ok)throw new RuntimeException($description);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
AccountSettingsSchema::install($db);
InventoryCommonStock::install($db);
MarketplaceStockSchema::installAccess($db);
$db->run("INSERT INTO companies VALUES (4,'FIESTA ANKASTRE'),(1,'VİZYONA'),(2,'TERZİOĞLU SHOP')");
$db->run('INSERT INTO marketplace_model_access VALUES(4,1),(1,1)');
$key=tempnam(sys_get_temp_dir(),'warehouse-grant-');
if($key===false)throw new RuntimeException('Fixture key unavailable');
try{
    confirmWarehouseGrant(file_put_contents($key,random_bytes(32))===32,'Fixture key');
    $vault=new IntegrationVault($db,$key);
    $worker=new IdefixActivation($db,$key);
    $vault->save(4,['vendorId'=>'4444','apiKey'=>'fixture','apiSecret'=>'test-secret','enabled'=>true,'environment'=>'prod'],'idefix');
    confirmWarehouseGrant(IdefixStockGrant::source($db,4)==='parasut_main','Warehouse source required');
    confirmWarehouseGrant(IdefixStockGrant::source($db,1)===null,'Entegra is not an Omnigo writer');
    confirmWarehouseGrant(!(new InventoryCommonStock($db))->enabled(4),'Common stock disabled');
    confirmWarehouseGrant(IdefixStockReconcile::run($db,4)['state']==='disabled','No reconciliation from other listings');
    confirmWarehouseGrant($worker->activate(4)==='stage_pending','No authorization without stage');
    $save=new ReflectionMethod(IdefixActivation::class,'save');
    $save->invoke($worker,0,'idefix-stage-progress',['state'=>'verified','environment'=>'stage','vendorId'=>'954',
        'barcode'=>'ABC','quantity'=>5,'initialQuantity'=>0,'receipt'=>StockGatewayReceipt::make('fixture','954','ABC',5)]);
    confirmWarehouseGrant($worker->activate(4)==='approval_required','Proof without approval');
    $approval=['action'=>'approve','companyId'=>4,'vendorId'=>'4444','integrator'=>'omnigo_dev','scope'=>'inventory-upload',
        'approved'=>true,'reference'=>'FIXTURE-4','expiresAt'=>time()+300,'writer'=>'omnigo_only'];
    try{
        $worker->provision(['writer'=>'parallel_approved']+$approval);
        throw new RuntimeException('Parallel writer accepted');
    }catch(DomainException){}
    $worker->provision($approval);
    // Production key is unavailable in this fixture. Inspect the grant with the isolated key only.
    $worker->activate(4);
    $check=new ReflectionMethod(IdefixStockGrant::class,'check');
    $allowed=static fn()=>$check->invoke(null,$db,4,$key,'parasut_main');
    confirmWarehouseGrant($allowed()&&!$check->invoke(null,$db,4,$key),'Only the warehouse may use this grant');
    $load=new ReflectionMethod(IdefixActivation::class,'load');
    $platform=$load->invoke($worker,4,'idefix-platform:4');
    $save->invoke($worker,4,'idefix-platform:4',['stockSource'=>'common']+$platform);
    confirmWarehouseGrant($worker->activate(4)==='approval_required','Old source approval is not reusable');
    $save->invoke($worker,4,'idefix-platform:4',$platform);
    FiestaParasutCards::$available=false;
    confirmWarehouseGrant(!$allowed()&&$worker->activate(4)==='ownership_hold','Missing bridge must fail closed');
    FiestaParasutCards::$available=true;
    FiestaParasutInventory::$fresh=false;
    confirmWarehouseGrant(!$allowed(),'Stale quantity must fail closed');
    FiestaParasutInventory::$fresh=true;
    $db->run('UPDATE marketplace_model_access SET enabled=0 WHERE company_id=4');
    confirmWarehouseGrant(!$allowed(),'Model disabled');
    $db->run('UPDATE marketplace_model_access SET enabled=1 WHERE company_id=4');
    $worker->provision(['action'=>'revoke','companyId'=>4]);
    confirmWarehouseGrant(!$allowed(),'Revocation');
    $requests=0;
    $quantity=3;
    $gateway=new Omnigo\IdefixStockGateway(static function(string $method,string $url,array $headers,?string $body)use(&$requests,&$quantity):array{
        if($method==='POST'){
            confirmWarehouseGrant(json_decode($body,true,8,JSON_THROW_ON_ERROR)===['items'=>[['barcode'=>'ABC','inventoryQuantity'=>0]]],'Unexpected change');
            ++$requests;
            $quantity=0;
            $data=['batchRequestId'=>'sent'];
        }elseif(str_ends_with($url,'/inventory-result/sent')){
            $data=['batchRequestId'=>'sent','status'=>'COMPLETED','items'=>[['barcode'=>'ABC','status'=>'completed']]];
        }else{
            $data=['totalCount'=>1,'items'=>[['barcode'=>'ABC','stockCode'=>'Test','price'=>12,'inventoryQuantity'=>$quantity,'active'=>$quantity>0]]];
        }
        return ['status'=>200,'body'=>json_encode($data,JSON_THROW_ON_ERROR)];
    });
    $sync=new Omnigo\FiestaParasutStockSync($db,static fn()=>[$gateway,[
        'vendorId'=>'4444','apiKey'=>'fixture','apiSecret'=>'fixture','enabled'=>true,'_idefixStockApproved'=>true,
    ]]);
    $checkpoint=static fn(array $target)=>confirmWarehouseGrant($target['state']==='sending','Missing checkpoint');
    $target=['provider'=>'idefix','state'=>'ready','remote'=>'ABC','sku'=>'Test','from'=>3,'quantity'=>0];
    $accepted=$sync->advance($target,$checkpoint,time()+20);
    confirmWarehouseGrant($accepted['state']==='accepted'&&$requests===1,'One stock update required');
    $final=$sync->advance($accepted,$checkpoint,time()+20);
    confirmWarehouseGrant($final['state']==='verified'&&$requests===1,'A deactivated listing can confirm a zero balance');
    $blocked=$sync->advance(['from'=>0,'quantity'=>2]+$target,$checkpoint,time()+20);
    confirmWarehouseGrant($blocked['state']==='blocked'&&$requests===1,'Never reopen a closed offer');
    echo "OK\n";
}finally{
    if(is_file($key))unlink($key);
}
}

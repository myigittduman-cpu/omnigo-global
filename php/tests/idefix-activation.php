<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{AccountSettingsSchema,Database,IdefixActivation,IdefixStockGateway,IdefixStockGrant,IntegrationVault,InventoryCommonStock};
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
AccountSettingsSchema::install($db);
InventoryCommonStock::install($db);
$db->run("INSERT INTO companies VALUES (4,'FIESTA ANKASTRE'),(2,'TERZİOĞLU SHOP'),(1,'VİZYONA')");
function ensure55(bool $valid):void{if(!$valid)throw new RuntimeException('Activation test failed');}
$key=tempnam(sys_get_temp_dir(),'stage-check');
try{
    ensure55(file_put_contents($key,random_bytes(32))===32);
    $vault=new IntegrationVault($db,$key);
    $worker=new IdefixActivation($db,$key);
    foreach([1,2,4] as $id)$vault->save($id,['vendorId'=>(string)(3000+$id),'apiKey'=>'fixture'.$id,'apiSecret'=>'fixture','enabled'=>true,'environment'=>'prod'],'idefix');
    $config=['action'=>'stage','environment'=>'stage','vendorId'=>'954','sku'=>'T1','barcode'=>'B1','quantity'=>5,'apiKey'=>'test-only','apiSecret'=>'unique-test'];
    ensure55($worker->stage()['state']==='credentials_required');
    foreach([['apiKey'=>'fixture4'],['apiSecret'=>'fixture'],['environment'=>'prod'],['vendorId'=>'3004']] as $bad){
        try{$worker->provision($bad+$config);throw new RuntimeException();}catch(DomainException){}
    }
    $worker->provision($config);
    $writes=0;
    $gateway=new IdefixStockGateway(static function($method,$url,$headers,$body)use(&$writes){
        if($method==='POST'){
            ensure55(++$writes===1&&json_decode($body,true)===['items'=>[['barcode'=>'B1','inventoryQuantity'=>5]]]);
            $data=['batchRequestId'=>'b1'];
        }elseif(str_ends_with($url,'/inventory-result/b1')){
            $data=['batchRequestId'=>'b1','status'=>'COMPLETED','items'=>[['barcode'=>'B1','status'=>'completed']]];
        }else $data=['totalCount'=>1,'items'=>[['barcode'=>'B1','stockCode'=>'T1','inventoryQuantity'=>$writes?5:3,'price'=>12.34]]];
        return ['status'=>200,'body'=>json_encode($data,JSON_THROW_ON_ERROR)];
    });
    ensure55($worker->activate(4)==='stage_pending');
    for($i=0;$i<4;$i++)$s=$worker->stage($gateway);
    ensure55($s['state']==='verified'&&$writes===1);
    ensure55($worker->activate(4)==='approval_required');
    // A legacy no-op receipt must never qualify a store for stock writes.
    $saveStage = new ReflectionMethod(IdefixActivation::class,'save');
    $saveStage->invoke($worker,0,'idefix-stage-progress',['initialQuantity'=>$s['quantity']]+$s);
    ensure55($worker->activate(4)==='stage_pending');
    $saveStage->invoke($worker,0,'idefix-stage-progress',$s);
    $approval=['action'=>'approve','approved'=>true,'vendorId'=>'3004','companyId'=>4,'scope'=>'inventory-upload','reference'=>'TEST-55','writer'=>'omnigo_only','integrator'=>'omnigo_dev','expiresAt'=>time()+3600];
    foreach([['companyId'=>2],['scope'=>'price'],['expiresAt'=>0],['reference'=>'']] as $bad){
        try{$worker->provision($bad+$approval);throw new RuntimeException();}catch(DomainException){}
    }
    $worker->provision($approval);
    $worker->activate(4);
    $check=new ReflectionMethod(IdefixStockGrant::class,'check');
    ensure55($check->invoke(null,$db,4,$key)&&!$check->invoke(null,$db,2,$key));
    ensure55($worker->activate(1)==='ownership_hold');
    $worker->provision(['action'=>'revoke','companyId'=>4]);
    ensure55(!$check->invoke(null,$db,4,$key)&&$worker->activate(4)==='approval_required');
    echo "OK\n";
}finally{if(is_file($key))unlink($key);}

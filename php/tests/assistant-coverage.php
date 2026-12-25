<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,DirectMarketplaceStore,DirectMarketplaceSyncAdapter,HttpError,InventoryMarketplaceStatus,InventoryProgress,
    InventoryRoutes,InventorySchema,MarketplacePublicationQueue,Security};

function check(bool $ok,string $message):void {if(!$ok)throw new RuntimeException($message);}
function keyFor(int $id):string{return hash('sha256','SKU-'.$id);}
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
MarketplacePublicationQueue::install($db);
$db->run("INSERT INTO companies VALUES(2,'Fixture'),(3,'Other')");
$db->run("INSERT INTO users VALUES(1,'admin@example.test','Admin','x','admin',NULL),(2,'client@example.test','Client','x','client',2)");
$now=time();$updated=gmdate('c',$now);
foreach(['hepsiburada'=>'Hepsiburada','n11'=>'n11','idefix'=>'idefix','pazarama'=>'Pazarama'] as $code=>$label){
    $db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(2,'channels',?,?),(2,?,'{}',?)",
        [json_encode(['name'=>$label,'status'=>'active','selected'=>true]),$updated,'integration_'.$code,gmdate('c',$now-400)]);
    $db->run("INSERT INTO inventory_catalog_jobs(company_id,provider,last_success) VALUES(2,?,?)",[$code,$code==='pazarama'?gmdate('c',$now-1900):$updated]);
    if($code!=='idefix')InventoryProgress::recordVerifiedPass($db,2,$code,$now-120,$now);
}
for($i=1;$i<=17;$i++){
    $db->run("INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,updated) VALUES(2,?,?,?,?, '',?)",
        [keyFor($i),'Ürün '.$i,'SKU-'.$i,'84347780295'.sprintf('%02d',$i),$updated]);
}
$db->run("INSERT INTO inventory_removed_products VALUES(2,?,?,1)",[keyFor(15),$updated]);
$db->run("INSERT INTO company_profiles(company_id,payload,version) VALUES(2,?,1)",
    [json_encode(['inventoryStockCodeIdentity'=>['members'=>[keyFor(14)=>keyFor(1)]]])]);
$add=function(int $id,string $label,array $extra=[],int $quantity=4,int $age=0,string $suffix='',int $company=2,?string $sku=null,?string $remote=null)use($db,$now):void{
    $proof=$extra+['identityVerified'=>true,'saleActive'=>1,'offerPriceCents'=>12095];
    $db->run("INSERT INTO inventory_listings(company_id,provider,listing_key,remote_id,product_key,sku,evidence,source_quantity,observed_at) VALUES(?,?,?,?,?,?,?,?,?)",
        [$company,$label,$suffix===''?keyFor($id):hash('sha256','extra-'.$id.$suffix),$remote??'remote-'.$id.$suffix,keyFor($id),$sku??'SKU-'.$id,json_encode($proof),$quantity,gmdate('c',$now-$age)]);
};
$add(1,'Hepsiburada');
$add(1,'Hepsiburada',[],4,0,'b');
$add(2,'Hepsiburada',['saleActive'=>false]);
$add(2,'n11');
$ai=new Omnigo\OmnigoAssistant($db);
$admin=['id'=>1,'role'=>'admin'];
$client=['id'=>2,'role'=>'client','company_id'=>2];
$q='hangi ürün hangi pazaryerlerinde var hangilerinde yok';
$result=$ai->ask($admin,2,$q);
check(!empty($result['openMarketplaceAnalysis'])&&str_contains($result['answer'],'Fixture')&&str_contains($result['answer'],'2 tanesi'),$result['answer']);
$result=$ai->ask($admin,2,'SKU-2 hangi pazaryerlerinde var?');
check(empty($result['openMarketplaceAnalysis'])&&str_contains($result['answer'],'(kapalı) · Hepsiburada')&&str_contains($result['answer'],'(satışa açık) · n11')&&str_contains($result['answer'],'Doğrulanamadı'),$result['answer']);
$result=$ai->ask($admin,2,'8434778029501 hangi pazaryerlerinde var?');
check(str_contains($result['answer'],'İlan yok · n11')&&!str_contains($result['answer'],'12095'),$result['answer']);
check($ai->ask($client,2,$q)['status']==='denied','Unauthorized');
check(empty($ai->ask($admin,3,$q)['openMarketplaceAnalysis']),'Other company');
echo "Coverage passed\n";

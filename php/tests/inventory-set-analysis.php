<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,InventoryProgress,InventorySchema,InventorySetAnalysis,WebsiteSchema,Security,HttpError};
function verify(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
WebsiteSchema::install($db);
$db->run("INSERT INTO companies VALUES(2,'Fixture'),(3,'Other')");
$now=time();$updated=gmdate('c',$now);
$db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(2,'channels',?,?),(2,'integration_n11','{}',?)",
    [json_encode(['name'=>'n11','status'=>'active','selected'=>true]),$updated,gmdate('c',$now-400)]);
$db->run("INSERT INTO inventory_catalog_jobs(company_id,provider,last_success) VALUES(2,'n11',?)",[$updated]);
InventoryProgress::recordVerifiedPass($db,2,'n11',$now-120,$now);
foreach([10,5,3,2] as $i=>$quantity){
    $sku='SKU-'.$i;$key=hash('sha256',$sku);
    $db->run("INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,updated) VALUES(2,?,?,?,?, '',?)",
        [$key,'Product '.$i,$sku,'843477802950'.$i,$updated]);
    $evidence=['identityVerified'=>$i!==3,'saleActive'=>1,'offerPriceCents'=>12095];
    $db->run("INSERT INTO inventory_listings(company_id,provider,listing_key,remote_id,product_key,sku,evidence,source_quantity,observed_at) VALUES(2,'n11',?,?,?,?,?,?,?)",
        [$key,'remote-'.$i,$key,$sku,json_encode($evidence),$quantity,$updated]);
}
$id=str_repeat('a',32);
putenv('OMNIGO_WEBSITE_STOCK_PROJECTS='.$id);
putenv('OMNIGO_WEBSITE_STOCK_BUNDLES='.json_encode([$id=>['SET'=>['SKU-0','SKU-1','SKU-2']]]));
$catalog=['catalog'=>[['sku'=>'SET','priceCents'=>25000],['sku'=>'MISSING','priceCents'=>1000]]];
$db->run("INSERT INTO website_projects(project_key,company_id,payload,published_payload,domain_token,created,updated) VALUES(?,2,'{}',?,'token',?,?)",[$id,json_encode($catalog),$updated,$updated]);
$service=new InventorySetAnalysis($db);
$db->run('INSERT INTO inventory_purchase_prices(company_id,product_key,amount_cents,actor_id,updated) VALUES(2,?,10495,1,?)',[hash('sha256','SKU-2'),$updated]);
$before=$db->one('SELECT total_changes() AS count');
$data=$service->read(2,true);
verify(!str_contains(json_encode($data),'costCents'),'Purchase access denied');
$costData=$service->read(2,true,true);
verify(array_column($costData['cards'],null,'sku')['SKU-2']['costCents']===10495,'Gross purchase cost');
verify(!str_contains(json_encode($service->read(2,false,true)),'costCents'),'Sales access required');
$cards=array_column($data['cards'],null,'sku');
verify(count($data['sets'][0]['keys'])===3,'Mapped website set');
verify($cards['SKU-2']['markets']['n11']===['quantity'=>3,'priceCents'=>12095],'Verified component');
verify(!$cards['SKU-3']['markets'],'Unverified component');
verify(in_array('MISSING',array_column($data['issues'],0),true),'Missing SKU');
verify(in_array('SET',array_column($data['issues'],0),true),'Website difference');
$limited=$service->read(2,false);
verify(!str_contains(json_encode($limited),'priceCents')&&!in_array('SET',array_column($limited['issues'],0),true),'Price protection');
verify(!$service->read(3,true)['cards']&&!$service->read(3,true)['sets'],'Separate companies');
verify($before===$db->one('SELECT total_changes() AS count'),'No writes');
$security=new Security($db,[]);
try{$service->handle($security,'POST',['role'=>'admin']);throw new RuntimeException('POST accepted');}
catch(HttpError $error){verify($error->getCode()===405,'Method guard');}
echo "Inventory set analysis passed\n";
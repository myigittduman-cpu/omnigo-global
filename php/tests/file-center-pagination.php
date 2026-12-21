<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,InventorySchema,InventoryProgress,FileCenterSchema,FileCenterProducts};
function check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db); FileCenterSchema::install($db);
$db->run("INSERT INTO companies VALUES(2,'Fixture'),(3,'Other')");
$now=time(); $updated=gmdate('c',$now);
$channels=['hepsiburada'=>'Hepsiburada','n11'=>'n11','idefix'=>'idefix'];
foreach($channels as $name=>$provider){
 $db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(2,'channels',?,?),(2,?,'{}',?)",[json_encode(['name'=>$provider,'status'=>'active','selected'=>true]),$updated,'integration_'.$name,$updated]);
 $db->run("INSERT INTO inventory_catalog_jobs(company_id,provider,last_success) VALUES(2,?,?)",[$name,$updated]);
 InventoryProgress::recordVerifiedPass($db,2,$name,$now-120,$now);
}
$members=[];$orderMembers=[];
$db->pdo->beginTransaction();
for($i=1;$i<=1104;$i++){
 $code=sprintf('SKU%04d',$i); $key=hash('sha256',$code); $title='Title '.sprintf('%04d',1105-$i);
 $db->run("INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,updated) VALUES(2,?,?,?,'4006381333931','',?)",[$key,$title,$code,$updated]);
 if($i%5===0){$sourceKey=hash('sha256','alias-'.$i);if($i%10===0)$members[$sourceKey]=$key;else $orderMembers[$sourceKey]=$key;}else $sourceKey=$key;
 foreach($channels as $name=>$provider){
  $evidence=json_encode(['sourceTitle'=>'Remote '.$title,'brand'=>$i%3===0?'Brand A':'Brand B','saleActive'=>$i%4===0?0:1,'description'=>str_repeat('x',512)]);
  $db->run("INSERT INTO inventory_listings(company_id,provider,listing_key,remote_id,product_key,sku,evidence,source_quantity,observed_at) VALUES(2,?,?,?,?,?,?,?,?)",[$provider,$key,'id-'.$i,$key,$code,$evidence,3,$updated]);
  $db->run("INSERT INTO inventory_balances(company_id,provider,line_key,product_key,order_number,sequence_no,source_hash,ordered,cancelled,returned,consumed,invoice_cents,placed_at,updated) VALUES(2,?,?,?,?,1,'hash',1,0,0,1,2000,?,?)",[$provider,$key,$sourceKey,'N'.sprintf('%04d',$i),$updated,$updated]);
 }
}
$db->run('INSERT INTO company_profiles(company_id,payload,version) VALUES(2,?,1)',[json_encode(['inventoryStockCodeIdentity'=>['members'=>$members,'orderMembers'=>$orderMembers]])]);
$db->pdo->commit();
$center=new FileCenterProducts($db);
$started=hrtime(true);
$page=$center->listing(2,12,availability:'stocked');
$firstTime=(hrtime(true)-$started)/1e6;
check($page['total']===828&&$page['page']===12&&count($page['items'])===10,'Only sale-open cards with positive stock are counted once');
foreach([20,50,100] as $size){
 $wide=$center->listing(2,1,availability:'stocked',pageSize:$size);
 check($wide['total']===828&&$wide['pageSize']===$size&&count($wide['items'])===$size,'Page size must preserve filtered coverage');
}
$items=array_column($page['items'],null,'sku');
check(array_keys($items)===['SKU0161','SKU0162','SKU0163','SKU0165','SKU0166','SKU0167','SKU0169','SKU0170','SKU0171','SKU0173'],'Stable page boundaries');
foreach(['SKU0165','SKU0170'] as $code){
 $row=$items[$code];
 check($row['latestOrderNumber']==='N'.substr($code,3)&&$row['markets']['Hepsiburada']['priceCents']===2000,'Historical balances with both types of SKU references');
 check(!array_key_exists('purchasePriceCents',$row)&&!isset($row['markets']['Shopify']),'Price grant and marketplace scope remain intact');
}
$started=hrtime(true);
$filtered=$center->listing(2,12,brand:'b:brand b',availability:'stocked');
$brandTime=(hrtime(true)-$started)/1e6;
check($filtered['total']===552&&$filtered['items'][0]['sku']==='SKU0241'&&$filtered['brands']===$page['brands'],'Brand counts and options before pagination');
$searched=$center->listing(2,999,'Remote Title 0944',brand:'b:brand b',availability:'stocked');
check($searched['total']===1&&$searched['page']===0&&$searched['items'][0]['sku']==='SKU0161','Source title and brand together require a separate count');
$db->run("INSERT INTO file_center_hidden_products VALUES(2,?,1,?)",[hash('sha256','alias-165'),$updated]);
$db->run("UPDATE inventory_listings SET observed_at=? WHERE company_id=2 AND sku IN ('SKU0166','SKU0167')",[gmdate('c',$now-7200)]);
$db->run("INSERT INTO inventory_manual_products VALUES(2,?,'Manual','M','fixture')",[hash('sha256','SKU0167')]);
foreach([2,3] as $tenant){
 $key=hash('sha256','SKU0166');
 $db->run("INSERT INTO inventory_listings(company_id,provider,listing_key,remote_id,product_key,sku,evidence,source_quantity,observed_at)
  VALUES(?,?,?,?,?,?,'{\"saleActive\":1}',5,?)",[$tenant,$tenant===2?'Shopify':'n11',$key,'other',$key,'SKU0166',$updated]);
}
$all=$center->listing(2,999,availability:'all');
check($all['total']===1102&&$all['page']===110,'A hidden alias and stale offers are excluded, while the manual card survives');
$other=$center->listing(2,0,brand:'b:manual',availability:'other');
check($other['total']===1&&$other['items'][0]['sku']==='SKU0167','Manual label and complementary stock filter');
check($center->listing(2,0,'SKU0166',availability:'all')['total']===0,'Another store and Shopify cannot refresh a stale offer');
check($center->listing(2,0,'SKU0165',availability:'all')['total']===0,'A hidden historical SKU hides its primary card');
printf("File Center pagination, 1104 cards / 3312 offers: %.1f ms, brand filter %.1f ms\n",$firstTime,$brandTime);

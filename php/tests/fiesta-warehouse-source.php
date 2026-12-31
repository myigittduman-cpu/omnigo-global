<?php
declare(strict_types=1);
use Omnigo\{Database,DeliveryCipher,FiestaParasutInventory as Depot,FiestaWebOrders,FiestaWebStock,FiestaWebReservations};
require dirname(__DIR__).'/bootstrap.php';

function assertDepot(bool $valid,string $message):void
{
    if(!$valid)throw new RuntimeException($message);
}
$now=time();
$key=hash('sha256','fiesta:parasut:11');
$card=['key'=>$key,'parasutId'=>'11','sku'=>'AA','barcode'=>'123','title'=>'Example','vat'=>20,'quantity'=>7,
    'available'=>7,'archived'=>false,'inWarehouse'=>true,'reasons'=>[]];
$snapshot=['company'=>4,'time'=>$now,'rows'=>[$key=>$card],'stats'=>['total'=>1]];
assertDepot(Depot::current($snapshot,$now)&&!Depot::current($snapshot,$now+9000),'Warehouse expiry');
assertDepot(Depot::freeUnits($card,2)===5&&Depot::freeUnits($card,9)===0&&Depot::freeUnits($card,-1)===null,'Held amounts');
foreach([['quantity'=>null],['archived'=>true],['available'=>6],['inWarehouse'=>false],['reasons'=>['Blocked']]] as $invalid)
    assertDepot(Depot::freeUnits($invalid+$card,0)===null,'Invalid warehouse stock');
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec('CREATE TABLE inventory_listings(company_id INT,provider TEXT,listing_key TEXT,remote_id TEXT,sku TEXT,evidence TEXT);
    CREATE TABLE application_preferences(preference_key TEXT PRIMARY KEY,preference_value TEXT,version INT,updated INT)');
$evidence=['identityVerified'=>true,'skuConfirmed'=>true,'sourceBarcode'=>'123'];
$insert=static fn(int $company,string $seller,string $sku,array $e)=>$db->run("INSERT INTO inventory_listings VALUES(?,?,'listing','id',?,?)",
    [$company,$seller,$sku,json_encode($e,JSON_THROW_ON_ERROR)]);
$insert(4,'n11','AA',$evidence);
$insert(8,'n11','AA',$evidence);
$insert(4,'n11','NO-MATCH',$evidence);
$insert(4,'idefix','AA',['sourceBarcode'=>'000']+$evidence);
$insert(4,'other','AA',$evidence);
$links=Depot::links($db,$snapshot,['n11','idefix']);
assertDepot(array_keys($links[$key])===['n11'],'Barcode, code, company and seller boundary');
assertDepot(Depot::links($db,$snapshot,['n11'],[$key])===$links,'Scoped links');
assertDepot(Depot::links($db,['company'=>8]+$snapshot,['n11'])===[],'Cross-company inventory');
assertDepot(!isset(Depot::skuIndex([$card,['sku'=>'aa']+$card])['AA']),'Duplicate product');
$insert(4,'n11','AA',$evidence);
assertDepot(!Depot::links($db,$snapshot,['n11']),'Duplicate offer');
$dir=sys_get_temp_dir().'/warehouse-'.bin2hex(random_bytes(10));
if(!mkdir($dir,0700))throw new RuntimeException('Test directory unavailable');
$cipher=DeliveryCipher::withKey(random_bytes(32));
$file=$dir.'/fiesta-parasut-inventory-v2.enc';
try{
    $inventory=new Depot($dir,$cipher);
    $project=FiestaWebOrders::PROJECT;
    $client=['company_id'=>4,'websiteSessionCompany'=>4,'role'=>'client'];
    $write=static function(array $data)use($cipher,$file){
        if(!file_put_contents($file,$cipher->seal(4,Depot::SCOPE,$data),LOCK_EX))throw new RuntimeException('Test fixture unavailable');
    };
    $write($snapshot);
    $web=$inventory->management(4,$project,$client)['mainWarehouse'];
    $portal=$inventory->listing(4,['filter'=>'all']);
    assertDepot($web['rows'][0]['quantity']===$portal['items'][0]['stockQuantity'],'Store and portal diverged');
    assertDepot(array_keys($web['rows'][0])===['sku','name','archived','quantity','review'],'Private column leak');
    assertDepot(!$inventory->management(4,'other',$client)&&!$inventory->management(4,$project,['company_id'=>1]+$client)
        &&!$inventory->management(4,$project,['role'=>'client','company_id'=>4]),'Invalid website session');
    $write(['time'=>$now-9100]+$snapshot);
    assertDepot($inventory->management(4,$project,$client)['mainWarehouse']['rows'][0]['quantity']===null&&
        $inventory->listing(4,['filter'=>'all'])['items'][0]['stockQuantity']===null,'Expired stock');
    $ledger=new PDO('sqlite::memory:');
    $ledger->exec('CREATE TABLE fiesta_parasut_orders(company_id INT,job_key TEXT,state TEXT,version INT,payload TEXT)');
    $order=str_repeat('1',24);
    $job=FiestaWebReservations::key($order);
    $db->transaction(static function()use($db,$cipher,$order){
        (new FiestaWebReservations($db,$cipher,true))->add($order,['11'=>2]);
    });
    foreach(['activation'=>['state'=>'control','checked'=>$now],$job=>['state'=>'review','hold'=>['11'=>2]]] as $id=>$state){
        $ledger->prepare('INSERT INTO fiesta_parasut_orders VALUES(4,?,?,1,?)')->execute([$id,$state['state'],
            $cipher->seal(4,'fiesta-orders:'.$id,$state+['key'=>$id,'version'=>1])]);
    }
    $site=new FiestaWebStock($db,$ledger,$cipher,$snapshot,[],[]);
    assertDepot($site->availability(['AA'])['AA'][0]===5,'Duplicate website deduction');
    $ledger->exec("UPDATE fiesta_parasut_orders SET state='issued' WHERE state='review'");
    $snapshot['rows'][$key]['quantity']=$snapshot['rows'][$key]['available']=5;
    $site=new FiestaWebStock($db,$ledger,$cipher,$snapshot,[],[]);
    assertDepot($site->availability(['AA'])['AA'][0]===5,'Invoice deducted twice');
}finally{
    if(is_file($file))unlink($file);
    rmdir($dir);
}
echo "PASS warehouse source, SKU links, session isolation, order and reservation deduplication\n";

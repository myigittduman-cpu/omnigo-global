<?php
declare(strict_types=1);
use Omnigo\{CommerceFailure,Database,DeliveryCipher,FiestaParasutCards,FiestaParasutInventory as Catalog,FiestaParasutOrderFlow as Flow,FiestaParasutTrial,InventorySchema};
require dirname(__DIR__).'/bootstrap.php';

function verifyPlan(bool $ok):void{if(!$ok)throw new RuntimeException('Fiesta projection failed.');}
function blockedPlan(Closure $fn):void{
    try{$fn();}catch(CommerceFailure){return;}
    throw new RuntimeException('Unsafe projection accepted.');
}
$page=static fn(array $rows)=>[['page'=>1,'pages'=>1,'total'=>count($rows),'rows'=>$rows]];
$locations=$page([['id'=>'7','archived'=>false,'name'=>'Ana Depo','primary'=>true],['id'=>'9','archived'=>false,'name'=>'Şube','primary'=>false]]);
$products=$levels=[];
foreach(['TEST-A','TEST-C','FA113430046','TEST-D','TEST-D','TEST-F','','TEST-H','FA40109235'] as $i=>$sku){
    $id=(string)($i+11);
    $products[]=['id'=>$id,'name'=>'Demo '.$i,'code'=>$sku,'barcode'=>'','tracked'=>true,'archived'=>false,'vat'=>20];
    if($i!==5)$levels[]=['product'=>$id,'warehouse'=>'7','quantity'=>[5,-1,4,2,-1,null,1,2,5][$i],'id'=>(string)($i+400)];
}
$now=time();
$snapshot=Catalog::build($page($products),$page($levels),$locations,$now);
$cards=array_column($snapshot['rows'],null,'parasutId');
verifyPlan(count($cards)===9&&$cards[11]['quantity']===5&&$cards[16]['quantity']===null);
foreach([12,13,14,15,16,17,19] as $i)verifyPlan($cards[$i]['available']===0);
blockedPlan(fn()=>Catalog::build([],$page($levels),$locations,$now));
blockedPlan(fn()=>Catalog::build($page($products),$page($levels),$page([$locations[0]['rows'][1]]),$now));
blockedPlan(fn()=>Catalog::build($page($products),$page(array_merge($levels,[['id'=>'910']+$levels[0]])),$locations,$now));
blockedPlan(fn()=>Catalog::build($page($products),$page([['warehouse'=>'9']+$levels[0]]),$locations,$now));
blockedPlan(fn()=>Catalog::build([['total'=>10]+$page($products)[0]],$page($levels),$locations,$now));
$archived=['id'=>'20','name'=>'Old product','code'=>'EXTRA-A','barcode'=>'','tracked'=>true,'archived'=>true,'vat'=>20];
$extra=['product'=>'20','warehouse'=>'7','quantity'=>7,'id'=>'508','card'=>$archived];
$merged=Catalog::build($page($products),$page([...$levels,$extra]),$locations,$now);
verifyPlan($merged['stats']['total']===10&&$merged['stats']['archived']===1&&$merged['stats']['archivedUnits']===7);
$fromWarehouse=array_column($merged['rows'],null,'parasutId');
verifyPlan($fromWarehouse[20]['inWarehouse']&&$fromWarehouse[20]['archived']&&$fromWarehouse[20]['quantity']===7&&$fromWarehouse[20]['available']===0);
verifyPlan(!$fromWarehouse[16]['inWarehouse']&&$merged['stats']['unlistedLevels']===0);
blockedPlan(fn()=>Catalog::build($page($products),$page([...$levels,['card'=>null]+$extra]),$locations,$now));
blockedPlan(fn()=>Catalog::build($page($products),$page([...$levels,['product'=>'200']+$extra]),$locations,$now));

$line=static fn(string $id,int $qty)=>['parasutId'=>$id,'sku'=>$cards[$id]['sku'],'quantity'=>$qty,'grossCents'=>12000*$qty];
$order=static fn(string $ref,array $products)=>['company'=>4,'externalId'=>$ref,'paid'=>true,'confirmed'=>true,'products'=>$products,
    'createdAt'=>'2026-12-26','grossCents'=>array_sum(array_column($products,'grossCents'))];
$flow=new Flow($snapshot);
$first=$order('A',[$line('11',2)]);
$receive=static fn(string $channel,array $o)=>$flow->receive($channel,$o,'99','2026-12-27');
blockedPlan(fn()=>$receive('website',['paid'=>false]+$first));
blockedPlan(fn()=>$receive('n11',['company'=>1]+$first));
blockedPlan(fn()=>$receive('n11',$order('X',[$line('11',1),$line('18',3)])));
blockedPlan(fn()=>$receive('n11',$order('X',[$line('11',3),$line('11',3)])));
blockedPlan(fn()=>$receive('n11',$order('X',[$line('13',1)])));
verifyPlan($flow->available('11')===5);
$a=$receive('website',$first);
verifyPlan($receive('website',$first)===$a&&$flow->available('11')===3);
blockedPlan(fn()=>$receive('website',$order('A',[$line('11',1)])));
verifyPlan($flow->order($a)['draft']['data']['relationships']['details']['data'][0]['attributes']['unit_price']==='100.0000');
$b=$receive('n11',$order('A',[$line('11',3)]));
verifyPlan($a!==$b&&$flow->available('11')===0);
blockedPlan(fn()=>$receive('omnigo',$order('R',[$line('11',1)])));
$flow->cancel($b);$flow->cancel($b);
verifyPlan($flow->available('11')===3);
$flow->staged($a,'D1');
$doc=['company'=>4,'invoice'=>'D1','source'=>'website','order'=>'A','type'=>'e_invoice','lines'=>[11=>2],
    'total'=>24000,'warehouse'=>'7','status'=>'finalized','cancelled'=>false,'returned'=>false];
$movement=['invoice'=>'D1','delta'=>-2,'product'=>'11','warehouse'=>'7','quantity'=>3];
$listings=[];
foreach(Flow::CHANNELS as $provider)$listings[]=['company_id'=>4,'product_key'=>$cards[11]['key'],'provider'=>$provider,'listing_key'=>'DEMO-'.$provider];
$deliver=static fn(array $d,array $m)=>$flow->settle($a,$d,[11=>$m],[11=>$listings]);
blockedPlan(fn()=>$deliver($doc,$movement));
blockedPlan(fn()=>$flow->approve($a,0,'D1','e_invoice'));
$flow->approve($a,8,'D1','e_invoice');
foreach([['status'=>'draft'],['company'=>8],['lines'=>[11=>1]],['cancelled'=>true],['returned'=>true],['source'=>'n11'],['total'=>23000]] as $invalid)
    blockedPlan(fn()=>$deliver($invalid+$doc,$movement));
foreach([['quantity'=>5],['warehouse'=>'9'],['product'=>'18'],['delta'=>-1],['invoice'=>'D2']] as $invalid)
    blockedPlan(fn()=>$deliver($doc,$invalid+$movement));
verifyPlan(!$flow->export()['outbox']&&$flow->available('11')===3);
$targets=$deliver($doc,$movement);
verifyPlan(count($targets)===13&&array_unique(array_column($targets,'quantity'))===[3]);
verifyPlan($deliver($doc,$movement)===$targets&&$flow->available('11')===3&&count($flow->export()['outbox'])===13);
blockedPlan(fn()=>$flow->cancel($a));

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->run('CREATE TABLE companies(id INTEGER PRIMARY KEY,name TEXT)');
$db->run("INSERT INTO companies VALUES(4,'Test'),(1,'Other')");
$db->run('CREATE TABLE application_preferences(preference_key TEXT PRIMARY KEY,preference_value TEXT,version INTEGER,updated INTEGER)');
$db->run('CREATE TABLE marketplace_stock_requests(company_id INTEGER,state TEXT,lease_until INTEGER)');
$db->run('CREATE TABLE marketplace_listing_transfers(company_id INTEGER,done INTEGER)');
InventorySchema::install($db);
foreach([1,4] as $company){
    $db->run("INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,updated) VALUES(?,'old','Old','TEST-A','','','')",[$company]);
    $db->run("INSERT INTO inventory_marketplace_stock_sync VALUES(?,'old','rev','test',-1,1,1,1,NULL)",[$company]);
}
$cipher=DeliveryCipher::withKey(random_bytes(32));
$svc=new FiestaParasutCards($db,$cipher);
$bad=$snapshot;$bad['rows'][array_key_first($bad['rows'])]['sku']=str_repeat('z',200);
blockedPlan(fn()=>$svc->synchronize($bad,true));
verifyPlan(count($db->all('SELECT * FROM inventory_marketplace_stock_sync'))===2);
$state=$svc->synchronize($snapshot,true);
verifyPlan($state['active']===9&&$state['archived']===1&&$state['new']===9&&$state['archivedQueue']===1&&$state['movements']===8);
verifyPlan(count($db->all('SELECT * FROM inventory_marketplace_stock_sync WHERE company_id=1'))===1);
verifyPlan($svc->synchronize($snapshot)['new']===0&&$svc->synchronize($snapshot)['movements']===0);
foreach(Flow::CHANNELS as $i=>$provider){
    $actor=$i+1;
    $run=static fn(string $step,int $version,array $extra=[])=>(new FiestaParasutTrial($db,$cipher,$snapshot))->handle($actor,compact('step','version')+$extra);
    $create=['product'=>'11','quantity'=>2,'source'=>$provider];
    verifyPlan(count($run('status',0)['sources'])===13);
    verifyPlan($run('create',0,$create)['item']['held']===2);
    blockedPlan(fn()=>$run('create',0,$create));
    blockedPlan(fn()=>$run('settle',1));
    verifyPlan($run('cancel',1)['item']['available']===5);
    verifyPlan($run('create',2,$create)['item']['available']===3);
    verifyPlan($run('approve',3,['type'=>$i%2?'e_invoice':'e_archive'])['item']['balance']===5);
    $result=$run('settle',4)['item'];
    verifyPlan($result['available']===3&&$result['held']===0&&count($result['targets'])===13);
    verifyPlan($run('status',0)['item']===$result);
}
verifyPlan((int)$db->one('SELECT COUNT(*) n FROM inventory_ledger')['n']===8);
echo "Fiesta: native archive and rollback, isolated trial for 11 marketplaces, website and Omnigo, holds, cancellation, approvals and replay passed.\n";

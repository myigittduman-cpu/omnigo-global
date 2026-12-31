<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{CommerceConnectionHealth,CommerceFailure,Database,FiestaParasutHistory as History,
    FiestaParasutInventory,FiestaWebHealth as Health,FiestaWebOrders,HttpError,ReportingRoutes,Security,WebsiteSchema};

function checkHealth(bool $passed,string $reason):void
{
    if(!$passed)throw new RuntimeException($reason);
}
function denyHealth(int $status,callable $action):void
{
    try{$action();}catch(HttpError $e){
        checkHealth($e->getCode()===$status,'Unexpected HTTP status '.$e->getCode());
        return;
    }
    throw new RuntimeException('Missing HTTP '.$status);
}
function privateHealth(array $data):void
{
    checkHealth(!str_contains(json_encode($data,JSON_THROW_ON_ERROR),'PRIVATE'),'Private field in health response');
}

// Simulate the optional storefront module without opening a real inbox.
final class FixtureWebsiteInbox
{
    public function __construct(private int $company,private string $project){}
    public function report(string $type):array
    {
        checkHealth($this->company===4&&$this->project===FiestaWebOrders::PROJECT&&$type==='requests','Inbox scope');
        return ['inbox'=>[['email'=>'PRIVATE','message'=>'PRIVATE']]];
    }
}
class_alias(FixtureWebsiteInbox::class,Omnigo\WebsiteAudience::class);

$db=new Database(['dsn'=>'sqlite::memory:']);
$schema=file_get_contents(__DIR__.'/schema.sqlite.sql');
if($schema===false)throw new RuntimeException('Missing SQLite test schema');
$db->pdo->exec($schema);
$db->run("INSERT INTO companies VALUES(2,'Other'),(4,'Fixture')");
WebsiteSchema::install($db);
$health=new Health($db);
$history=new History($db);
$commerce=new CommerceConnectionHealth($db,null);
$site=FiestaWebOrders::PROJECT;
$other=str_repeat('b',32);
$project=static function(int $company,string $key,array $published)use($db):void{
    $db->run('INSERT INTO website_projects(project_key,company_id,payload,published_payload,published_version,domain_token,created,updated) VALUES(?,?,?,?,1,?,?,?)',
        [$key,$company,'{"catalog":[]}',json_encode($published,JSON_THROW_ON_ERROR),str_repeat('d',48),gmdate('c'),gmdate('c')]);
};
checkHealth($health->report(4)===null&&$health->accounting(4)===[],'Unlinked project');
denyHealth(404,fn()=>$history->listing(4,['resource'=>'local']));
$project(2,$other,['catalog'=>[]]);
$project(4,$site,['catalog'=>[['key'=>'a','sku'=>'PRIVATE'],['key'=>'b']],'modules'=>['requests'=>true]]);
checkHealth($health->report(2)===null&&$health->accounting(2)===[],'Other store hidden');
checkHealth(!array_column($commerce->read(2,false),'evidence'),'Other store received provider evidence');
checkHealth($health->accounting(4)===[],'Unverified merchant received evidence');
denyHealth(404,fn()=>$history->listing(4,['resource'=>'local']));
$empty=$health->report(4);
checkHealth($empty['sourceState']==='ready'&&$empty['orderCount']===0&&$empty['cancelled']===0&&$empty['returned']===0,'Empty data is available');
foreach([[$site,'paid'],[$site,'cancelled'],[$site,'returned'],[$site,'cancelled'],[$other,'returned']] as $i=>[$key,$status]){
    $db->run('INSERT INTO website_orders(project_key,order_key,request_id,request_hash,method,status,total_cents,payload,created,updated) VALUES(?,?,?,?,?,?,?,?,?,?)',
        [$key,str_pad((string)$i,24,'0'),str_pad((string)$i,32,'0'),str_repeat('a',64),'transfer',$status,928114,'PRIVATE',gmdate('c'),gmdate('c')]);
}
$changes=fn()=>$db->one('SELECT total_changes() AS n')['n'];
$before=$changes();
$report=$health->report(4);
checkHealth($before===$changes()&&$report['shared']===true&&$report['orderCount']===4&&$report['cancelled']===2&&$report['returned']===1,'Scoped read-only order counters');
checkHealth($report['catalog']===['state'=>'ready','products'=>2]&&$report['questions']===['state'=>'ready','count'=>1],'Published catalog and requests');
checkHealth($report['stock']===['state'=>'unavailable']&&$report['payouts']===['state'=>'unavailable'],'Unknown sources');
privateHealth($report);
checkHealth(!str_contains(json_encode($report,JSON_THROW_ON_ERROR),'928114'),'Financial details in website status');
$db->run('UPDATE website_projects SET published_payload=? WHERE project_key=?',
    ['{"catalog":[{"key":"a"},{"key":"a"}],"modules":{"requests":true,"maintenance":true}}',$site]);
$unhealthy=$health->report(4);
checkHealth($unhealthy['catalog']['state']==='unavailable'&&$unhealthy['questions']['state']==='disabled'&&$unhealthy['orderCount']===4,'Partial availability');

$now=1798634000;
$snapshot=['company'=>4,'time'=>$now,'stats'=>['total'=>3],'rows'=>[
    'a'=>['sku'=>'PRIVATE','quantity'=>0,'archived'=>false],
    'b'=>['sku'=>'B','quantity'=>null,'archived'=>false],
    'c'=>['sku'=>'C','quantity'=>5,'archived'=>true],
]];
$cards=[['product_key'=>'a','sku'=>'PRIVATE','quantity'=>'0'],['product_key'=>'b','sku'=>'B','quantity'=>null],['product_key'=>'c','sku'=>'C','quantity'=>5]];
$stock=Health::compareStock($snapshot,$cards,$now);
checkHealth($stock===['state'=>'ready','active'=>2,'archived'=>1,'missing'=>1,'checkedAt'=>$now,'differences'=>0],'Stock counts and missing vs zero');
privateHealth($stock);
checkHealth(Health::compareStock($snapshot,$cards,$now+FiestaParasutInventory::INTERVAL+1801)['state']==='stale','Stale warehouse');
foreach([['company'=>2],['time'=>$now+61],['stats'=>['total'=>4]],['rows'=>[]]] as $broken){
    checkHealth(Health::compareStock($broken+$snapshot,$cards,$now)===['state'=>'unavailable'],'Invalid warehouse snapshot');
}
foreach([array_slice($cards,0,2),[1=>['quantity'=>0]+$cards[1]]+$cards,[0=>['sku'=>'X']+$cards[0]]+$cards] as $changed){
    $diff=Health::compareStock($snapshot,$changed,$now);
    checkHealth($diff['state']==='mismatch'&&$diff['differences']===1,'Card quantity, identity or membership mismatch');
}

// Prove route restrictions before attempting any provider operation.
$route=new ReportingRoutes($db,new Security($db,[]));
$path='/api/admin/fiesta-history';
$_GET=['company'=>'4','resource'=>'local'];
$admin=['id'=>1,'role'=>'admin'];
denyHealth(403,fn()=>$route->handle($path,'GET',['role'=>'client','company_id'=>4]));
denyHealth(403,fn()=>$route->handle($path,'GET',['websiteOnly'=>true]+$admin));
denyHealth(405,fn()=>$route->handle($path,'POST',$admin));
$db->run("UPDATE companies SET name='FIESTA ANKASTRE' WHERE id=4");
// Never inspect existing provider files. Exercise the empty-storage case in an isolated checkout.
$storage=dirname(__DIR__).'/storage/';
if(!is_file($storage.'website-paytr-'.$site.'.enc')&&!is_file($storage.'fiesta-parasut-inventory-v2.enc')){
    $evidence=array_column($commerce->read(4,false),'evidence','provider');
    checkHealth($evidence===['parasut'=>['state'=>'unavailable'],'paytr'=>['state'=>'unavailable'],'iyzico'=>['state'=>'disabled']],'Provider evidence without local records');
}
denyHealth(404,fn()=>$history->listing(2,['resource'=>'local']));
foreach([[],['resource'=>'secret'],['resource'=>'local','page'=>'0'],['resource'=>'local','page'=>'10001'],
    ['resource'=>'local','archived'=>'1'],['resource'=>'movements','archived'=>'1'],['resource'=>'purchases','archived'=>'1'],['resource'=>'local','archived'=>'true']] as $query){
    denyHealth(400,fn()=>$history->listing(4,$query));
}
$db->run('CREATE TABLE inventory_products(company_id INTEGER,product_key TEXT,sku TEXT)');
$db->run('CREATE TABLE inventory_ledger(company_id INTEGER,event_key INTEGER,product_key TEXT,kind TEXT,delta INTEGER,quantity_after INTEGER,created TEXT,note TEXT)');
$db->run("INSERT INTO inventory_products VALUES(2,'key','PRIVATE'),(4,'key','F-1')");
checkHealth($history->listing(4,['resource'=>'local'])['rows']===[],'Empty ledger');
foreach(range(1,28) as $index){
    $db->run('INSERT INTO inventory_ledger VALUES(?,?,?,?,?,?,?,?)',
        [$index===28?2:4,$index,'key',$index===27?'manual':'parasut_snapshot',-1,$index,'2026-12-30','PRIVATE']);
}
$before=$changes();
$first=$history->listing(4,['resource'=>'local']);
$second=$history->listing(4,['resource'=>'local','page'=>'2']);
checkHealth($before===$changes()&&$first['total']===26&&$first['pages']===2&&count($first['rows'])===25&&$first['rows'][0]['after']===26,'Scoped, stable local ledger');
checkHealth($second['rows']===[['date'=>'2026-12-30','sku'=>'F-1','quantity'=>-1,'after'=>1]],'Second ledger page');
privateHealth($first);

$payment=['date'=>'2026-12-20','currency'=>'TRY','amountCents'=>500,'bank'=>'PRIVATE'];
$invoice=['number'=>'F-1','archived'=>true,'contact'=>'PRIVATE','totalCents'=>700,'payments'=>[$payment]];
$invoice['companyName']='Örnek Ticaret A.Ş.';
$page=['resource'=>'sales','page'=>1,'pages'=>1,'total'=>1,'rows'=>[$invoice],'token'=>'PRIVATE'];
foreach(['sales','purchases','offers'] as $resource){
    $data=History::project($resource,1,true,['resource'=>$resource]+$page);
    privateHealth($data);
    checkHealth($data['rows'][0]['payments'][0]['amountCents']===500&&$data['rows'][0]['totalCents']===700,'Invoice and payment projection');
    checkHealth($data['rows'][0]['companyName']==='Örnek Ticaret A.Ş.','Company projection');
}
foreach(['sales','offers','purchases'] as $resource){
    $person=['partyStatus'=>'person','companyName'=>'PRIVATE']+$invoice;
    $result=History::project($resource,1,true,['resource'=>$resource,'rows'=>[$person]]+$page)['rows'][0];
    privateHealth($result);
    checkHealth($result['companyName']===null&&$result['individual']===true,'Individual without private name');
    $issuer=History::project($resource,1,true,['resource'=>$resource,'rows'=>[['partyStatus'=>'issuer']+$invoice]]+$page)['rows'][0];
    checkHealth($issuer['companyName']===($resource==='purchases'?$invoice['companyName']:null),'Issuer only on purchases');
}
foreach([null,42,['PRIVATE'],'<PRIVATE>',str_repeat('a',201),'12345','Firma +90 (000) 123 45 67','www.example.com'] as $invalidName){
    $response=History::project('sales',1,true,['rows'=>[['companyName'=>$invalidName]+$invoice]]+$page);
    checkHealth($response['rows'][0]['companyName']===null,'Invalid company name');
}
$movement=['sku'=>'F-1','direction'=>'out','quantity'=>2,'mainWarehouse'=>true,'customer'=>'PRIVATE','payments'=>[$payment]];
$stockMoves=History::project('movements',1,false,['resource'=>'movements','rows'=>[$movement]]+$page);
privateHealth($stockMoves);
checkHealth(!isset($stockMoves['rows'][0]['payments'])&&$stockMoves['rows'][0]['quantity']===2,'Movement projection');
foreach([['resource'=>'offers'],['page'=>2],['total'=>0],['pages'=>0],['rows'=>[]],['rows'=>[['archived'=>false]+$invoice]],
    ['rows'=>[['number'=>['PRIVATE']]+$invoice]],['rows'=>[['payments'=>array_fill(0,26,$payment)]+$invoice]],
    ['rows'=>[['payments'=>[['amountCents'=>['PRIVATE']]]]+$invoice]],['rows'=>array_fill(0,26,$invoice),'total'=>26]] as $invalid){
    try{History::project('sales',1,true,$invalid+$page);throw new RuntimeException('Invalid history accepted');}
    catch(CommerceFailure){}
}
echo "Fiesta website health and history tests passed\n";

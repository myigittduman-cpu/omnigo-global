<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,VizyonaWebStore};

function expectWeb(bool $ok,string $message):void
{
    if(!$ok)throw new RuntimeException($message);
}

function rejectWeb(callable $call,string $exception):void
{
    try{$call();}catch(Throwable $error){
        if($error instanceof $exception)return;
        throw $error;
    }
    throw new RuntimeException('Expected rejection: '.$exception);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$schema=file_get_contents(__DIR__.'/schema.sqlite.sql');
if($schema===false)throw new RuntimeException('Missing SQLite fixture.');
$db->pdo->exec($schema);
$db->run("INSERT INTO companies VALUES(1,'VİZYONA'),(2,'Other'),(3,'Vizyona Beyaz Eşya')");
$db->run("INSERT INTO application_preferences VALUES('stock_owner:entegra:1','1',1,1)");
$db->run("INSERT INTO records VALUES(1,1,'order_n11','{}',1,'2026-01-01')");
$before=$db->all('SELECT * FROM records');
$store=new VizyonaWebStore($db);
$empty=['checkedAt'=>0,'rows'=>[]];
expectWeb($store->list(1)===$empty,'Uninitialized snapshot');
$order=['externalId'=>'001','orderNo'=>'W001','date'=>'2026-12-29T11:30:00+03:00','totalCents'=>12345,
    'status'=>'pending','items'=>[['sku'=>'ST-1','name'=>'Ürün','quantity'=>1]]];
$untrusted=$order+['buyer'=>'discard','phone'=>'discard'];
$untrusted['items'][0]['address']='discard';
foreach([2,3] as $id)rejectWeb(fn()=>$store->save($id,[$order],1),DomainException::class);
expectWeb($store->save(1,[$untrusted,$untrusted],1)===['inserted'=>1,'updated'=>0,'unchanged'=>0],'Deduplicate');
expectWeb($store->list(1)===['checkedAt'=>1,'rows'=>[$order]],'Normalize and whitelist');
expectWeb(!str_contains($db->one("SELECT preference_value FROM application_preferences WHERE preference_key='vizyona_web_orders:1'")['preference_value'],'discard'),'Do not persist extra properties');
expectWeb($store->list(2)===$empty&&$store->list(3)===$empty,'Tenant isolation');
expectWeb($store->save(1,[$order],1)['unchanged']===1,'Same snapshot retry');
expectWeb($store->save(1,[$order],2)['unchanged']===1&&$store->list(1)['checkedAt']===2,'Freshness without duplicate');
$approved=array_replace($order,['status'=>'approved']);
$second=['externalId'=>'1','orderNo'=>'W002']+$order;
expectWeb($store->save(1,[$approved,$second],3)===['inserted'=>1,'updated'=>1,'unchanged'=>0],'Distinct string IDs and status change');
rejectWeb(fn()=>$store->save(1,[$order],2),DomainException::class);
rejectWeb(fn()=>$store->save(1,[$approved,$order],4),InvalidArgumentException::class);
rejectWeb(fn()=>$store->save(1,[$order,['date'=>'2026-02-31T00:00:00Z']+$second],4),InvalidArgumentException::class);
expectWeb($store->list(1)===['checkedAt'=>3,'rows'=>[$approved,$second]],'Reject invalid batches atomically');
$store->save(1,[$second],4);
expectWeb($store->list(1)['rows']===[$second],'Hide expired orders');
$history=$store->list(1,[])['rows'];
expectWeb(count($history)===2&&array_column($history,'archived','orderNo')===['W001'=>true,'W002'=>false],'Retain older orders');
expectWeb(array_column($store->list(1,['001'])['rows'],'orderNo')===['W002'],'Exclude test order from history');
expectWeb($store->list(2,[])===$empty,'Isolate archives');
$store->save(1,[],5);
expectWeb(count($store->list(1,[])['rows'])===2,'Empty feed preserves history');
expectWeb($store->list(1)===['checkedAt'=>5,'rows'=>[]],'Valid empty feed');
expectWeb($store->save(1,[$approved,$second],6)['unchanged']===2,'Keep omitted orders unchanged');
expectWeb($db->all('SELECT * FROM records')===$before,'No marketplace writes');
expectWeb($db->one("SELECT version FROM application_preferences WHERE preference_key='stock_owner:entegra:1'")['version']===1,'Stock ownership intact');
$seed=[['externalId'=>'099','orderNo'=>'099','status'=>'returned']+$order,$order];
$db->run("INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,?)",['vizyona_web_history:1',json_encode($seed,JSON_THROW_ON_ERROR),42]);
$all=$store->list(1,[]);
expectWeb($all['checkedAt']===6&&$all['archivedAt']===42&&count($all['rows'])===3,'Seed does not refresh XML or duplicate orders');
expectWeb($all['rows'][0]['status']==='approved'&&$all['rows'][2]['status']==='returned','Live takes priority, preserve returns');
expectWeb(count($store->list(1)['rows'])===2,'No seed in daily snapshot');
$totals=VizyonaWebStore::summary($all,'2026-12-30',true);
expectWeb($totals['count']===0&&$totals['monthCount']===1&&$totals['monthTotalCents']===12345,'Ignore pending, returned, prior month');
$hidden=VizyonaWebStore::summary($all,'2026-12-29',false);
expectWeb($hidden['count']===1&&$hidden['totalCents']===null&&$hidden['monthTotalCents']===null,'No amounts without permission');
$db->run("UPDATE companies SET name='Other' WHERE id=1");
expectWeb($store->list(1)===$empty,'Changed tenant name');
rejectWeb(fn()=>$store->save(1,[$order],7),DomainException::class);
$db->run("UPDATE companies SET name='Vizyona' WHERE id=1");
$db->run("UPDATE application_preferences SET preference_value='broken' WHERE preference_key='vizyona_web_orders:1'");
rejectWeb(fn()=>$store->save(1,[],7),RuntimeException::class);
expectWeb(!$db->pdo->inTransaction(),'Rollback corrupted snapshot');
echo "Vizyona web store OK\n";

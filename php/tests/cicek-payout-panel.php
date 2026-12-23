<?php
declare(strict_types=1);
use Omnigo\{CicekPayoutPanel as Panel,Database,DirectMarketplaceStore,FinanceSchema,FinanceStore,HttpError};

require dirname(__DIR__).'/bootstrap.php';

function verify(bool $ok): void
{
    if (!$ok) throw new RuntimeException('Unexpected panel result at line '.debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS,1)[0]['line']);
}
function reject(callable $action): void
{
    try { $action(); } catch (HttpError) { return; }
    throw new RuntimeException('Invalid panel request accepted.');
}

$key=tempnam(sys_get_temp_dir(),'cicek-panel-');
if (!$key) throw new RuntimeException('Temporary key unavailable.');
try {
    verify(file_put_contents($key,random_bytes(32))===32);
    $db=new Database(['dsn'=>'sqlite::memory:']);
    $schema=file_get_contents(__DIR__.'/schema.sqlite.sql');
    if (!$schema) throw new RuntimeException('Missing test schema.');
    $db->pdo->exec($schema);
    FinanceSchema::install($db);
    $db->run("INSERT INTO companies VALUES(4,'FIESTA ANKASTRE'),(5,'OTHER')");
    $db->run("INSERT INTO users VALUES(1,'test@example.test','Test','-', 'admin',NULL)");
    $store=new DirectMarketplaceStore($db,$key);
    $save=static fn(int $version,array $fields)=>$store->save(4,'ciceksepeti',$version,$fields,['id'=>1],'fixture');
    $save(0,['sellerId'=>'123','apiKey'=>bin2hex(random_bytes(16)),'environment'=>'production']);
    $token=bin2hex(random_bytes(32));
    $headers=['HTTPS'=>'on','REMOTE_ADDR'=>'192.0.2.1','HTTP_X_OMNIGO_CICEK'=>$token];
    $policy=['companyId'=>4,'digest'=>hash('sha256',$token),'address'=>'192.0.2.1','connection'=>'direct:1'];
    foreach ([['HTTPS'=>'off'],['REMOTE_ADDR'=>'192.0.2.2'],['HTTP_X_OMNIGO_CICEK'=>bin2hex(random_bytes(32))]] as $bad) {
        verify(Panel::scope($bad+$headers,$policy)===null);
    }
    foreach ([['companyId'=>5],['connection'=>'1:1'],['extra'=>true]] as $bad) verify(Panel::scope($headers,$bad+$policy)===null);
    $scope=Panel::scope($headers,$policy);
    $run=static fn(array $input,array $override=[])=>Panel::dispatch($db,$store,$override+$scope,$input);
    $config=$run(['mode'=>'config']);
    verify($config===['store'=>'fiesta','identity'=>'123','connection'=>'direct:1']);
    reject(fn()=>$run(['mode'=>'config'],['companyId'=>5]));
    reject(fn()=>$run(['mode'=>'config'],['connection'=>'direct:2']));
    $day=(new DateTimeImmutable('tomorrow',new DateTimeZone('Europe/Istanbul')))->format('Y-m-d');
    $row=(object)['date'=>$day,'amountCents'=>12500];
    $input=$config+['rows'=>[$row],'observedAt'=>time()-10];
    foreach ([['identity'=>'999'],['connection'=>'direct:2'],['store'=>'other'],['observedAt'=>time()-500],
        ['observedAt'=>time()+20],['rows'=>[$row,$row]],['rows'=>[(object)['date'=>$day,'amountCents'=>0]]],
        ['rows'=>[(object)['date'=>'2001-01-01','amountCents'=>1]]],['rows'=>[(object)['date'=>$day,'amountCents'=>1,'extra'=>1]]]] as $bad) {
        reject(fn()=>$run($bad+$input));
    }
    $health=static fn()=>Panel::health($db,4,$store);
    $upcoming=static fn()=>Panel::upcoming($db,4,['Çiçeksepeti'],$day,$store);
    verify($health()===null);
    verify($run(['rows'=>[],'observedAt'=>$input['observedAt']-1]+$input)===['accepted'=>true,'count'=>0]);
    verify($health()['status']==='no_records' && !$upcoming());
    verify($run($input)===['accepted'=>true,'count'=>1]);
    reject(fn()=>$run($input));
    verify($health()['status']==='ready' && $upcoming()[0]['amountCents']===12500);
    verify(!Panel::upcoming($db,5,['Çiçeksepeti'],$day,$store) && Panel::health($db,5,$store)===null);
    verify(!Panel::upcoming($db,4,['n11'],$day,$store));
    $run(['rows'=>[],'observedAt'=>time()-5]+$input);
    verify($health()['status']==='no_records' && $upcoming()[0]['observedAt']===$input['observedAt']);
    $finance=new FinanceStore($db);
    $before=$finance->state(4,'cicek_panel');
    $state=json_decode($before['payload'],true,12,JSON_THROW_ON_ERROR);
    $state['checkedAt']=$state['published']['observedAt']=time()-8000;
    $finance->writeState(4,'cicek_panel',$state,$before);
    verify($health()['status']==='probe' && !$upcoming());
    $db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(4,'channels',?,?)",
        [json_encode(['name'=>'Çiçeksepeti','status'=>'inactive'],JSON_THROW_ON_ERROR),gmdate('c')]);
    reject(fn()=>$run(['mode'=>'config']));
    $db->run("UPDATE records SET payload=? WHERE company_id=4 AND kind='channels'",
        [json_encode(['name'=>'Çiçeksepeti','status'=>'active'],JSON_THROW_ON_ERROR)]);
    verify($run(['mode'=>'config'])===$config);
    $save(1,['environment'=>'sandbox']);
    reject(fn()=>$run(['mode'=>'config'],['connection'=>'direct:2']));
    $save(2,['environment'=>'production','hidden'=>true]);
    reject(fn()=>$run(['mode'=>'config'],['connection'=>'direct:3']));
    $save(3,['hidden'=>false]);
    reject(fn()=>$run(['mode'=>'config']));
    verify($health()===null);
    echo "Cicek panel validation, isolation, freshness and retention passed.\n";
} finally {
    if (is_file($key)) unlink($key);
}

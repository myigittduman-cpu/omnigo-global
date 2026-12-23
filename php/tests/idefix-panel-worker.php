<?php
declare(strict_types=1);
use Omnigo\{Database,FinanceSchema,FinanceStore,HttpError,IdefixPanelWorker,IntegrationVault,Repository,UpcomingPayoutAdapter,UpcomingPayoutStore};

require dirname(__DIR__).'/bootstrap.php';

function verify(bool $ok): void
{
    if (!$ok) throw new RuntimeException('Unexpected Idefix worker result.');
}
function reject(callable $action): void
{
    try { $action(); } catch (HttpError) { return; }
    throw new RuntimeException('Invalid request accepted.');
}
$key=tempnam(sys_get_temp_dir(),'idefix-worker-');
if (!$key) throw new RuntimeException('Temporary key unavailable.');
try {
    verify(file_put_contents($key,random_bytes(32))===32);
    $db=new Database(['dsn'=>'sqlite::memory:']);
    $schema=file_get_contents(__DIR__.'/schema.sqlite.sql');
    if (!$schema) throw new RuntimeException('Missing test schema.');
    $db->pdo->exec($schema);
    FinanceSchema::install($db);
    $vault=new IntegrationVault($db,$key);
    $repo=new Repository($db);
    $finance=new FinanceStore($db);
    $ids=$policy=$headers=[];
    foreach (['fiesta'=>'FIESTA ANKASTRE','terzioglu'=>'TERZİOĞLU SHOP','vizyona'=>'VİZYONA'] as $store=>$name) {
        $id=$ids[$store]=$repo->createCompany($name,['idefix']);
        $vault->save($id,['enabled'=>true,'vendorId'=>(string)(100+$id)],'idefix');
        $token=bin2hex(random_bytes(32));
        $headers[$store]=['HTTPS'=>'on','REMOTE_ADDR'=>'192.0.2.1','HTTP_X_OMNIGO_IDEFIX'=>$token];
        $policy['stores'][$store]=['address'=>'192.0.2.1','digest'=>hash('sha256',$token),'companyId'=>$id,
            'connection'=>(new UpcomingPayoutStore($db))->connection($id,'idefix')];
    }
    $server=$headers['fiesta'];
    foreach ([['HTTPS'=>'off'],['REMOTE_ADDR'=>'192.0.2.2'],['HTTP_X_OMNIGO_IDEFIX'=>''],['HTTP_X_OMNIGO_IDEFIX'=>bin2hex(random_bytes(32))]] as $bad) {
        verify(IdefixPanelWorker::scope($bad+$server,$policy)===null);
    }
    foreach (['digest','connection','companyId'] as $field) {
        $invalid=$policy;
        $invalid['stores']['vizyona'][$field]=$policy['stores']['fiesta'][$field];
        verify(IdefixPanelWorker::scope($server,$invalid)===null);
    }
    $day=(new DateTimeImmutable('tomorrow',new DateTimeZone('Europe/Istanbul')))->format('Y-m-d');
    $state=UpcomingPayoutAdapter::stateKey('idefix');
    foreach ($ids as $store=>$id) {
        $scope=IdefixPanelWorker::scope($headers[$store],$policy);
        verify($scope['companyId']===$id);
        $dispatch=static fn(array $input)=>IdefixPanelWorker::dispatch($db,$vault,$scope,$input);
        $config=$dispatch(['mode'=>'config']);
        verify($config===['store'=>$store,'identity'=>(string)(100+$id),'connection'=>$scope['connection']]);
        $row=(object)['date'=>$day,'amountCents'=>1300+$id];
        $input=$config+['observedAt'=>time()-5,'rows'=>[$row]];
        foreach ([['rows'=>[]],['rows'=>[$row,$row]],['rows'=>[(object)['date'=>$day,'amountCents'=>0]]],
            ['rows'=>[(object)['date'=>$day,'amountCents'=>200,'other'=>true]]],['identity'=>'other'],['companyId'=>$id],['store'=>'different'],
            ['connection'=>'9:9'],['observedAt'=>time()-500],['observedAt'=>time()+30]] as $bad) reject(fn()=>$dispatch($bad+$input));
        reject(fn()=>IdefixPanelWorker::dispatch($db,$vault,['companyId'=>$id+1]+$scope,['mode'=>'config']));
        verify(!$finance->state($id,$state));
        verify($dispatch($input)===['accepted'=>true,'count'=>1]);
        reject(fn()=>$dispatch($input));
        reject(fn()=>$dispatch(['observedAt'=>time()-60]+$input));
        $saved=json_decode($finance->state($id,$state)['payload'],true,16,JSON_THROW_ON_ERROR);
        verify($saved['published']['days']===[$day=>1300+$id]);
        verify(!$finance->state($id,UpcomingPayoutAdapter::stateKey('pttavm')));
        $vault->save($id,['enabled'=>true,'vendorId'=>'1234'],'idefix');
        reject(fn()=>$dispatch(['mode'=>'config']));
    }
    echo "Idefix worker scopes, validation and time ordering passed.\n";
} finally {
    if (is_file($key)) unlink($key);
}

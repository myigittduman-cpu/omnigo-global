<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\FiestaPttWorker;

$token = bin2hex(random_bytes(32));
$header = 'HTTP_X_OMNIGO_FIESTA_PTT';
$request = ['HTTPS'=>'on','REMOTE_ADDR'=>'192.0.2.17',$header=>$token];
$entry = ['address'=>$request['REMOTE_ADDR'],'digest'=>hash('sha256',$token),'companyId'=>4,'connection'=>'112:9'];
$policy = ['stores'=>['fiesta'=>$entry]];
if (!FiestaPttWorker::allowed($request, $policy)) throw new RuntimeException('Valid worker rejected');
foreach ([['HTTPS'=>'off'],['REMOTE_ADDR'=>'192.0.2.18','HTTP_X_FORWARDED_FOR'=>'192.0.2.17'],
    [$header=>''],[$header=>str_repeat('0',64)],[$header=>[]]] as $override) {
    if (FiestaPttWorker::allowed($override+$request,$policy)) throw new RuntimeException('Invalid worker accepted');
}
$tokens = ['fiesta'=>$token,'terzioglu'=>bin2hex(random_bytes(32)),'vizyona'=>bin2hex(random_bytes(32))];
foreach (['terzioglu'=>2,'vizyona'=>1] as $store=>$id) {
    $policy['stores'][$store] = ['companyId'=>$id,'connection'=>$id.':3','digest'=>hash('sha256',$tokens[$store])] + $entry;
}
$policy = json_decode(json_encode($policy,JSON_THROW_ON_ERROR),true,4,JSON_THROW_ON_ERROR);
foreach ($tokens as $store=>$secret) {
    $expected = ['store'=>$store,'companyId'=>$policy['stores'][$store]['companyId'],'connection'=>$policy['stores'][$store]['connection']];
    if (FiestaPttWorker::scheduledStore($expected['companyId'],$expected['connection'],$policy)!==$store ||
        FiestaPttWorker::scheduledStore($expected['companyId'],$expected['connection'].'0',$policy)!==null)
        throw new RuntimeException('Invalid timer scope');
    if (FiestaPttWorker::scope([$header=>$secret]+$request,$policy) !== $expected) throw new RuntimeException('Token scope mismatch');
}
foreach ([[], $entry, ['stores'=>['bad'=>$entry]], ['stores'=>['fiesta'=>null]], ['stores'=>['fiesta'=>['digest'=>$entry['digest']]]]] as $invalid) {
    if (FiestaPttWorker::allowed($request,$invalid)) throw new RuntimeException('Malformed policy accepted');
}
foreach ([['digest'=>$entry['digest'],'address'=>'192.0.2.18'],['companyId'=>4],['connection'=>'112:3'],['connection'=>'9:0'],
          ['companyId'=>'2'],['companyId'=>0],['address'=>'invalid'],['digest'=>null],['extra'=>'unsupported']] as $override) {
    $broken = $policy;
    $broken['stores']['terzioglu'] = $override + $broken['stores']['terzioglu'];
    if (FiestaPttWorker::scheduledStore(4,'112:9',$broken)!==null) throw new RuntimeException('Invalid policy advertised a schedule');
    if (FiestaPttWorker::allowed($request,$broken)) throw new RuntimeException('Ambiguous worker policy accepted');
}
$db = new Omnigo\Database(['dsn'=>'sqlite::memory:']);
$scope = FiestaPttWorker::scope($request,$policy);
$worker = new Omnigo\FiestaPttIngest($db,new Omnigo\IntegrationVault($db,''),$scope);
$receipt = ['mode'=>'receipt','connection'=>$scope['connection'],'observedAt'=>time(),'rows'=>[]];
foreach ([['mode'=>'unknown'],['mode'=>'config'],['company'=>2],['mode'=>null],['connection'=>'2:3'],
          ['observedAt'=>'1'],['rows'=>[null]],['rows'=>array_fill(0,121,null)]] as $override) {
    try { FiestaPttWorker::dispatch($worker,$override+$receipt); }
    catch (Omnigo\HttpError) { continue; }
    throw new RuntimeException('Malformed worker receipt accepted');
}
echo "Worker authentication checks passed.\n";

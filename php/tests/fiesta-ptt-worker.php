<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\FiestaPttWorker;

$token = bin2hex(random_bytes(32));
$header = 'HTTP_X_OMNIGO_FIESTA_PTT';
$request = ['HTTPS'=>'on','REMOTE_ADDR'=>'192.0.2.17',$header=>$token];
$policy = ['address'=>$request['REMOTE_ADDR'],'digest'=>hash('sha256',$token)];
if (!FiestaPttWorker::allowed($request, $policy)) throw new RuntimeException('Valid worker rejected');
foreach ([['HTTPS'=>'off'],['REMOTE_ADDR'=>'192.0.2.18','HTTP_X_FORWARDED_FOR'=>'192.0.2.17'],
    [$header=>''],[$header=>str_repeat('0',64)],[$header=>[]]] as $override) {
    if (FiestaPttWorker::allowed($override+$request,$policy)) throw new RuntimeException('Invalid worker accepted');
}
if (FiestaPttWorker::allowed($request,[])) throw new RuntimeException('Unconfigured worker accepted');
echo "Worker authentication checks passed.\n";

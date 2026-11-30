<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/bootstrap.php';
$config=require(getenv('OMNIGO_CONFIG')?:dirname(__DIR__).'/config.php');
try{
    $db=new \Omnigo\Database($config['database']);
    (new \Omnigo\PaymentApprovalReminder($db))->run();
}catch(Throwable $error){
    error_log('Omnigo hakediş hatırlatma görevi: '.get_class($error));
    exit(1);
}

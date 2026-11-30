<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/bootstrap.php';
$lock=fopen(dirname(__DIR__).'/storage/pttavm-services.lock','c');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))exit;
$config=require(getenv('OMNIGO_CONFIG')?:dirname(__DIR__).'/config.php');$db=new \Omnigo\Database($config['database']);
$vault=new \Omnigo\IntegrationVault($db,dirname(__DIR__).'/storage/backup.key');
$cipher=new \Omnigo\DeliveryCipher(dirname(__DIR__).'/storage/backup.key');
$end=time()+45;
try{
    $queue=new \Omnigo\SyncQueue($db,[\Omnigo\PttavmQuestionClient::JOB=>new \Omnigo\PttavmQuestionAdapter($db,$vault)]);
    \Omnigo\PttavmQuestionAdapter::schedule($db,$vault,$queue);
    $queue->runOne(null,[\Omnigo\PttavmQuestionClient::JOB],min($end,time()+24));
    if($end-time()>8)(new \Omnigo\PttavmInvoiceQueue($db,$vault,$cipher,dirname(__DIR__).'/storage/shipment-documents'))->runOne($end);
}catch(\Throwable $e){error_log('Omnigo PttAVM hizmet kuyruğu: '.get_class($e));}

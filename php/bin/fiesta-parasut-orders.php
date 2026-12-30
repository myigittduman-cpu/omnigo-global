<?php
declare(strict_types=1);
use Omnigo\{Database,PortalConfiguration,FiestaParasutOrders,CommerceFailure};

if(PHP_SAPI!=='cli')exit(1);
umask(0077);
$root=dirname(__DIR__);
require $root.'/bootstrap.php';
try{
    $config=PortalConfiguration::load($root.'/config.php');
    $db=new Database($config['database']);
    $status=FiestaParasutOrders::local($db)->run();
    $result=['ok'=>true,'at'=>gmdate('c')]+$status;
}catch(Throwable $error){
    $result=['ok'=>false,'at'=>gmdate('c'),'step'=>basename($error->getFile()),'line'=>$error->getLine(),
        'status'=>$error instanceof CommerceFailure?$error->status:0,
        'code'=>$error instanceof PDOException?(int)($error->errorInfo[1]??0):0,
        'caller'=>array_column($error->getTrace(),'line')];
}
try{
    $file=$root.'/storage/releases/fiesta-parasut-orders-status.json';
    $text=json_encode($result,JSON_THROW_ON_ERROR);
    $tmp=tempnam(dirname($file),'fa-orders-');
    if(!$tmp||file_put_contents($tmp,$text,LOCK_EX)!==strlen($text)||!rename($tmp,$file))throw new RuntimeException();
    echo $text.PHP_EOL;
    exit($result['ok']?0:1);
}catch(Throwable){exit(1);}

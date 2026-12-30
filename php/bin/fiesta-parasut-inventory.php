<?php
declare(strict_types=1);
use Omnigo\{Database,PortalConfiguration,FiestaParasutBridge,CommerceTransport,FiestaParasutInventory,CommerceFailure};
if(PHP_SAPI!=='cli')exit(1);
umask(0077);
$root=dirname(__DIR__);
require $root.'/bootstrap.php';
try{
    $configuration=PortalConfiguration::load($root.'/config.php');
    $db=new Database($configuration['database']);
    $bridge=FiestaParasutBridge::connect($db,4,new CommerceTransport());
    $stock=FiestaParasutInventory::local();
    $stats=$stock->sync($bridge);
    $cards=(new Omnigo\FiestaParasutCards($db,new Omnigo\DeliveryCipher($root.'/storage/backup.key')))->synchronize($stock->snapshot());
    $result=['cards'=>$cards,'ok'=>true,'at'=>gmdate('c'),'stats'=>$stats];
}catch(Throwable $error){
    $result=['ok'=>false,'at'=>gmdate('c'),'step'=>basename($error->getFile()),'line'=>$error->getLine(),
        'status'=>$error instanceof CommerceFailure?$error->status:0];
}
try{
    $status=$root.'/storage/releases/fiesta-parasut-inventory-status.json';
    $body=json_encode($result,JSON_THROW_ON_ERROR);
    $tmp=tempnam(dirname($status),'fa-state-');
    if(!$tmp||file_put_contents($tmp,$body,LOCK_EX)!==strlen($body)||!rename($tmp,$status))throw new RuntimeException();
    echo $body.PHP_EOL;
    exit($result['ok']?0:1);
}catch(Throwable){exit(1);}

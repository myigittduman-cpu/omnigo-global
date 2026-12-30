<?php
declare(strict_types=1);
use Omnigo\{Database,PortalConfiguration,FiestaParasutBridge,CommerceTransport,FiestaParasutInventory,FiestaParasutCards,FiestaParasutWatch,FiestaParasutHistory,DeliveryCipher};
if(PHP_SAPI!=='cli')exit(1);
umask(0077);
$root=dirname(__DIR__);
require $root.'/bootstrap.php';
try{
    $config=PortalConfiguration::load($root.'/config.php');
    $db=new Database($config['database']);
    $client=FiestaParasutBridge::connect($db,4,new CommerceTransport());
    $stock=FiestaParasutInventory::local();
    if(!FiestaParasutCards::trial(4))throw new RuntimeException();
    $result=FiestaParasutWatch::local()->check(time(),$stock->snapshot(),
        static fn(string $resource):array=>$resource==='products'?$client->page('products',1):
            FiestaParasutHistory::project('movements',1,false,$client->history('movements',1)),
        static function(int $stamp)use($stock,$client,$db,$root):void{
            $stock->sync($client,$stamp);
            $cards=new FiestaParasutCards($db,new DeliveryCipher($root.'/storage/backup.key'));
            $cards->synchronize($stock->snapshot());
        });
    echo $result.PHP_EOL;
}catch(Throwable $e){
    error_log('Fiesta inventory watch failed: '.get_class($e));
    exit(1);
}

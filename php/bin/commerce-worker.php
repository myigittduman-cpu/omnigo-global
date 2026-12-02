<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/bootstrap.php';
try{
    $config=require(getenv('OMNIGO_CONFIG')?:dirname(__DIR__).'/config.php');
    if(empty($config['commerce']['enabled'])||!empty($config['store_review'])){echo "Test ödeme/muhasebe işçisi kapalı.\n";exit;}
    $db=new Omnigo\Database($config['database']);if(!Omnigo\CommerceSchema::ready($db))throw new RuntimeException('Test şeması hazır değil.');
    $cipher=new Omnigo\DeliveryCipher($config['commerce']['key_path']??dirname(__DIR__).'/storage/backup.key');
    $worker=new Omnigo\CommerceWorker($db,$cipher,new Omnigo\CommerceTransport(),$config['origin']);$count=0;
    while($count<5&&$worker->run())$count++;echo "Test aktarım işçisi tamamlandı; $count iş incelendi.\n";
}catch(Throwable){fwrite(STDERR,"Test aktarım işçisi tamamlanamadı; yönetici kontrolü gerekiyor.\n");exit(1);}

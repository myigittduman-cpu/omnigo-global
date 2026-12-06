<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/bootstrap.php';
umask(0077);$root=dirname(__DIR__);$storage=$root.'/storage';
try{
    $lock=fopen($storage.'/system-health.lock','c');if(!$lock)throw new RuntimeException('Bakım kilidi açılamadı.');if(!flock($lock,LOCK_EX|LOCK_NB))exit;
    $config=require(getenv('OMNIGO_CONFIG')?:$root.'/config.php');
    if(is_file($root.'/mail.config.php'))$config['mail']=require $root.'/mail.config.php';
    $db=new Omnigo\Database($config['database']);$health=new Omnigo\SystemHealth($db,$storage);
    (new Omnigo\SystemHealthActions($storage))->runPending($health,$db);
    $report=$health->run();
    (new Omnigo\SystemHealthAlerts($db,new Omnigo\MailQueue($db,$config),$storage))->scan($report);
    echo 'Bakım denetimi tamamlandı; '.$report['alerts']." alan incelenmeli.\n";
}catch(Throwable $error){fwrite(STDERR,"Bakım denetimi tamamlanamadı; sistem yöneticisi kontrol etmeli.\n");exit(1);}

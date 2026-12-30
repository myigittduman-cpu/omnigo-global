<?php
declare(strict_types=1);
use Omnigo\{Database,FiestaPaytrPayouts,PortalConfiguration};
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
umask(0077);
require dirname(__DIR__).'/bootstrap.php';
try{
    $config=PortalConfiguration::load(getenv('OMNIGO_CONFIG')?:dirname(__DIR__).'/config.php');
    $db=new Database($config['database']);
    if(!FiestaPaytrPayouts::matches($db,4))throw new RuntimeException('Wrong merchant');
    $now=new DateTimeImmutable('now',new DateTimeZone('Europe/Istanbul'));
    $first=$now->modify('first day of this month');
    $months=[$first,$first->modify('+1 month')];
    if((int)$now->format('j')<=3)$months[]=$first->modify('-1 month');
    $source=FiestaPaytrPayouts::local();
    $ok=true;
    foreach($months as $start){
        $data=$source->period($start->format('Y-m-d'),$start->format('Y-m-t'),true);
        if($data['state']!=='ready')$ok=false;
    }
    if(!$ok)throw new RuntimeException('Statement refresh incomplete');
}catch(Throwable $e){
    error_log('Fiesta PayTR statement worker: '.get_class($e));
    exit(1);
}

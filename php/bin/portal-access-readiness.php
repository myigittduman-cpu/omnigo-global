<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
ini_set('display_errors','0');
require dirname(__DIR__).'/bootstrap.php';
try {
    $config = \Omnigo\PortalConfiguration::load(getenv('OMNIGO_CONFIG') ?: dirname(__DIR__).'/config.php');
    // Database initializes SQLite WAL mode. Only allow the production MySQL driver here.
    if(!str_starts_with($config['database']['dsn']??'','mysql:')) throw new RuntimeException();
    $db=new \Omnigo\Database($config['database']);
    $db->pdo->exec('SET TRANSACTION READ ONLY');
    $db->pdo->beginTransaction();
    try {
        $result=\Omnigo\PortalAccessReadiness::inspect($db,$config);
    } finally {
        $db->pdo->rollBack();
    }
    echo json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT),PHP_EOL;
    exit($result['blockingConditions']?2:0);
} catch(Throwable) {
    fwrite(STDERR,"Portal hazırlık kontrolü tamamlanamadı. MySQL yapılandırmasını ve tablo erişimini kontrol edin.\n");
    exit(1);
}

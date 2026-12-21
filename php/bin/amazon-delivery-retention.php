<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
use Omnigo\{AmazonDeliveryRetention,Database,DeliveryCipher,UpcomingPayoutStore};
ini_set('display_errors','0');
require dirname(__DIR__).'/bootstrap.php';
try {
    $root=dirname(__DIR__);
    $config=require (getenv('OMNIGO_CONFIG')?:$root.'/config.php');
    if(!str_starts_with($config['database']['dsn']??'','mysql:')) throw new RuntimeException();
    $db=new Database($config['database']);
    $db->pdo->exec('SET TRANSACTION READ ONLY');
    $db->pdo->beginTransaction();
    $company=(new UpcomingPayoutStore($db))->fiesta();
    if (!$company) throw new RuntimeException('Mağaza bulunamadı.');
    $summary=AmazonDeliveryRetention::summarize($db,new DeliveryCipher($root.'/storage/backup.key'),$company);
    $db->pdo->rollBack();
    echo json_encode($summary, JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR,"Amazon teslimat saklama kontrolü tamamlanamadı.\n");
    exit(1);
}

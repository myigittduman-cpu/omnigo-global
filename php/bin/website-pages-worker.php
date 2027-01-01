<?php
declare(strict_types=1);

use Omnigo\Database;
use Omnigo\HttpError;
use Omnigo\PortalConfiguration;
use Omnigo\WebsiteOwnerDomain;

if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
umask(0077);
ini_set('zend.exception_ignore_args','1');
$root=dirname(__DIR__);
$storage=$root.'/storage';
$registry=$storage.'/website-panel-members.sqlite';
try{
    // Independent web management is optional. Avoid opening the portal DB on idle ticks.
    if(!is_file($registry))exit(0);
    if(is_link($registry))throw new RuntimeException('Invalid registry');
    require $root.'/bootstrap.php';
    if(!class_exists(WebsiteOwnerDomain::class))exit(0);
    $queue=new PDO('sqlite:'.$registry,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $queue->exec('PRAGMA query_only=ON; PRAGMA busy_timeout=3000;');
    $pending=$queue->query("SELECT 1 FROM website_pages_jobs WHERE message='' LIMIT 1")->fetchColumn();
    unset($queue);
    if(!$pending)exit(0);
    $config=PortalConfiguration::load(getenv('OMNIGO_CONFIG')?:$root.'/config.php');
    $db=new Database($config['database']);
    (new WebsiteOwnerDomain($db,$storage))->work();
}catch(Throwable $error){
    // Concurrent panel or maintenance operations own the same nonblocking lock.
    if($error instanceof HttpError&&$error->getCode()===409)exit(0);
    error_log('Website setup worker failed: '.get_class($error));
    exit(1);
}

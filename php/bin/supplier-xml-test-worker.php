<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/bootstrap.php';

umask(0077);
try{
    $config=require(getenv('OMNIGO_CONFIG')?:dirname(__DIR__).'/config.php');
    $profiles=$config['supplier_xml_test']??[];
    if(!$profiles||!empty($config['store_review'])){echo "XML test işçisi kapalı.\n";exit;}
    if(!is_array($profiles)||!array_is_list($profiles)||count($profiles)>5)throw new InvalidArgumentException('En fazla beş XML test kaynağı tanımlanabilir.');
    foreach($profiles as $profile)if(!is_array($profile))throw new InvalidArgumentException('XML test kaynağı geçersiz.');
    $profiles=array_filter($profiles,static fn($profile)=>($profile['enabled']??false)===true);
    if(!$profiles){echo "XML test işçisi kapalı.\n";exit;}
    $folder=dirname(__DIR__).'/storage/supplier-xml-test';
    $source=new Omnigo\InventorySupplierFeedSource($folder.'/incoming');
    $worker=new Omnigo\InventorySupplierFeedTestWorker(new Omnigo\Database($config['database']),$folder.'/status',fn($profile)=>$source->read($profile));
    $counts=['updated'=>0,'unchanged'=>0,'waiting'=>0,'locked'=>0,'disabled'=>0,'failed'=>0];
    foreach($profiles as $profile){
        try{$counts[$worker->run($profile)]++;}
        catch(Throwable){$counts['failed']++;}
    }
    echo 'XML test çalışması · Yeni: '.$counts['updated'].' · Aynı: '.$counts['unchanged'].' · Bekleyen: '.$counts['waiting'].' · Hata: '.$counts['failed']."\n";
    exit($counts['failed']>0?1:0);
}catch(Throwable){fwrite(STDERR,"XML test işçisi başlatılamadı.\n");exit(1);}

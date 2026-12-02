<?php
declare(strict_types=1);

// Müşteri takip alanı yalnız sorgulama servisini açar; portal girişlerini yüklemez.
$portal=getenv('OMNIGO_TRACKING_PORTAL_ROOT')?:dirname(__DIR__,2).'/portal';
require $portal.'/bootstrap.php';
try{
    $config=require(getenv('OMNIGO_CONFIG')?:$portal.'/config.php');
    $config['origin']=$config['tracking_origin']??'https://takip.omnigoglobal.com';
    \Omnigo\Http::protect($config);
    $path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
    if($path!=='/api/delivery-tracking')\Omnigo\Http::fail(404,'Sayfa bulunamadı.');
    $db=new \Omnigo\Database($config['database']);
    (new \Omnigo\DeliveryTrackingRoutes($db,new \Omnigo\Security($db,$config)))->publicHandle($path,$_SERVER['REQUEST_METHOD']);
    \Omnigo\Http::fail(404,'Sayfa bulunamadı.');
}catch(\Omnigo\HttpError $error){
    \Omnigo\Http::json(['error'=>$error->getMessage()],$error->getCode());
}catch(Throwable $error){
    error_log('Omnigo teslimat takibi: '.get_class($error));
    \Omnigo\Http::json(['error'=>'Teslimat bilgisi şu anda alınamıyor. Lütfen tekrar deneyin.'],503);
}

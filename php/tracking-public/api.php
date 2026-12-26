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
    $stores=['vizyona'=>1,'fiestaankastre'=>4,'terzioglushop'=>2];
    $storeId=null;
    $endpoint='/api/delivery-tracking';
    if($path!==$endpoint){
        if(!preg_match('~^/(api/delivery-tracking|assets/store-logo)/([a-z]+)$~D',$path,$match)||!isset($stores[$match[2]])){
            \Omnigo\Http::fail(404,'Sayfa bulunamadı.');
        }
        $storeId=$stores[$match[2]];
    }
    $db=new \Omnigo\Database($config['database']);
    if($storeId!==null && $match[1]==='assets/store-logo'){
        if($_SERVER['REQUEST_METHOD']!=='GET')\Omnigo\Http::fail(405,'Geçersiz istek.');
        $row=$db->one('SELECT logo FROM company_profiles WHERE company_id=?',[$storeId]);
        $png=base64_decode($row['logo']??'',true);
        if(!$png||!str_starts_with($png,"\x89PNG\r\n\x1a\n"))\Omnigo\Http::fail(404,'Logo bulunamadı.');
        header('Content-Type: image/png');
        echo \Omnigo\CompanyLogoPresentation::paymentFrame($png);
        exit;
    }
    (new \Omnigo\DeliveryTrackingRoutes($db,new \Omnigo\Security($db,$config)))->publicHandle($endpoint,$_SERVER['REQUEST_METHOD'],$storeId);
    \Omnigo\Http::fail(404,'Sayfa bulunamadı.');
}catch(\Omnigo\HttpError $error){
    \Omnigo\Http::json(['error'=>$error->getMessage()],$error->getCode());
}catch(Throwable $error){
    error_log('Omnigo teslimat takibi: '.get_class($error));
    \Omnigo\Http::json(['error'=>'Teslimat bilgisi şu anda alınamıyor. Lütfen tekrar deneyin.'],503);
}

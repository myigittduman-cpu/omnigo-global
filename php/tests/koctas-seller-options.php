<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{KoctasListingPublication,MarketplaceStockFailure};

function checkSellerOptions(bool $ok,string $message):void
{
    if(!$ok)throw new RuntimeException($message);
}
function rejectSellerOptions(Closure $operation):void
{
    try{$operation();}catch(DomainException|MarketplaceStockFailure){return;}
    throw new RuntimeException('Doğrulanmamış işlem kabul edildi.');
}

$config=['enabled'=>true,'shopId'=>'91234','apiKey'=>'12345678-1234-1234-1234-123456789abc'];
$account=['shop_id'=>91234,'shop_state'=>'OPEN','currency_iso_code'=>'TRY','shipping'=>['lead_time_to_ship'=>2]];
$conditions=[['code'=>'11','label'=>'Yeni']];
$logistics=[['code'=>'INIT','label'=>'Varsayılan lojistik sınıfı'],['code'=>'ADR','label'=>'ADR']];
$responses=[
    'account'=>$account,'offers/states'=>['offer_states'=>$conditions,'total_count'=>1],
    'shipping/logistic_classes'=>['logistic_classes'=>$logistics],
];
$calls=[];$gateCalls=0;
$gateway=new KoctasListingPublication(static function($method,$url,$headers,$body)use($config,&$responses,&$calls){
    checkSellerOptions($method==='GET'&&$body===null&&in_array('Authorization: '.$config['apiKey'],$headers,true),
        'Yalnız yetkili GET isteği gönderilmeli.');
    foreach($responses as $path=>$data){
        if($url!=='https://koctas.mirakl.net/api/'.$path.'?shop_id='.$config['shopId'])continue;
        $calls[]=$path;
        return ['status'=>200,'body'=>json_encode($data,JSON_THROW_ON_ERROR)];
    }
    throw new RuntimeException('Beklenmeyen istek.');
},static function(int $until,bool $writes,Closure $send)use(&$gateCalls):array{
    checkSellerOptions(!$writes&&$until>time(),'Ayar okumaları yazma yetkisi almamalı.');
    $gateCalls++;
    return $send();
});
$read=static fn()=>$gateway->sellerOptions($config,time()+15);
checkSellerOptions($read()===['conditions'=>$conditions,'logistics'=>$logistics,'condition'=>'11','shippingTemplate'=>'INIT','preparingDay'=>2],
    'Satıcı tanımlarından doğrulanan varsayılanlar ve seçenekler dönmeli.');
checkSellerOptions($calls===array_keys($responses)&&$gateCalls===3,'Her okuma aynı mağazada ve istek denetiminden geçmeli.');
rejectSellerOptions(static fn()=>$gateway->submit($config,[],time()+15));
rejectSellerOptions(static fn()=>$gateway->sellerOptions([...$config,'enabled'=>false],time()+15));
checkSellerOptions(count($calls)===3,'Ayar sorgusu ilan gönderim yetkisi vermemeli.');
foreach([['shop_id'=>91235],['shop_state'=>'CLOSED'],['offers_enabled'=>false],['currency_iso_code'=>'EUR']] as $change){
    $calls=[];
    $responses['account']=array_replace($account,$change);
    rejectSellerOptions($read);
    checkSellerOptions($calls===['account'],'Mağaza eşleşmeden seçenekler okunmamalı.');
}
$responses['account']=$account;
$responses['offers/states']['total_count']=2;
rejectSellerOptions($read);
$responses['offers/states']=['offer_states'=>[...$conditions,['code'=>'NEW','label'=>'Yeni']]];
$responses['shipping/logistic_classes']['logistic_classes'][1]['description']='Özel taşıma';
checkSellerOptions($read()['logistics'][1]['label']==='Özel taşıma','Taşıma açıklaması korunmadı.');
$responses['shipping/logistic_classes']['logistic_classes'][]=['code'=>'BULK','label'=>'Büyük','is_default'=>true];
$responses['account']['shipping']['lead_time_to_ship']=31;
$options=$read();
checkSellerOptions($options['condition']===null&&$options['shippingTemplate']===null&&$options['preparingDay']===null,
    'Çelişen varsayılanlar veya hatalı hazırlık süresi otomatik doldurulmamalı.');
$responses['offers/states']=['offer_states'=>[['code'=>'A1','label'=>'New','is_new'=>true],['code'=>'11','label'=>'Yeni','active'=>false]]];
$responses['shipping/logistic_classes']=['logistic_classes'=>[['code'=>'SMALL','label'=>'Küçük'],['code'=>'EXP','label'=>'Hızlı','is_active'=>false]]];
$responses['account']['shipping']=['lead_time_to_ship'=>0,'default_logistic_class'=>['code'=>'SMALL']];
$options=$read();
checkSellerOptions($options['condition']==='A1'&&$options['shippingTemplate']==='SMALL'&&$options['preparingDay']===0&&
    count($options['conditions'])===1&&count($options['logistics'])===1,'Mağazaya özel kodlar ve aynı gün hazırlık korunmalı.');
$responses['account']['shipping']=[];
$responses['offers/states']=['offer_states'=>[['code'=>'11','label'=>'Kullanılmış']]];
$options=$read();
checkSellerOptions($options['condition']===null&&$options['shippingTemplate']===null&&$options['preparingDay']===null,
    'Tek seçenek otomatik olarak varsayılan sayılmamalı.');
$responses['shipping/logistic_classes']['logistic_classes'][]=['code'=>'SMALL','label'=>'İkinci'];
rejectSellerOptions($read);
echo "Koçtaş mağaza ayarları, lojistik sınıfları ve salt okuma doğrulandı.\n";

<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{DirectListingPublication,MarketplaceListingSale,MarketplacePublicationQueue,PublicationChannelSettings};

function verifyRule(bool $condition,string $message):void
{
    if(!$condition)throw new RuntimeException($message);
}

$settings=new ReflectionClass(PublicationChannelSettings::class);
$toggles=(new ReflectionClass(MarketplaceListingSale::class))->getConstant('PROVIDERS');
$providers=[...MarketplacePublicationQueue::PROVIDERS,...DirectListingPublication::PROVIDERS];
verifyRule(count($providers)===11&&!in_array('shopify',$providers,true),'Unexpected publication scope.');
foreach($providers as $provider){
    $rules=$settings->getMethod('rules')->invoke(null,$provider);
    verifyRule(!empty($rules['media'])&&!empty($rules['priceRule']),"Missing rules for $provider");
    verifyRule($rules['toggle']===in_array($provider,$toggles,true),"Sale capability changed for $provider");
    if($provider==='ciceksepeti')verifyRule(str_contains($rules['media'],(string)DirectListingPublication::CICEK_IMAGE_LIMIT),'Image cap mismatch.');
    if($provider==='pttavm')verifyRule(str_contains($rules['priceRule'],'1 TL üzeri'),'The PTT price must exceed one lira.');
}
$hb=$settings->getMethod('hepsiburadaStatus');
foreach(['verified'=>true,'accepted'=>true,'pending'=>false,'denied'=>false,'unverified'=>null] as $state=>$expected){
    [$listing,$issue]=$hb->invoke(null,$state);
    verifyRule($listing===$expected,"Incorrect listing capability for $state");
    if($state==='accepted')verifyRule($issue==='Ürün dosyası kabul edildi. Satış onayı ayrıca izlenir.','File acceptance is not sale approval.');
}
verifyRule($hb->invoke(null,null)===[true,''],'Keep explicit grants without first-submission history.');
echo "Publication channel settings: 11 channels and HB verification states passed.\n";

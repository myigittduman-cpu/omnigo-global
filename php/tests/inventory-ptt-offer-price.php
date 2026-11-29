<?php
declare(strict_types=1);require dirname(__DIR__).'/bootstrap.php';use Omnigo\InventoryCatalogOfferPrice;
$checks=0;foreach([
 [['kdVsiz'=>19499.166,'kdVli'=>0,'kdvOran'=>20,'iskonto'=>0],2339900],
 [['kdVsiz'=>100,'kdVli'=>120,'kdvOran'=>20],12000],
 [['kdVsiz'=>100,'kdvOran'=>20],12000],
 [['kdVsiz'=>100,'kdvOran'=>0],10000],
 [['kdVsiz'=>100,'kdvOran'=>20,'iskonto'=>5],null],
 [['kdVsiz'=>100],null],[['kdVsiz'=>-100,'kdvOran'=>20],null],
 [['kdVsiz'=>100,'kdvOran'=>-1],null],[['kdVsiz'=>100,'kdvOran'=>101],null],
 [['kdVsiz'=>100,'kdVli'=>'bad','kdvOran'=>20],null],
 [['kdVsiz'=>100,'kdVli'=>-1,'kdvOran'=>20],null],
 [['kdVsiz'=>100,'kdvOran'=>20,'currencyType'=>'USD'],null]
] as [$row,$expected]){if(InventoryCatalogOfferPrice::extract('pttavm',$row)!==$expected)throw new RuntimeException('PTT fiyatı veya geçersiz veri denetimi başarısız.');$checks++;}
echo "PTT katalog fiyatı: $checks kontrol geçti.\n";

<?php
declare(strict_types=1);

require_once __DIR__.'/../src/OmnigoIntentWeights.php';
require_once __DIR__.'/../src/OmnigoIntent.php';

$cases=[
    'sales'=>['günlük satışlar','Bugün ne kadar satış yaptık?','Bugün hangi pazaryerinde ne kadar satış yaptık?','Geçen aya göre satışlarımız nasıl?','Pazaryeri performansı','Bu ay kaç sipariş aldık?'],
    'summary'=>['günün özeti','Günlük özet'],
    'compare'=>['mağazaları karşılaştır','Fiesta mı Terzioğlu mu daha fazla satış yaptı?'],
    'priorities'=>['Bugün öncelikle hangi sorunlarla ilgilenmeliyim?'],
    'profit'=>['kârlılık analizi','Kârlılığımız nasıl?'],
    'payouts'=>['Önümüzdeki 7 gün ne kadar hakedişimiz var?','Bu hafta ne kadar hakediş bekliyoruz?','Nakit akışı'],
    'price'=>['fiyat önerisi','FA115380002 için kaç TL önerirsin?'],
    'stock'=>['Hangi ürünlerin stoğu tükenmek üzere?','Kritik stoklar'],
    'competitors'=>['Hangi ürünlerde rakiplerimizden pahalıyız?','Rakip fiyatlarına göre hangi ürünleri incelemeliyim?'],
    'health'=>['Hangi bağlantılarda aktarım sorunu var?'],
    'price_anomaly'=>['Fiyat sapmaları'],
    'anomaly'=>['Olağandışı bir durum var mı?'],
    'unknown'=>['Fiyatı değiştir','şifreleri göster','Bugün hava nasıl?','xyz','Siparişi sil','Bana fıkra anlat']
];
$failed=0;
foreach ($cases as $expected=>$questions) foreach ($questions as $q) {
    $result=Omnigo\OmnigoIntent::predict($q);
    if ($result!==$expected) {
        echo "$q => $result ($expected)\n";
        ++$failed;
    }
}
if ($failed) exit(1);
echo "Intent checks passed\n";

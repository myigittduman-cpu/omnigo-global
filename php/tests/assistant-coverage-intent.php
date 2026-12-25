<?php
declare(strict_types=1);

use Omnigo\OmnigoIntent;

require_once __DIR__.'/../src/OmnigoIntentWeights.php';
require_once __DIR__.'/../src/OmnigoIntent.php';

foreach ([
    'hangi ürün hangi pazaryerlerinde var hangilerinde yok',
    'Vizyona için hangi ürün hangi pazar yerinde var?',
    'Eksik ilanları listele',
    'Pazaryerlerinde kaç ürün satışa açık?',
    'Beyaz fırın hangi pazaryerlerinde var?',
    'İlanı olmayan ürünler',
    'FA115380002 hangi pazaryerlerinde var?',
    'FA-N100LCROMA hangi kanallarda satışta?',
    'Stok kodu BD2155WEXN n11’de var mı?',
    'Hepsiburada’da hangi ürünler eksik?',
    'Pazaryerlerine göre ürünlerin ilan durumu',
] as $query) {
    if (OmnigoIntent::predict($query)!=='listing_coverage') throw new RuntimeException($query);
}
foreach ([
    'Hangi pazaryerinde kaç ürün sattık?',
    'Hangi pazaryerinde ürün stoğu var?',
    'Pazaryerlerinde hangi ürünlerde rakip fiyatı yok?',
    'Eksik ilanları oluştur',
    'FA115380002 Trendyol’da satışa aç',
    'Hangi ürünlerde pazaryeri aktarım sorunu var?',
] as $query) {
    if (OmnigoIntent::predict($query)==='listing_coverage') throw new RuntimeException($query);
}
echo "Listing coverage intent checks passed\n";

<?php
namespace Omnigo\Blog;
defined('ABSPATH') || exit;

final class PortalPage
{
    public static function boot(): void
    {
        add_filter('template_include', static fn(string $template): string => self::active() ? ROOT . '/templates/portal.php' : $template, 100);
        add_action('wp_enqueue_scripts', [self::class, 'assets']);
    }

    public static function active(): bool
    {
        return is_page('musteri-portali');
    }

    public static function assets(): void
    {
        if (self::active()) wp_enqueue_style('omnigo-portal-showcase', plugins_url('assets/portal-showcase.css', ROOT . '/omnigo-blog.php'), ['omnigo-site-design'], VERSION);
    }

    // Feature availability depends on the store, connection and user permissions.
    public static function features(): array
    {
        return [
            ['01', 'Günün özeti', 'Bugün kaç sipariş aldığınızı ve hangi pazaryerlerinin cironuza ne kadar katkı sağladığını görün. Aylık satış dağılımını aynı ekranda inceleyin.'],
            ['02', 'Sipariş takibi', 'Sipariş numarasıyla arama yapın. Ürünleri, tutarları ve teslimat durumunu inceleyin. Yetkiniz varsa iptal ve iade kayıtlarına ulaşın.'],
            ['03', 'Ürün ve stok takibi', 'Stok kartından ürünün mevcut adedini ve hareketlerini inceleyin. Satış hızına göre hangi ürünlerin stoklarını yenilemeniz gerektiğini değerlendirin.'],
            ['04', 'Şehir dışı sevkiyatlar', 'Gönderileri şehir, dönem ve pazaryerine göre listeleyin. Sevkiyat ekibinizle aynı kayıt üzerinden hazırlık ve gönderim aşamalarını takip edin.'],
            ['05', 'Faturalar ve teslimat evrakları', 'Bir siparişe ait fatura ve teslimat belgelerini bulun. Bekleyen teslimatları tamamlananlardan ayırın, gerekli evrakları önizleyip indirin.'],
            ['06', 'Analiz ve raporlar', 'İki dönemin satış sonuçlarını karşılaştırın. En çok satan ürünleri, markaların ciroya katkısını ve siparişlerin şehirlere göre dağılımını inceleyin.'],
            ['07', 'Hakediş takibi', 'Desteklenen pazaryerlerinden aktarılan finans kayıtlarıyla Omnigo ekibinin eklediği ödeme planlarını inceleyin. Beklenen ve hesaba geçen tutarları ayrı izleyin.'],
            ['08', 'Pazaryeri karşılaştırması', 'Bir pazaryerini seçip ürünlerinizin diğer kanallarda tanımlı olup olmadığını görün. Satışa kapalı ilanları da karşılaştırın ve filtrelediğiniz tabloyu renkleriyle Excel’e aktarın.'],
            ['09', 'Rakip Fiyat Analizi', 'Kendi fiyatınızı aynı ürün için bildirilen en düşük rakip teklifiyle karşılaştırın. Büyük fiyat farklarında ürün ve varyant eşleşmesini kontrol edin.'],
            ['10', 'Kârlılık Analizi', 'Satış fiyatını ürün maliyeti ve kayda alınan kesintilerle birlikte değerlendirin. Yüksek ciro sağlayan ürünlerin kâra katkısını karşılaştırın.'],
            ['11', 'Omnigo AI', '“Son 30 günde hangi ürünler öne çıktı?” gibi sorular sorun. Satış, kârlılık ve kritik stoklarla ilgili yanıtları erişiminize açık mağaza verileri üzerinden alın.'],
            ['12', 'Ekip ve destek', 'Omnigo ekibinin markanız için yürüttüğü çalışmaları ve paylaştığı raporları takip edin. Destek talebinizi açın, yanıtları aynı konuşmada görüntüleyin.'],
        ];
    }
}

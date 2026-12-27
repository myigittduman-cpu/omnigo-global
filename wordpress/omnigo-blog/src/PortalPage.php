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
        if (is_front_page()) {
            wp_enqueue_style('omnigo-app-intro', plugins_url('assets/app-intro.css', ROOT . '/omnigo-blog.php'), [], VERSION . '.' . filemtime(ROOT . '/assets/app-intro.css'));
        }
        if (self::active()) wp_enqueue_style('omnigo-portal-showcase', plugins_url('assets/portal-showcase.css', ROOT . '/omnigo-blog.php'), ['omnigo-site-design'], VERSION . '.' . filemtime(ROOT . '/assets/portal-showcase.css'));
    }

    // Feature availability depends on the store, connection and user permissions.
    public static function features(): array
    {
        return [
            ['01', 'Günün özeti', 'Bugün kaç sipariş geldi? Ana ekranda günlük sipariş sayısını görün. Aylık dağılım grafiğinden hangi pazaryerinin öne çıktığını inceleyin.'],
            ['02', 'Stok kartları', 'Ürün adını veya stok kodunu arayın. Stok kartındaki mevcut adedi ve kayıtlı hareketleri inceleyerek hangi ürünleri yeniden tedarik edeceğinizi belirleyin.'],
            ['03', 'Analiz ve raporlar', 'Bir tarih aralığı ve pazaryeri seçin. En çok satan ürünleri karşılaştırın, seçtiğiniz dönemin raporunu indirin.'],
            ['04', 'Hakediş takvimi', 'Takvimde bir gün seçerek o güne ait ödeme kayıtlarını inceleyin. Beklenen tutarla hesabınıza geçen tutarı ayrı ayrı takip edin.'],
            ['05', 'Sevkiyat evrakları', 'İlgili gönderinin kaydını bulun. Faturayı ve teslimat belgesini aynı kayıtta inceleyin, eksik belgeyi ekleyin.'],
            ['06', 'Destek talepleri', 'Bir ürünü veya raporu incelerken aklınıza takılan soruyu Omnigo ekibine iletin. Yanıtları aynı talep altında takip edin.'],
        ];
    }
}

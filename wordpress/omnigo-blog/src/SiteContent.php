<?php
namespace Omnigo\Blog;
defined('ABSPATH') || exit;

final class SiteContent
{
    private static string $companySection = '';
    public static function boot(): void
    {
        add_action('template_redirect', static function (): void {
            if (is_admin() || is_feed() || is_preview()) return;
            if (SitePages::details() || SitePages::privacy() || Frontend::active() || PortalPage::active() || is_404()) {
                if (is_page('hakkimizda')) {
                    ob_start();
                    require ROOT . '/templates/company-details.php';
                    self::$companySection = (string) ob_get_clean();
                }
                ServicePortfolio::prepare();
                if (class_exists(WebsiteReview::class)) WebsiteReview::prepare();
                ob_start([self::class, 'update']);
            }
        }, 20);
        add_action('wp_enqueue_scripts', static function (): void {
            wp_enqueue_style('omnigo-site-fixes', plugins_url('assets/site-fixes.css', ROOT . '/omnigo-blog.php'), [], VERSION . '.' . filemtime(ROOT . '/assets/site-fixes.css'));
            wp_enqueue_style('omnigo-portfolio', plugins_url('assets/portfolio.css', ROOT . '/omnigo-blog.php'), ['omnigo-site-fixes'], VERSION);
            if (is_page('gorusme-talebi')) wp_enqueue_script('omnigo-inquiry-accessibility', plugins_url('assets/inquiry-accessibility.js', ROOT . '/omnigo-blog.php'), [], VERSION, true);
        });
    }

    public static function removeIntro(string $html): string
    {
        foreach (['style' => 'og-brand-intro-style', 'section' => 'og-brand-intro', 'script' => 'og-brand-intro-script'] as $tag => $id) {
            $html = preg_replace('~<' . $tag . '\b[^>]*\bid=["\']' . $id . '["\'][^>]*>.*?</' . $tag . '>~su', '', $html) ?? $html;
        }
        return $html;
    }

    private static function refreshPortalCopy(string $html, string $route): string
    {
        $copy = match ($route) {
            '/hakkimizda/' => [
                'Satış, sipariş, stok, sevkiyat belgeleri ve hakediş takibi. Uygulama içi site tasarlama özelliği geliştiriliyor.' => 'Siparişten teslimata, stoktan hakedişe kadar operasyonunuzu takip edin. Rakip tekliflerini ve ürün kârlılığını inceleyin, Omnigo AI ile mağazanızın verilerine ilişkin sorular sorun.',
            ],
            '/uzmanlik-alanlarimiz/' => [
                'Kârlılık, komisyon, iade ve maliyet verileri mevcutsa değerlendirilir.' => 'Maliyet ve komisyon kayıtları mevcutsa ürün kârlılığını hesaplar, fiyat farklarını rakip teklifleriyle birlikte değerlendiririz.',
            ],
            '/omnigo-yaklasimi/' => [
                'Ürün, kategori, varyant ve stok bilgilerindeki eksikler.' => 'Eksik ilanlar, ürün ve varyant eşleşmeleri, kritik stoklar.',
            ],
            '/is-birligi-modelimiz/' => [
                'İşleri takip eder, sonuçları raporlar ve sonraki adımları belirleriz.' => 'Satış sonuçlarını birlikte değerlendiririz. OG İş Ortağım üzerinden raporlarınızı izleyebilir, taleplerinizi ekibimize iletebilirsiniz.',
            ],
            '/blog/' => [
                'Satış, hakediş, sevkiyat ve destek taleplerini tek yerde görün.' => 'Örnek mağazada satışları, rakip tekliflerini ve kârlılığı inceleyin.',
            ],
            '/blog/birden-fazla-pazaryerinde-satis-7-nokta/' => [
                'yanlış eşleştirmeleri araştırmayı kolaylaştırır.' => 'hatalı eşleşmeleri bulmanızı kolaylaştırır. OG İş Ortağım’da örneğin Trendyol’u seçerek ürünlerinizin diğer kanallarda kayıtlı olup olmadığını inceleyebilirsiniz. Filtrelediğiniz listeyi hücre renkleriyle birlikte Excel’e aktararak eksik ilanları ekibinizle paylaşabilirsiniz.',
            ],
            '/blog/musteri-portalinda-neleri-takip-edebilirsiniz/' => [
                'Demo, gerçek müşteri arayüzünü örnek firma ve sipariş bilgileriyle gösterir; yalnızca inceleme içindir.' => 'Örnek mağazanın aylık satış dağılımını inceleyebilir, rakip tekliflerini karşılaştırabilir ve hazır sorularla Omnigo AI’ı deneyebilirsiniz.',
                'Panel satışları: Mağazalarınızı birlikte görün' => 'Genel bakışta satışlarınızı izleyin',
                'Panel satışları bölümünde' => 'Genel bakış bölümünde',
                'Aktif hakedişler: Ödeme kayıtlarını takip edin' => 'Hakedişlerim bölümünde ödemeleri takip edin',
                'Beklenen ödeme tarihleri ve teyit edilen hakediş kayıtları bu bölümde yer alır.' => 'Desteklenen pazaryerlerinden aktarılan finans kayıtlarını ve Omnigo ekibinin eklediği ödeme planlarını bu bölümde görebilirsiniz.',
                'Müşteri hesabında sunulan düzenleme araçlarıyla bilgileri güncelleyebilir; ilgili kayda fatura ve teslimat belgesi yükleyebilirsiniz.' => 'İşlem yetkiniz varsa bilgileri güncelleyebilir ve ilgili kayda fatura veya teslimat belgesi yükleyebilirsiniz.',
                '<h2 class="wp-block-heading">Aktif hakedişler: Ödeme kayıtlarını takip edin</h2>' => '<h2 class="wp-block-heading">Bir ürünün fiyatı ve kârlılığı nasıl değerlendirilir?</h2><p class="wp-block-paragraph">Rakip Fiyat Analizi’nde ürünün son tekliflerini karşılaştırın. Fiyat farkı yüksekse önce model ve varyantın aynı olduğunu kontrol edin. Ardından Kârlılık Analizi’nde maliyet ve kesintilerin satıştan kalan tutarı nasıl etkilediğine bakın. Fiyat karşılaştırması mağazanızdaki fiyatı değiştirmez.</p><p class="wp-block-paragraph">Omnigo AI’a “Son 30 günde kârlılığım nasıl?” diye sorabilirsiniz. Dönem belirtmediğiniz kârlılık sorularında son 30 gün esas alınır. Görebileceğiniz sonuçlar mağaza bağlantılarınıza ve kullanıcı yetkilerinize bağlıdır.</p><h2 class="wp-block-heading">Hakedişlerim bölümünde ödemeleri takip edin</h2>',
            ],
            default => [],
        };
        return $copy ? strtr($html, $copy) : $html;
    }


    public static function update(string $html): string
    {
        if (!str_contains($html, '</body>')) return $html;
        $html = self::removeIntro($html);
        if (method_exists(PublicAssets::class, 'trimFontMarkup')) $html = PublicAssets::trimFontMarkup($html);
        $html = ServicePortfolio::update($html);
        if (class_exists(WebsiteReview::class)) $html = WebsiteReview::update($html);
        $html = Navigation::update($html);
        // The Astra title is visually suppressed by the corporate design; remove its duplicate heading too.
        if (str_contains($html, 'class="og-site"')) {
            $html = preg_replace('~<header class="entry-header[^"\']*"[^>]*>.*?</header>~su', '', $html) ?? $html;
            foreach (['header' => 'masthead', 'footer' => 'colophon'] as $tag => $id) {
                $html = preg_replace('~<' . $tag . '\b[^>]*\bid="' . $id . '"[^>]*>.*?</' . $tag . '>~su', '', $html) ?? $html;
            }
        }
        if (is_page('hakkimizda') && !str_contains($html, 'id="og-company-details"')) {
            $html = str_replace('</main><footer class="og-footer-v2"', self::$companySection . '</main><footer class="og-footer-v2"', $html);
        }
        if (is_page('gorusme-talebi') && !str_contains($html, 'id="og-form-privacy"')) {
            $html = preg_replace('~<p class="og-form-notice">.*?</p>~su', '', $html) ?? $html;
            $notice = '<p id="og-form-privacy" class="og-form-notice">Paylaştığınız bilgiler, Omnigo Global E-Ticaret Operasyon ve Danışmanlık Limited Şirketi tarafından talebinizi değerlendirmek ve size dönüş yapmak için işlenir. <a href="' . esc_url(home_url(SitePages::PRIVACY)) . '" target="_blank" rel="noopener">Gizlilik ve kişisel veriler aydınlatma metnini okuyun</a>. Şifre, kimlik belgesi veya müşteri verisi paylaşmayın.</p>';
            $html = preg_replace('~(<form\b[^>]*\bid="srfm-form-2940"[^>]*>)~s', '$1' . $notice, $html, 1) ?? $html;
        }
        if (str_contains($html, 'og-market-flow-hub')) {
            $html = strtr($html, [
                '<li>Sipariş ve iade takibi</li>' => '<li>Sipariş ve teslimat</li>',
                '<li>Ürün ve stok takibi</li>' => '<li>Stok ve rakip fiyatları</li>',
                '<li>Sevkiyat ve teslimat evrakları</li>' => '<li>Kârlılık ve hakediş</li>',
                'Desteklenen pazaryerleri · Temsili veri akışı.' => 'Örnek pazaryerleri · Temsili veri akışı.',
            ]);
        }
        $html = self::refreshPortalCopy($html, SitePages::path());
        return Images::update(PageLayout::update(SocialLinks::update($html), SitePages::path()));
    }
}

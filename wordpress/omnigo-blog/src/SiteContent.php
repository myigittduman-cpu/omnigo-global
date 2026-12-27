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
            if ((is_front_page() || is_page(['hakkimizda', 'uzmanlik-alanlarimiz'])) && is_file(ROOT . '/assets/corporate-highlights.css')) {
                wp_enqueue_style('omnigo-corporate-highlights', plugins_url('assets/corporate-highlights.css', ROOT . '/omnigo-blog.php'), ['omnigo-site-fixes'], VERSION . '.' . filemtime(ROOT . '/assets/corporate-highlights.css'));
            }
            if (is_file(ROOT . '/assets/site-typography.css')) wp_enqueue_style(
                'omnigo-typography',
                plugins_url('assets/site-typography.css', ROOT . '/omnigo-blog.php'),
                ['omnigo-portfolio', 'omnigo-prestige-header'],
                (string) filemtime(ROOT . '/assets/site-typography.css')
            );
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

    private static function aboutIntro(string $html): string
    {
        return strtr($html, [
            'Omnigo Global; pazaryeri yönetimi, e-ticaret sitesi, mobil satış uygulaması ve kurumsal web geliştirme alanlarında markalarla çalışır. Dijital satış kanallarını, içerikleri ve günlük operasyonu ortak bir planla ele alırız.' => 'Omnigo Global, markaların pazaryeri mağazalarını yönetmesine ve kendi dijital satış kanallarını geliştirmesine yardımcı olur. Ankara merkezli ekibimiz ürün kataloğu, sipariş ve sevkiyat takibiyle satış raporlamasını birlikte planlar. E-ticaret siteleri, mobil satış uygulamaları ve kurumsal web siteleri geliştiririz.',
            '<span class="og-eyebrow">Omnigo Global’i tanıyın</span><h2>Omnigo hangi alanlarda çalışır?</h2><p>Omnigo, Omnigo Global markasının kısa adıdır. Ankara merkezli ekibimiz; pazaryeri yönetimi ve e-ticaret danışmanlığının yanında e-ticaret sitesi, kurumsal web sitesi ve mobil satış uygulaması projeleri yürütür.</p><p><a href="https://omnigoglobal.com/uzmanlik-alanlarimiz/">Hizmetlerimizin kapsamını</a>, <a href="https://omnigoglobal.com/musteri-portali/">müşteri portalındaki çalışma takibini</a> ve <a href="https://omnigoglobal.com/referanslarimiz/">Vizyona için yürüttüğümüz projeleri</a> inceleyebilirsiniz. Vizyona’nın kendi sitesinde yayımladığı <a href="https://www.vizyonagrup.com/dijital-proje-is-ortagimiz/">dijital proje iş ortaklığı açıklaması</a> da bu çalışmaya ilişkin müşteri tarafındaki kaynaktır.</p>' => '<span class="og-eyebrow">OMNİGO GLOBAL</span><h2>Kuruluşumuz</h2><p>Omnigo Global, 2026 yılında Ankara’da <strong>Yiğit Duman</strong> ve <strong>Mertkal Tekkaya</strong> tarafından kuruldu.</p><p><a href="/uzmanlik-alanlarimiz/">Hizmetlerimizi</a>, <a href="/musteri-portali/">OG İş Ortağım uygulamasını</a> ve <a href="/referanslarimiz/">Vizyona için yürüttüğümüz projeleri</a> inceleyebilirsiniz. Vizyona da bu çalışmayı <a href="https://www.vizyonagrup.com/dijital-proje-is-ortagimiz/">dijital proje iş ortaklığı açıklamasında</a> duyurdu.</p>',
        ]);
    }

    private static function appName(string $html): string
    {
        return preg_replace_callback(
            '~<script\b[^>]*>.*?</script>|<style\b[^>]*>.*?</style>|\b(?:Örnek müşteri portalını|(?:Omnigo )?müşteri portal(?:ındaki|ından|ında|ının|ımız|ını|ına|ınız|ı)|(?<!OG )İş Ortağım)\b~isu',
            static function (array $match): string {
                $text = $match[0];
                if ($text[0] === '<') {
                    return str_starts_with($text, '<script type="application/ld+json"') ? self::appNameJson($text) : $text;
                }
                if (preg_match('~^Örnek ~iu', $text)) return 'OG İş Ortağım demosunu';
                foreach ([
                    'ındaki' => ' uygulamasındaki',
                    'ından' => ' uygulamasından',
                    'ında' => ' uygulamasında',
                    'ının' => ' uygulamasının',
                    'ını' => ' uygulamasını',
                    'ına' => ' uygulamasına',
                    'ınız' => ' hesabınız',
                ] as $suffix => $wording) {
                    if (str_ends_with($text, $suffix)) return 'OG İş Ortağım' . $wording;
                }
                return 'OG İş Ortağım';
            },
            $html
        ) ?? $html;
    }

    private static function appNameJson(string $script): string
    {
        $start = strpos($script, '>');
        $json = substr($script, $start + 1, -9);
        return substr($script, 0, $start + 1) . self::appName($json) . '</script>';
    }

    private static function appIntroduction(string $html): string
    {
        $anchor = '<section class="og-sample-section"';
        $index = strpos($html, $anchor);
        if ($index === false || str_contains($html, 'id="og-app-title"')) return $html;
        $url = esc_url(home_url('/musteri-portali/'));
        $image = esc_url(plugins_url('assets/og-demo-summary-1227.webp', ROOT . '/omnigo-blog.php'));
        $intro = <<<HTML
<section class="og-app-intro" aria-labelledby="og-app-title">
 <div class="og-wrap og-app-inner">
  <div>
   <span class="og-eyebrow">OG İŞ ORTAĞIM</span>
   <h2 id="og-app-title">Bugün mağazanızda neler oldu?</h2>
   <p>OG İş Ortağım, Omnigo müşterilerinin mağazalarını takip ettiği uygulamadır. Omnigo AI’a bugün hangi pazaryerinde ne kadar satış yaptığınızı sorun. Stokları, sevkiyat belgelerini ve yaklaşan ödemeleri aynı uygulamada inceleyin.</p>
   <a class="og-textlink" href="{$url}">OG İş Ortağım’ı tanıyın <span aria-hidden="true">→</span></a>
  </div>
  <figure><img src="{$image}" loading="lazy" width="1498" height="475" alt="Dört pazaryerinin aylık satış paylarını gösteren halka grafik"><figcaption>Örnek mağaza · Aylık satış dağılımı</figcaption></figure>
 </div>
</section>
HTML;
        return substr_replace($html, $intro, $index, 0);
    }

    private static function refreshPortalCopy(string $html, string $route): string
    {
        if ($route === '/') $html = self::appIntroduction($html);
        $copy = match ($route) {
            '/hakkimizda/' => [
                'Satış, sipariş, stok, sevkiyat belgeleri ve hakediş takibi. Uygulama içi site tasarlama özelliği geliştiriliyor.' => 'OG İş Ortağım ile satış raporlarını, stoklarınızı, sevkiyat evraklarınızı ve hakediş takvimini takip edin.',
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
                'Satış, hakediş, sevkiyat ve destek taleplerini tek yerde görün.' => 'Örnek mağazanın aylık satış dağılımını ve ödeme takvimini inceleyin.',
            ],
            '/blog/birden-fazla-pazaryerinde-satis-7-nokta/' => [
                'yanlış eşleştirmeleri araştırmayı kolaylaştırır.' => 'hatalı eşleşmeleri bulmanızı kolaylaştırır. OG İş Ortağım’da tarih aralığını seçip pazaryerlerine göre satış sonuçlarını karşılaştırabilirsiniz.',
            ],
            '/blog/musteri-portalinda-neleri-takip-edebilirsiniz/' => [
                'Demo, gerçek müşteri arayüzünü örnek firma ve sipariş bilgileriyle gösterir; yalnızca inceleme içindir.' => 'Örnek mağazada Omnigo AI’a hazır sorular sorabilir, ürünlerin stoklarını ve satış raporlarını inceleyebilir, ödeme takvimini ve destek taleplerini görebilirsiniz.',
                'Panel satışları: Mağazalarınızı birlikte görün' => 'Genel bakışta satışlarınızı izleyin',
                'Panel satışları bölümünde' => 'Genel bakış bölümünde',
                'Aktif hakedişler: Ödeme kayıtlarını takip edin' => 'Hakedişlerim bölümünde ödemeleri takip edin',
                'Beklenen ödeme tarihleri ve teyit edilen hakediş kayıtları bu bölümde yer alır.' => 'Takvimde bir gün seçerek o güne ait ödeme kayıtlarını inceleyebilirsiniz. Ödeme bilgilerinin kapsamı pazaryerinin sağladığı verilere bağlıdır.',
                'Müşteri hesabında sunulan düzenleme araçlarıyla bilgileri güncelleyebilir; ilgili kayda fatura ve teslimat belgesi yükleyebilirsiniz.' => 'İşlem yetkiniz varsa bilgileri güncelleyebilir ve ilgili kayda fatura veya teslimat belgesi yükleyebilirsiniz.',
                '<h2 class="wp-block-heading">Aktif hakedişler: Ödeme kayıtlarını takip edin</h2>' => '<h2 class="wp-block-heading">Stok kartlarında ürünleri inceleyin</h2><p>Ürün adı veya stok koduyla arama yapın. Stok kartındaki mevcut adedi ve kayıtlı hareketleri inceleyin. Satış raporunda öne çıkan ürünlerin elinizdeki miktarını bu şekilde kontrol edebilirsiniz.</p><h2 class="wp-block-heading">Hakedişlerim bölümünde ödemeleri takip edin</h2>',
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
        if (is_page('hakkimizda')) $html = self::aboutIntro($html);
        if (is_page('hakkimizda') && !str_contains($html, 'id="og-company-details"')) {
            $html = str_replace('</main><footer class="og-footer-v2"', self::$companySection . '</main><footer class="og-footer-v2"', $html);
        }
        if (is_page('gorusme-talebi') && !str_contains($html, 'id="og-form-privacy"')) {
            $html = preg_replace('~<p class="og-form-notice">.*?</p>~su', '', $html) ?? $html;
            $notice = '<p id="og-form-privacy" class="og-form-notice">Paylaştığınız bilgiler, Omnigo Global E-Ticaret Operasyon ve Danışmanlık Limited Şirketi tarafından talebinizi değerlendirmek ve size dönüş yapmak için işlenir. <a href="' . esc_url(home_url(SitePages::PRIVACY)) . '" target="_blank" rel="noopener">Gizlilik ve kişisel veriler aydınlatma metnini okuyun</a>. Şifre, kimlik belgesi veya müşteri verisi paylaşmayın.</p>';
            $html = preg_replace('~(<form\b[^>]*\bid="srfm-form-2940"[^>]*>)~s', '$1' . $notice, $html, 1) ?? $html;
        }
        $html = self::appName(Images::update(PageLayout::update(SocialLinks::update($html), SitePages::path())));
        $route = is_front_page() ? '/' : SitePages::path();
        if (is_file(ROOT . '/src/CorporateHighlights.php') && in_array($route, ['/', '/hakkimizda/', '/uzmanlik-alanlarimiz/', '/referanslarimiz/', '/omnigo-yaklasimi/', '/is-birligi-modelimiz/', '/iletisim/'], true)) {
            require_once ROOT . '/src/CorporateHighlights.php';
            if (is_front_page()) $html = CorporateHighlights::home($html);
            if (is_page('hakkimizda')) $html = CorporateHighlights::about($html);
            $html = CorporateHighlights::compact($html, $route);
        }
        if (str_contains($html, 'og-market-flow-hub')) {
            $html = strtr($html, [
                '<li>Sipariş ve iade takibi</li>' => '<li>Satış raporları</li>',
                '<li>Ürün ve stok takibi</li>' => '<li>Stok takibi</li>',
                '<li>Sevkiyat ve teslimat evrakları</li>' => '<li>Hakediş takvimi</li>',
                'Desteklenen pazaryerleri · Temsili veri akışı.' => 'Örnek pazaryerleri · Temsili veri akışı.',
            ]);
        }
        return self::refreshPortalCopy($html, $route);
    }
}

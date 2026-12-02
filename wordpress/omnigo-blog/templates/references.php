<?php namespace Omnigo\Blog; defined('ABSPATH') || exit; $referenceAssets = plugins_url('assets/references/', ROOT . '/omnigo-blog.php'); require ROOT . '/templates/header.php'; ?>
<link rel="stylesheet" href="<?php echo esc_url(plugins_url('assets/references-compact.css', ROOT . '/omnigo-blog.php')); ?>?ver=20261202-cover">
<main id="ogb-main" class="ogp-references">
    <div class="ogb-band"><section class="ogb-wide ogp-hero"><span class="ogb-eyebrow">REFERANSLARIMIZ</span><h1>Birlikte geliştirdiğimiz<br><em>markalar.</em></h1><p class="ogb-lead">Web, mobil ve pazaryeri çalışmalarımızdan kısa bir seçki.</p></section></div>
    <section class="ogb-wide ogp-reference-brands" aria-label="Referans markalarımız">
        <article class="ogp-reference-brand">
            <div class="ogp-reference-logo ogp-reference-logo-fiesta"><img src="<?php echo esc_url($referenceAssets . 'fiesta-logo.png'); ?>" alt="Fiesta Ankastre logosu" width="1000" height="256" decoding="async"></div>
            <h2>Fiesta Ankastre</h2><p>Markaya özel web tasarımı, ürün keşfi ve pazaryeri operasyon takibi. Ankastre ve mutfak ürünlerini sade bir dijital vitrinde buluşturuyoruz.</p>
        </article>
        <article class="ogp-reference-brand">
            <div class="ogp-reference-logo ogp-reference-logo-terzioglu"><img src="<?php echo esc_url($referenceAssets . 'terzioglu-logo.png'); ?>" alt="Terzioğlu Shop logosu" width="512" height="512" decoding="async"></div>
            <h2>Terzioğlu Shop</h2><p>Pazaryeri mağazalarında ürün, stok, fiyat ve sipariş takibi. Günlük operasyon ve raporlamayı ortak bir çalışma alanında bir araya getiriyoruz.</p>
        </article>
        <article class="ogp-reference-brand">
            <div class="ogp-reference-logo"><img src="<?php echo esc_url($referenceAssets . 'vizyona-logo.webp'); ?>" alt="Vizyona Beyaz Eşya logosu" width="1200" height="410" decoding="async"></div>
            <h2>Vizyona Beyaz Eşya</h2><p>E-ticaret sitesi, Vizyona Online mobil uygulaması ve kurumsal web çalışmaları. Pazaryeri yönetimini aynı marka deneyimiyle tamamlıyoruz.</p>
        </article>
    </section>
    <section class="ogb-wide ogp-reference-gallery" aria-labelledby="ogp-reference-gallery-title">
        <div class="ogp-heading"><span class="ogb-eyebrow">ÇALIŞMALARIMIZDAN GÖRÜNÜMLER</span><h2 id="ogp-reference-gallery-title">Web siteleri ve uygulamalar.</h2></div>
        <div class="ogp-reference-images">
            <figure><div class="ogp-reference-frame"><img src="<?php echo esc_url($referenceAssets . 'fiesta-web-preview.jpg'); ?>" alt="Fiesta Ankastre web sitesi ana sayfa görünümü" width="1280" height="720" loading="lazy" decoding="async"></div><figcaption><strong>Fiesta Ankastre</strong>Web sitesi · Proje önizlemesi</figcaption></figure>
            <figure><div class="ogp-reference-frame"><img src="<?php echo esc_url($referenceAssets . 'vizyona-web-v1.png'); ?>" alt="Vizyona e-ticaret sitesi ana sayfa görünümü" width="1248" height="660" loading="lazy" decoding="async"></div><figcaption><strong>Vizyona</strong>E-ticaret sitesi</figcaption></figure>
            <figure><div class="ogp-reference-frame"><img src="<?php echo esc_url(plugins_url('assets/portal-overview-20261102.webp', ROOT . '/omnigo-blog.php')); ?>" alt="Omnigo müşteri uygulamasının temsili verilerle hazırlanmış genel bakış ekranı" width="1440" height="900" loading="lazy" decoding="async"></div><figcaption><strong>Omnigo çalışma alanı</strong>Müşteri uygulaması · Temsili verilerle örnek görünüm</figcaption></figure>
            <figure><div class="ogp-reference-phones ogp-app-cover" aria-label="Vizyona Online uygulama tasarımları"><div class="ogp-app-cover-heading"><span>VİZYONA ONLINE</span><strong>Mobil alışveriş deneyimi</strong></div><div class="ogp-app-cover-screen ogp-app-cover-launch"><img src="<?php echo esc_url($referenceAssets . 'vizyona-online-launch-v1.png'); ?>" alt="Vizyona Online mobil uygulaması açılış tasarımı" width="390" height="843" loading="lazy" decoding="async"></div><div class="ogp-app-cover-screen ogp-app-cover-categories"><img src="<?php echo esc_url($referenceAssets . 'vizyona-online-categories-v1.png'); ?>" alt="Vizyona Online mobil uygulaması görsel kategori tasarımı" width="390" height="843" loading="lazy" decoding="async"></div><div class="ogp-app-cover-screen ogp-app-cover-menu"><img src="<?php echo esc_url($referenceAssets . 'vizyona-online-menu-v1.png'); ?>" alt="Vizyona Online mobil uygulaması kategori menüsü tasarımı" width="375" height="811" loading="lazy" decoding="async"></div></div><figcaption><strong>Vizyona Online</strong>Mobil uygulama · Tasarım önizlemeleri</figcaption></figure>
        </div>
    </section>
</main>
<script src="<?php echo esc_url(plugins_url('assets/reference-lightbox.js', ROOT . '/omnigo-blog.php')); ?>?ver=20261130" defer></script>
<?php require ROOT . '/templates/footer.php'; ?>

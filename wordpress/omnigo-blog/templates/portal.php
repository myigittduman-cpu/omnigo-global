<?php namespace Omnigo\Blog; defined('ABSPATH') || exit; require ROOT . '/templates/header.php'; ?>
<main id="ogb-main">
<div class="ogb-band"><section class="ogb-wide ogb-portal-intro">
 <div><span class="ogb-eyebrow">OMNIGO GLOBAL</span>
 <h1>OG İş Ortağım nedir?</h1>
 <p class="ogb-lead">OG İş Ortağım, Omnigo müşterilerinin mağazalarını takip ettiği uygulamadır. Günlük satışlarınızı, stoklarınızı ve beklenen ödemelerinizi aynı hesapta görebilir, sorularınızı doğrudan Omnigo ekibine iletebilirsiniz.</p>
 <ul class="ogb-portal-benefits"><li>Bilgisayar, tablet ve telefon</li><li>Hesabınıza özel erişim</li></ul>
 <div class="ogb-portal-actions"><a class="ogb-button" href="https://portal.omnigoglobal.com/demo/">Örnek mağazayı incele <span aria-hidden="true">↗</span></a><a class="ogb-button ogb-button-secondary" href="https://portal.omnigoglobal.com/">Müşteri girişi <span aria-hidden="true">↗</span></a></div>
 <p class="ogb-caption">Demoyu üyelik olmadan gezebilirsiniz. Tüm veriler örnektir.</p></div>
 <figure class="ogb-portal-screen"><img src="<?php echo esc_url(plugins_url('assets/og-demo-summary-1227.webp', ROOT . '/omnigo-blog.php')); ?>" width="1498" height="475" fetchpriority="high" alt="Örnek mağazada aylık satışların dört pazaryerine dağılımı"><figcaption><strong>Aylık satış dağılımı</strong> · Örnek mağazada en yüksek satış payı %29,2 ile idefix’e ait.</figcaption></figure>
</section></div>
<?php if (is_file(ROOT . '/templates/marketplace-flow.php')) echo require ROOT . '/templates/marketplace-flow.php'; ?>
<section class="ogb-wide ogb-features ogb-portal-features" aria-labelledby="ogb-features-title">
 <span class="ogb-eyebrow">MAĞAZA TAKİBİ</span><h2 id="ogb-features-title">OG İş Ortağım ne için kullanılır?</h2>
 <div class="ogb-grid"><?php foreach (PortalPage::features() as [$number, $title, $text]): ?><article class="ogb-feature"><span class="ogb-eyebrow"><?php echo esc_html($number); ?></span><h3><?php echo esc_html($title); ?></h3><p><?php echo esc_html($text); ?></p></article><?php endforeach; ?></div>
 <aside class="ogb-portal-policy"><p><strong>Mağazanıza özel görünüm.</strong> Filtrelerde mağazanıza bağlı pazaryerlerini görürsünüz. Görüntüleyebileceğiniz tutarlar ve yapabileceğiniz işlemler hesap yetkilerinize bağlıdır.</p></aside>
</section>
<section class="ogb-wide ogb-portal-examples" aria-labelledby="ogb-examples-title">
 <span class="ogb-eyebrow">ÖRNEK MAĞAZA</span><h2 id="ogb-examples-title">Satışları ve ödemeleri nasıl takip edersiniz?</h2>
 <p>Satış raporunda ürünleri, hakediş takviminde ödemeleri inceleyin. Görselleri büyütmek için seçin.</p>
 <div class="ogb-portal-gallery">
 <?php foreach ([
     ['analytics', 1473, 642, 'Satış analizi', 'Seçili dönemin cirosunu, sipariş sayısını ve en çok satan ürünlerini görün.'],
     ['calendar', 1477, 693, 'Hakediş takvimi', 'Pazaryerine göre filtreleyin. Ödeme kaydı olan günleri ve kayıtlı tutarları görün.'],
 ] as [$image, $width, $height, $label, $caption]):
     $url = esc_url(plugins_url("assets/og-demo-{$image}-1227.webp", ROOT . '/omnigo-blog.php')); ?>
 <figure class="ogb-portal-screen">
  <a href="<?php echo $url; ?>"><img src="<?php echo $url; ?>" width="<?php echo $width; ?>" height="<?php echo $height; ?>" loading="lazy" alt="<?php echo esc_attr($label); ?> örneğini büyüt"></a>
  <figcaption><strong><?php echo esc_html($label); ?></strong><?php echo esc_html($caption); ?></figcaption>
 </figure>
 <?php endforeach; ?>
 </div>
</section>
<section class="ogb-wide ogb-help" aria-labelledby="ogb-help-title">
 <div><span class="ogb-eyebrow">MERAK EDİLENLER</span><h2 id="ogb-help-title">Başlamadan önce.</h2></div>
 <div>
 <details><summary>Demoda nereden başlamalıyım?</summary><p>Önce ana ekrandaki aylık satış dağılımına bakın. Ardından Analiz ve Raporlar bölümünde bir pazaryeri seçip o kanalda hangi ürünlerin öne çıktığını inceleyin.</p></details>
 <details><summary>Satış tutarı ile hakediş arasındaki fark nedir?</summary><p>Satış raporu seçtiğiniz dönemdeki satışları gösterir. Hakediş, pazaryerinin ödeme takvimine ve kesintilerine bağlıdır. Bu nedenle aynı ayın satışları ve hesabınıza geçen tutar farklı olabilir.</p></details>
 <details><summary>Portal hesabıma nasıl giriş yaparım?</summary><p>Hesabınız Omnigo tarafından tanımlanır. E-posta adresiniz veya kullanıcı adınız ve şifrenizle giriş yapabilirsiniz. İlk girişte, istenirse kişisel şifrenizi oluşturursunuz.</p></details>
 <details><summary>Telefonda ve bilgisayarda kullanabilir miyim?</summary><p>Evet. Aynı hesabı desteklenen tarayıcılar ve uygulamalar üzerinden kullanabilirsiniz. Bildirimler için cihazınızın desteklediği kurulum yöntemini ve bildirim iznini tamamlamanız gerekir.</p></details>
 <details><summary>Mağazamın verilerini kimler görebilir?</summary><p>Her müşteri kendi mağazasına ait kayıtlara erişir. Ekip üyelerinin görebileceği bilgiler hesaplarına tanımlanan yetkilere göre değişir.</p></details>
 <details><summary>Şifremi unuttum, ne yapmalıyım?</summary><p>Giriş ekranındaki “Şifremi unuttum” seçeneğini kullanın. Hesabınıza erişemiyorsanız <a href="<?php echo esc_url(home_url('/iletisim/')); ?>">bizimle iletişime geçin</a>.</p></details>
 <details><summary>Henüz Omnigo müşterisi değilim.</summary><p>Önce OG İş Ortağım demosunu inceleyin. Markanızın ihtiyaçlarını birlikte değerlendirmek için <a href="<?php echo esc_url(home_url('/gorusme-talebi/')); ?>">görüşme talebi oluşturabilirsiniz</a>.</p></details>
 </div>
</section>
</main>
<?php require ROOT . '/templates/footer.php'; ?>

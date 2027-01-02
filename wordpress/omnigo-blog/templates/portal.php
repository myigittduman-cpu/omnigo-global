<?php namespace Omnigo\Blog; defined('ABSPATH') || exit; require ROOT . '/templates/header.php'; ?>
<main id="ogb-main">
<div class="ogb-band"><section class="ogb-wide ogb-portal-intro">
 <div><span class="ogb-eyebrow">OMNIGO GLOBAL</span>
 <h1>OG İş Ortağım nedir?</h1>
 <p class="ogb-lead">OG İş Ortağım, Omnigo müşterilerinin mağazalarını takip ettiği uygulamadır. Omnigo AI ile satışlarınızı inceleyin, stoklarınızı kontrol edin ve yaklaşan ödemeleri takvimde görün. Bir gönderiyle ilgili yardıma ihtiyacınız olduğunda uygulamadan Omnigo ekibine ulaşın.</p>
 <ul class="ogb-portal-benefits"><li>Bilgisayar, tablet ve telefon</li><li>Hesabınıza özel erişim</li></ul>
 <div class="ogb-portal-actions"><a class="ogb-button" href="https://portal.omnigoglobal.com/demo/">Örnek mağazayı incele <span aria-hidden="true">↗</span></a><a class="ogb-button ogb-button-secondary" href="https://portal.omnigoglobal.com/">Müşteri girişi <span aria-hidden="true">↗</span></a></div>
 <p class="ogb-caption">Demoyu üyelik olmadan gezebilirsiniz. Tüm veriler örnektir.</p></div>
 <figure class="ogb-portal-screen"><img src="<?php echo esc_url(plugins_url('assets/og-demo-summary-1227.webp', ROOT . '/omnigo-blog.php')); ?>" width="1498" height="475" fetchpriority="high" alt="Örnek mağazada aylık satışların dört pazaryerine dağılımı"><figcaption><strong>Aylık satış dağılımı</strong> · Örnek mağazada en yüksek satış payı %29,2 ile idefix’e ait.</figcaption></figure>
</section></div>
<section class="ogb-wide ogb-ai-tour" aria-labelledby="ogb-ai-title">
 <div><span class="ogb-eyebrow">OMNIGO AI</span>
 <h2 id="ogb-ai-title">Mağazanızla ilgili soruları Omnigo AI’a sorun</h2>
 <p>“Bugün hangi pazaryerinde ne kadar satış yaptık?” diye sorun. Omnigo AI, erişebildiğiniz satış kayıtlarını inceleyip sonuçları pazaryerine göre özetler. “Peki geçen hafta?” diye devam ederek dönemi değiştirebilirsiniz.</p>
 <p>Hazır sorulardan birini seçebilir veya kendi sorunuzu yazabilirsiniz. Omnigo AI yalnızca inceleme yapar. Stoklarınız ve fiyatlarınız değişmez.</p>
 <a href="https://portal.omnigoglobal.com/demo/">Örnek mağazada Omnigo AI’ı deneyin <span aria-hidden="true">↗</span></a>
 <div class="ogb-ai-samples">
  <h3>Örnek mağazaya sorun</h3>
  <p>Bir soru seçerek örnek yanıtı görün.</p>
  <details name="ogb-ai" open><summary>Bugün kaç sipariş aldık?</summary><p>Dört pazaryerinden toplam 38 sipariş geldi. Koçtaş 13 siparişle ilk sırada.</p></details>
  <details name="ogb-ai"><summary>Bu ay satış payı en yüksek pazaryeri hangisi?</summary><p>idefix, toplam cironun %29,2’siyle ilk sırada. Onu %26,8 ile Koçtaş izliyor.</p></details>
  <details name="ogb-ai"><summary>Son 30 günde n11 ciromuz ne kadar?</summary><p>Son 30 günde n11 üzerinden toplam 1.676.800,00 TL ciro elde ettiniz.</p></details>
  <small>Yanıtlar demo verileriyle hazırlanmıştır. Hesabınızda göreceğiniz bilgiler erişim yetkinize bağlıdır.</small>
 </div>
 </div>
 <?php $aiScreen = esc_url(plugins_url('assets/og-demo-ai-1227.webp', ROOT . '/omnigo-blog.php')); ?>
 <figure class="ogb-portal-screen ogb-ai-screen">
  <a href="<?php echo $aiScreen; ?>"><img src="<?php echo $aiScreen; ?>" width="1324" height="1774" loading="lazy" alt="Omnigo AI günlük satış özeti ve dört pazaryerinin karşılaştırma grafiği"></a>
  <figcaption><strong>Omnigo AI</strong> · Günlük satış karşılaştırması. Görseldeki soru ve yanıt örnek mağaza verileriyle hazırlanmıştır.</figcaption>
 </figure>
</section>
<?php if (is_file(ROOT . '/templates/marketplace-flow.php')) echo require ROOT . '/templates/marketplace-flow.php'; ?>
<section class="ogb-wide ogb-features ogb-portal-features" aria-labelledby="ogb-features-title">
 <span class="ogb-eyebrow">MAĞAZA TAKİBİ</span><h2 id="ogb-features-title">OG İş Ortağım ne için kullanılır?</h2>
 <div class="ogb-grid"><?php foreach (PortalPage::features() as [$number, $title, $text]): ?><article class="ogb-feature"><span class="ogb-eyebrow"><?php echo esc_html($number); ?></span><h3><?php echo esc_html($title); ?></h3><p><?php echo esc_html($text); ?></p></article><?php endforeach; ?></div>
 <aside class="ogb-portal-policy"><p><strong>Mağazanıza özel görünüm.</strong> Filtrelerde mağazanıza bağlı pazaryerlerini görürsünüz. Görüntüleyebileceğiniz tutarlar ve yapabileceğiniz işlemler hesap yetkilerinize bağlıdır.</p></aside>
</section>
<section class="ogb-wide ogb-portal-examples" aria-labelledby="ogb-examples-title">
 <span class="ogb-eyebrow">ÖRNEK MAĞAZA</span><h2 id="ogb-examples-title">Müşteri ekranlarında neler görebilirsiniz?</h2>
 <p>Örnek mağazanın günlük işlerini altı ekranda inceleyin. Ayrıntıları görmek için bir görseli seçin.</p>
 <div class="ogb-portal-gallery">
 <?php foreach ([
     ['overview', 1710, 755, 'Genel bakış', 'Tarih aralığı seçerek sipariş sayısını, beklenen hakedişi ve hesabınıza geçen tutarı karşılaştırın.'],
     ['analytics', 1473, 642, 'Satış analizi', 'Seçili dönemin cirosunu, sipariş sayısını ve en çok satan ürünlerini görün.'],
     ['stock', 1710, 755, 'Stok takibi', 'Ürünü adıyla veya koduyla bulun. Pazaryeri ve mağaza stoklarını toplam adetle birlikte görün.'],
     ['calendar', 1477, 693, 'Hakediş takvimi', 'Pazaryerine göre filtreleyin. Ödeme kaydı olan günleri ve kayıtlı tutarları görün.'],
     ['shipping', 1710, 755, 'Sevkiyat ve belgeler', 'Pazaryeri, şehir ve ay filtreleriyle gönderiyi bulun. Fatura durumunu kontrol edin ve seçtiğiniz kayıtları indirin.'],
     ['support', 1710, 755, 'Destek talepleri', 'Rapor veya gönderiyle ilgili talebinizi açın. Yanıt bekleyen ve yanıtlanan talepleri ayrı ayrı takip edin.'],
 ] as [$image, $width, $height, $label, $caption]):
     $url = esc_url(plugins_url("assets/og-demo-{$image}-1227.webp", ROOT . '/omnigo-blog.php')); ?>
 <figure class="ogb-portal-screen">
  <a href="<?php echo $url; ?>"><img src="<?php echo $url; ?>" width="<?php echo $width; ?>" height="<?php echo $height; ?>" loading="lazy" alt="<?php echo esc_attr($label); ?> örneğini büyüt"></a>
  <figcaption><strong><?php echo esc_html($label); ?></strong><?php echo esc_html($caption); ?></figcaption>
 </figure>
 <?php endforeach; ?>
 </div>
</section>
<section class="ogb-wide ogb-ai-tour" aria-labelledby="ogb-windows-share-title">
 <div><span class="ogb-eyebrow">WINDOWS UYGULAMASI</span>
 <h2 id="ogb-windows-share-title">Hakediş PDF’lerini WhatsApp’ta paylaşın</h2>
 <p>OG İş Ortağım’da Aktif hakedişler ekranını açın, paylaşacağınız ödemeleri seçin ve “WhatsApp ile paylaş” düğmesine basın. PDF, okunabilir dosya adıyla WhatsApp’a eklenir. Sohbeti ve gönderimi siz seçersiniz.</p>
 </div>
 <?php $windowsShare = esc_url(plugins_url('assets/og-demo-whatsapp-windows.png', ROOT . '/omnigo-blog.php')); ?>
 <figure class="ogb-portal-screen">
  <a href="<?php echo $windowsShare; ?>"><img src="<?php echo $windowsShare; ?>" width="1920" height="1080" loading="lazy" alt="OG İş Ortağım Windows uygulamasında seçili hakedişler ve WhatsApp ile paylaş düğmesi"></a>
  <figcaption><strong>Aktif hakedişler</strong> · Örnek mağazanın paylaşım ekranı.</figcaption>
 </figure>
</section>
<section class="ogb-wide ogb-help" aria-labelledby="ogb-help-title">
 <div><span class="ogb-eyebrow">MERAK EDİLENLER</span><h2 id="ogb-help-title">Başlamadan önce.</h2></div>
 <div>
 <details><summary>Omnigo AI eksik satış verilerini nasıl gösterir?</summary><p>Bir pazaryerinin verisi eksikse Omnigo AI karşılaştırmanın hangi kayıtları kapsadığını belirtir. Tutarları yalnızca bu bilgileri görme yetkiniz varsa gösterir.</p></details>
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

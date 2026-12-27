<?php
namespace Omnigo\Blog;
defined('ABSPATH') || exit;
require ROOT . '/templates/header.php';
?>
<main id="ogb-main" class="og-site og-partners-page">
    <section id="pazaryerleri" class="og-marketplaces" aria-labelledby="og-partners-title">
        <header class="og-marketplaces-heading">

            <h1 id="og-partners-title">İş Ortaklarımız</h1>
            <p>Mağazanıza uygun pazaryeri yönetimi ve entegrasyon desteği.</p>
        </header>
        <h2 class="og-partners-grid-title">Türkiye’deki pazaryerleri</h2>
        <ul class="og-marketplaces-grid">
        <?php foreach ((require __DIR__ . '/marketplace-list.php') as $name=>$file): ?>
            <li><div class="og-marketplaces-logo"><img src="<?php echo esc_url(plugins_url('assets/marketplaces/'.$file, ROOT.'/omnigo-blog.php')); ?>" alt="" loading="lazy" decoding="async" width="200" height="88"></div><h3><?php echo esc_html($name); ?></h3></li>
        <?php endforeach; ?>
        </ul>
        <div class="og-marketplaces-actions"><a class="og-marketplaces-primary" href="<?php echo esc_url(home_url('/gorusme-talebi/')); ?>">Mağazanız için görüşelim</a><a href="<?php echo esc_url(home_url('/uzmanlik-alanlarimiz/')); ?>">Hizmetlerimizi keşfedin <span aria-hidden="true">→</span></a></div>
    </section>
</main>
<?php require ROOT . '/templates/footer.php'; ?>

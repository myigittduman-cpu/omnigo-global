<?php
declare(strict_types=1);

use Omnigo\Blog\PortalPage;
use Omnigo\Blog\SiteContent;

define('ABSPATH', __DIR__);
define('Omnigo\Blog\ROOT', dirname(__DIR__) . '/omnigo-blog');
function home_url(string $path): string { return 'https://omnigoglobal.com' . $path; }
function plugins_url(string $path, string $plugin): string { return home_url('/wp-content/plugins/omnigo-blog/' . $path); }
function esc_url(string $url): string { return htmlspecialchars($url, ENT_QUOTES, 'UTF-8'); }
require Omnigo\Blog\ROOT . '/src/PortalPage.php';
require Omnigo\Blog\ROOT . '/src/SiteContent.php';

$refresh = new ReflectionMethod(SiteContent::class, 'refreshPortalCopy');
$sample = '<main><section class="og-sample-section"></section></main>';
$home = $refresh->invoke(null, $sample, '/');
if (substr_count($home, 'id="og-app-title"') !== 1 || $refresh->invoke(null, $home, '/') !== $home
    || $refresh->invoke(null, $sample, '/iletisim/') !== $sample || !str_contains($home, home_url('/musteri-portali/'))) {
    throw new RuntimeException('Ana sayfa tanıtımı veya bağlantısı yanlış.');
}
$features = PortalPage::features();
if (array_column($features, 1) !== ['Günün özeti','Stok kartları','Analiz ve raporlar','Hakediş takvimi','Sevkiyat evrakları','Destek talepleri']) {
    throw new RuntimeException('Ortak müşteri alanlarını kontrol edin.');
}
$template = file_get_contents(Omnigo\Blog\ROOT . '/templates/portal.php');
if (!$template || preg_match('/Yönetici Portalı|Bağlantı kontrolü|Kârlılık|Rakip Fiyat|yonetici-/iu', $template . json_encode($features, JSON_UNESCAPED_UNICODE))) {
    throw new RuntimeException('Müşteri tanıtımında sınırlı alanlar var.');
}
if (substr_count($template, '<details name="ogb-ai"') !== 3 || !str_contains($template, 'Omnigo AI’ı deneyin')) {
    throw new RuntimeException('Omnigo AI örnekleri eksik.');
}
if (!str_contains($template, 'assets/og-demo-ai-1227.webp') || array_slice(getimagesize(Omnigo\Blog\ROOT . '/assets/og-demo-ai-1227.webp') ?: [], 0, 3) !== [1324, 1774, IMAGETYPE_WEBP]) {
    throw new RuntimeException('Omnigo AI ekranı eksik veya geçersiz.');
}
foreach (['summary','analytics','calendar','overview','stock','shipping','support'] as $image) {
    $info = getimagesize(Omnigo\Blog\ROOT . "/assets/og-demo-{$image}-1227.webp");
    if (!$info || $info[0] < 1400 || $info[2] !== IMAGETYPE_WEBP) throw new RuntimeException($image);
}
echo "Ortak müşteri tanıtımı, kapsam ve görseller doğrulandı.\n";

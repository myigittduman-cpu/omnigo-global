<?php
namespace Omnigo\Blog;
defined('ABSPATH') || exit;

$logos = require __DIR__ . '/marketplace-list.php';
$height = count($logos) * 38;
$center = $height / 2;
$cards = $paths = '';
foreach ($logos as $name => $file) {
    $url = esc_url(plugins_url('assets/marketplaces/' . $file, ROOT . '/omnigo-blog.php'));
    $cards .= '<li><img width="104" height="26" src="' . $url . '" alt="' . esc_html($name) . '" loading="lazy" decoding="async"></li>';
}
for ($index = 0; $index < count($logos); $index++) {
    $y = $index * 38 + 19;
    foreach (['track', 'pulse'] as $style) {
        $paths .= sprintf('<path class="og-market-flow-%s" d="M0 %d C85 %d 115 %d 200 %d"/>', $style, $y, $y, $center, $center);
    }
}

$template = <<<'HTML'
<style>
.og-market-flow-section { padding-block: clamp(24px,4vw,46px); }
.og-market-flow-section #og-market-flow-title { margin-bottom: 16px; }
.og-market-flow-section .og-market-flow { margin: 0; padding: clamp(14px,4vw,40px); background: #102034; border: 1px solid #c7aa7255; border-radius: 12px; color: #eef2f7; }
.og-market-flow-section .og-market-flow-grid { display: grid; grid-template-columns: minmax(0,1fr) minmax(24px,.7fr) minmax(0,1fr); align-items: center; }
.og-market-flow-section .og-market-flow-list { display: grid; grid-auto-rows: 38px; padding: 0; margin: 0; list-style: none; }
.og-market-flow-section .og-market-flow-list li { display: flex; align-items: center; justify-content: space-between; gap: 4px; margin: 2px 0; padding: 4px clamp(6px,2vw,16px); border: 1px solid #c7aa7250; border-radius: 6px; background: #15293f; font-size: clamp(.78rem,2vw,1rem); font-weight: 650; }
.og-market-flow-section .og-market-flow-list li { background: white; justify-content: center; padding: 3px 5px; }
.og-market-flow-section .og-market-flow-list li img { display:block; width:100%; max-width:104px; height:26px; object-fit:contain; }
.og-market-flow-section .og-market-flow-list li::after { content: ""; flex: 0 0 5px; height: 5px; border-radius: 50%; background: #d7b579; }
.og-market-flow-section .og-market-flow-lines { display: block; width: 100%; height: {{height}}px; color: #f3cd83; }
.og-market-flow-section .og-market-flow-lines path { fill: none; stroke-width: 1.5; vector-effect: non-scaling-stroke; }
.og-market-flow-section .og-market-flow-track { stroke: currentColor; opacity: .36; }
.og-market-flow-section .og-market-flow-pulse { stroke: currentColor; stroke-dasharray: 5 13; }
.og-market-flow-section .og-market-flow-hub { min-width: 0; padding: clamp(9px,3vw,24px); border: 1px solid #c7aa7290; border-radius: 10px; text-align: center; background: #15293f; }
.og-market-flow-section .og-market-flow-hub img { display: block; width: 44px; height: 44px; margin: 0 auto 8px; object-fit: contain; }
.og-market-flow-section .og-market-flow-hub strong { color: #f3cd83; font-weight: 750; }
.og-market-flow-section .og-market-flow-hub p { margin: 6px 0 0; color: #c6d1dd; font-size: .875rem; }
.og-market-flow-section .og-market-flow figcaption { margin-top: 12px; color: #c6d1dd; font-size: .875rem; }
@media (prefers-reduced-motion: no-preference) {
    .og-market-flow-section .og-market-flow-pulse { animation: og-market-flow 3.8s linear infinite paused; }
    .og-market-flow-section .og-market-flow[data-flow-running] .og-market-flow-pulse { animation-play-state: running; }
}
@keyframes og-market-flow { to { stroke-dashoffset: -144; } }

.og-market-flow-section .og-market-flow-grid { grid-template-columns: minmax(0,1.15fr) minmax(28px,.53fr) minmax(0,1fr) minmax(28px,.53fr) minmax(0,1.15fr); }
.og-market-flow-section .og-market-flow-results { display: grid; grid-template-rows: repeat(3,42px); margin: 0; padding: 0; list-style: none; }
.og-market-flow-section .og-market-flow-results li { display: grid; place-items: center; padding: 4px; margin: 2px 0; background: #15293f; border: 1px solid #c7aa7250; border-radius: 6px; text-align: center; font-size: clamp(.78rem,2vw,1rem); font-weight: 650; line-height: 1.2; }
.og-market-flow-section .og-market-flow-lines.og-market-flow-lines-desktop { height:266px; }
.og-market-flow-section .og-market-flow-lines-mobile { display: none; }
@media (max-width: 640px) {
    .og-market-flow-section .og-market-flow-grid { grid-template-columns: minmax(0,1fr) minmax(24px,.7fr) minmax(0,1fr); }
    .og-market-flow-section .og-market-flow-hub { align-self: stretch; display: flex; flex-direction: column; justify-content: center; }
    .og-market-flow-section .og-market-flow-lines-desktop { display: none; }
    .og-market-flow-section .og-market-flow-lines-mobile { display: block; grid-column: 1 / -1; height: 64px; }
    .og-market-flow-section .og-market-flow-results { grid-column: 1 / -1; grid-template-columns: minmax(0,1fr) minmax(0,1.25fr) minmax(0,1fr); grid-template-rows: none; }
    .og-market-flow-section .og-market-flow-results li { min-height: 58px; min-width: 0; margin: 0 3px; font-size: 12px !important; overflow-wrap: anywhere; }
}
</style>
<section class="ogb-wide og-market-flow-section" aria-labelledby="og-market-flow-title">
    <h2 id="og-market-flow-title">Pazaryerlerinden tek panele</h2>
    <figure class="og-market-flow">
        <div class="og-market-flow-grid">
            <ul class="og-market-flow-list" aria-label="Desteklenen pazaryerleri">
                {{cards}}
            </ul>
            <svg class="og-market-flow-lines" viewBox="0 0 200 {{height}}" preserveAspectRatio="none" aria-hidden="true" focusable="false">
                {{paths}}
            </svg>
            <div class="og-market-flow-hub">
                <img src="/wp-content/uploads/2026/09/cropped-omnigo-favicon-gold-o-192x192.png" width="44" height="44" alt="" loading="lazy">
                <strong>OG İş Ortağım</strong>
                <p>Satış ve operasyon takibi</p>
            </div>
            <svg class="og-market-flow-lines og-market-flow-lines-desktop" viewBox="0 0 200 266" preserveAspectRatio="none" aria-hidden="true" focusable="false">
                <path class="og-market-flow-track" d="M0 133 C85 133 115 91 200 91"/>
                <path class="og-market-flow-pulse" d="M0 133 C85 133 115 91 200 91"/>
                <path class="og-market-flow-track" d="M0 133 C85 133 115 133 200 133"/>
                <path class="og-market-flow-pulse" d="M0 133 C85 133 115 133 200 133"/>
                <path class="og-market-flow-track" d="M0 133 C85 133 115 175 200 175"/>
                <path class="og-market-flow-pulse" d="M0 133 C85 133 115 175 200 175"/>
            </svg>
            <svg class="og-market-flow-lines og-market-flow-lines-mobile" viewBox="0 0 300 64" preserveAspectRatio="none" aria-hidden="true" focusable="false">
                <path class="og-market-flow-track" d="M244.44 0 C244.44 34 46.15 29 46.15 64"/>
                <path class="og-market-flow-pulse" d="M244.44 0 C244.44 34 46.15 29 46.15 64"/>
                <path class="og-market-flow-track" d="M244.44 0 C244.44 34 150 29 150 64"/>
                <path class="og-market-flow-pulse" d="M244.44 0 C244.44 34 150 29 150 64"/>
                <path class="og-market-flow-track" d="M244.44 0 C244.44 34 253.85 29 253.85 64"/>
                <path class="og-market-flow-pulse" d="M244.44 0 C244.44 34 253.85 29 253.85 64"/>
            </svg>
            <ul class="og-market-flow-results" aria-label="Öne çıkan uygulama özellikleri">
                <li>Sipariş ve iade takibi</li>
                <li>Ürün ve stok takibi</li>
                <li>Sevkiyat ve teslimat evrakları</li>
            </ul>
        </div>
        <figcaption>Desteklenen pazaryerleri · Temsili veri akışı.</figcaption>
    </figure>
</section>
<script>
(() => {
    const diagram = document.querySelector('.og-market-flow-section .og-market-flow');
    if (!diagram) return;
    if (!('IntersectionObserver' in window)) {
        diagram.setAttribute('data-flow-running', '');
        return;
    }
    new IntersectionObserver(([entry]) => {
        diagram.toggleAttribute('data-flow-running', entry.isIntersecting);
    }).observe(diagram.querySelector('.og-market-flow-grid'));
})();
</script>
HTML;
return strtr($template, ['{{height}}'=>(string)$height, '{{cards}}'=>$cards, '{{paths}}'=>$paths]);

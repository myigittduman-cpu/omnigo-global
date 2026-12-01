import {esc} from './ui.js';

export function storefrontEditorContent(site){
 const field=(name,label,max,area=false)=>`<label>${label}${area?`<textarea name="${name}" maxlength="${max}">${esc(site[name])}</textarea>`:`<input name="${name}" maxlength="${max}" value="${esc(site[name])}">`}</label>`;
 return `<div class="storefront-editor site-builder">
 <section class="site-builder-controls" aria-label="Site düzenleme alanı">
 <div class="site-builder-fields-scroll">
 <p class="panel-note">Değişiklikleri sağdaki önizlemede anında görün. Kalıcı olması için taslağı kaydedin.</p>
 <details class="site-builder-group" open><summary>Marka ve görünüm</summary><div class="site-editor-fields" data-site-fields>
 ${field('brand','Marka adı',100)}${field('tagline','Kısa tanıtım',180)}${field('heroTitle','Ana başlık',120)}${field('heroText','Banner açıklaması',500,true)}${field('categoryLabels','Kategori başlıkları (virgülle ayırın)',200)}
 <label>Tema<select name="theme"><option value="navy">Lacivert</option><option value="light">Açık</option><option value="forest">Orman yeşili</option></select></label>
 <label>Vurgu<select name="accent"><option value="gold">Altın</option><option value="teal">Turkuaz</option><option value="coral">Mercan</option></select></label></div></details>
 <details class="site-builder-group"><summary>Sayfa bölümleri</summary><p class="panel-note">Bölümleri açın, kapatın veya sıralayın.</p><ol class="site-section-list" data-site-sections></ol></details>
 <details class="site-builder-group"><summary>Ürün seçimi</summary><form class="site-catalog-search" data-site-search><label>Ürün ara<input type="search" name="query" autocomplete="off" placeholder="Ürün adı veya stok kodu"></label><button class="btn" type="submit">Ara</button></form><div data-site-catalog aria-live="polite"></div></details>
 <details class="site-builder-group" open><summary>Seçilen ürünler ve fiyatlar</summary><p class="panel-note">Site fiyatları bağımsızdır; pazaryeri fiyatları değişmez.</p><div data-site-selected></div></details>
 </div><div class="site-builder-footer"><p role="status" data-site-edit-status></p><div class="site-editor-actions"><button class="btn primary" data-site-save>Taslağı kaydet</button><button class="btn" type="button" data-site-close>Kapat</button></div></div></section>
 <section class="site-builder-stage" aria-label="Anlık site önizlemesi">
 <div class="storefront-preview-tools"><strong>Anlık önizleme</strong><div role="group" aria-label="Önizleme ekranı"><button class="btn" data-site-editor-width="desktop" aria-pressed="true">Masaüstü</button><button class="btn" data-site-editor-width="mobile" aria-pressed="false">Mobil</button></div></div>
 <div class="site-builder-canvas" data-site-live-preview><div class="storefront-preview" data-site-width-mode="desktop"></div></div>
 <p class="site-builder-note">Gerçek satış kapalı · Sepet ve deneme siparişi için kaydedip “Önizle ve dene” alanını açın.</p>
 </section></div>`;
}

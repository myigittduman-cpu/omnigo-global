import {stockCategorySearch} from './stock-category-search.js';

export const manualProductDetails={
 gtin:'GTIN',mpn:'Üretici parça numarası (MPN)',invoiceTitle:'Faturadaki ürün adı',subtitle:'Alt başlık',origin:'Menşe ülke kodu',
 desi:'Desi',weightKg:'Ağırlık (kg)',widthCm:'En (cm)',heightCm:'Boy (cm)',depthCm:'Derinlik (cm)'
};
export const manualDescriptionLabels=['Ana açıklama',...Array.from({length:5},(_,index)=>'Ek açıklama '+(index+1))];
const input=(name,label,attributes)=>`<label>${label}<input name="${name}" ${attributes}></label>`;
export function quickStockCardView(){
 return `<form class="form-grid quick-stock-card-form" data-manual-product novalidate>
  <fieldset><legend>Ürün bilgileri</legend>
  <div class="manual-field-grid">
   ${input('title','<span>Ürün adı <span class="listing-required-mark">* Zorunlu</span></span>','maxlength="500" required')}
   ${input('sku','<span>Stok kodu <span class="listing-required-mark">* Zorunlu</span></span>','maxlength="180" required')}
   ${input('barcode','Barkod','maxlength="32" inputmode="numeric"')}
   ${input('brand','Marka','maxlength="180"')}
   <div><label for="detailed-categoryId">Mağaza kategorisi</label>${stockCategorySearch()}</div>
  </div></fieldset>
  <footer class="manual-product-footer">
   <p class="form-error" role="alert"></p>
   <button type="submit" class="btn primary">Stok kartını oluştur</button>
  </footer>
 </form>`;
}
export function manualProductView({horoz,online,marketplaces,newProductWorkflow=false,marketplaceStockOnly=false}){
 return `<form class="form-grid manual-product-form" data-manual-product novalidate>
  <nav class="product-workspace-tabs" role="tablist" aria-label="Yeni ürün bölümleri">
   ${[['general','Ürün bilgileri'],['content','Açıklamalar'],['stock','Stok ve pazaryerleri']].map(([id,label],index)=>`<button type="button" id="manual-tab-${id}" role="tab" aria-controls="manual-panel-${id}" aria-selected="${index===0}" tabindex="${index===0?0:-1}" class="btn" data-manual-tab="${id}">${label}</button>`).join('')}
  </nav>
  <div class="manual-product-panels">
   <section id="manual-panel-general" role="tabpanel" aria-labelledby="manual-tab-general" data-manual-panel="general">
    <fieldset><legend>Ürün kimliği</legend><div class="manual-field-grid">
     ${input('title','Ürün adı','maxlength="500" required')}
     ${input('sku','Stok kodu','maxlength="180" required')}
     ${input('barcode','Barkod','maxlength="32" inputmode="numeric"')}
     ${input('brand','Marka','maxlength="180"')}
     ${input('model','Model','maxlength="180"')}
     <div><label for="detailed-categoryId">Mağaza kategorisi</label>${stockCategorySearch()}</div>
    </div></fieldset>
    <fieldset><legend>Tanımlayıcı ve lojistik bilgiler</legend><div class="manual-field-grid">
     ${Object.entries(manualProductDetails).map(([name,label])=>input(name,label,
      ['desi','weightKg','widthCm','heightCm','depthCm'].includes(name)?'maxlength="12" inputmode="decimal" pattern="[0-9]{1,7}([.,][0-9]{1,3})?"':
      name==='gtin'?'maxlength="14" inputmode="numeric"':name==='origin'?'maxlength="2" placeholder="TR" pattern="[A-Za-z]{2}"':name==='mpn'?'maxlength="180"':'maxlength="500"')).join('')}
    </div></fieldset>
   </section>
   <section id="manual-panel-content" role="tabpanel" aria-labelledby="manual-tab-content" data-manual-panel="content" hidden>
    <fieldset><legend>Açıklamalar</legend><div class="manual-field-grid">
     ${manualDescriptionLabels.map((label,index)=>`<label>${label}<textarea name="description${index}" maxlength="8000" rows="${index===0?5:2}"></textarea></label>`).join('')}
    </div></fieldset><p class="form-help">${newProductWorkflow?'Ürün kaydedilince stok kartı oluşturulur. Devamında görselleri yükleyip pazaryeri ilanlarını hazırlayabilirsiniz.':'Galeriye görsel yüklemek için kaydettiğiniz ürünün Görseller ve Açıklamalar sekmesini açın.'}</p>
   </section>
   <section id="manual-panel-stock" role="tabpanel" aria-labelledby="manual-tab-stock" data-manual-panel="stock" hidden>
    <fieldset><legend>${marketplaceStockOnly?'Pazaryeri bağlantısı':'Başlangıç stoğu'}</legend><div class="manual-field-grid">
     ${marketplaceStockOnly?'':input('quantity',horoz?'Ortak stok':'Mağaza stoğu','type="number" value="0" step="1" min="-100000000" max="100000000" required')}
     <label>Stok takibi<select name="tracking"><option value="manual">${marketplaceStockOnly?'Yeni ilan hazırlayacağım':'Manuel takip'}</option>${online?'<option value="live">Mevcut pazaryeri ilanlarıyla eşleştir</option>':''}</select></label>
    </div></fieldset>
    <fieldset data-market-selection hidden disabled><legend>Eşleştirilecek pazaryerleri</legend>${marketplaces}
     <p class="form-help">Seçili pazaryerlerinde ürün kodu aranır. Başarılı eşleşmeden sonra stok pazaryerinden okunur.</p>
    </fieldset>
   </section>
  </div>
  <footer class="manual-product-footer">
   <p class="form-error" role="alert"></p>
   <button type="submit" class="btn">Kaydet</button>
   <button type="submit" class="btn primary" data-save-and-open>${newProductWorkflow?'Kaydet ve devam et':'Kaydet ve kartı aç'}</button>
  </footer>
 </form>`;
}

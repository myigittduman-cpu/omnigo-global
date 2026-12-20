import {productDescriptionEditor} from './product-description-editor.js';
import {esc} from './ui.js';
import {marketplaceLogo} from './marketplace-branding.js';
import {stockCategorySearch} from './stock-category-search.js';

const currencies=[['TRY','TRY · Türk lirası'],['USD','USD · ABD doları'],['EUR','EUR · Euro'],['CHF','CHF · İsviçre frangı'],
 ['GBP','GBP · Sterlin'],['JPY','JPY · Japon yeni'],['CNY','CNY · Çin yuanı'],['RUB','RUB · Rus rublesi'],['IRR','IRR · İran riyali'],
 ['MAD','MAD · Fas dirhemi'],['SAR','SAR · Suudi riyali'],['AED','AED · BAE dirhemi'],['RON','RON · Rumen leyi'],
 ['BGN','BGN · Bulgar levası'],['CZK','CZK · Çek korunası']];

const captions={
 rate:'Bir birim dövizin kaç Türk lirası olduğunu girin. Pazaryerlerine gönderilecek TL tutarı bu kurla hesaplanır.',
 discountValue:'Seçtiğiniz yönteme göre indirim tutarını, yüzdesini veya indirimli satış fiyatını girin.',
 currency:'Fiyatları bu para biriminde girin. TL karşılıkları ilanlara ve stok kartına kaydedilir.',
 status:'Pasif ürünün ilanı taslak olarak tutulur.',
 categoryId:'Stok kartının mağaza kategorisini seçin. Pazaryeri kategorileri ilgili sekmede ayrıca seçilir.',
 productType:'Standart, tek barkodla takip edilen üründür.',
 sku:'Bu kod stok kartını tanımlar ve sonraki pazaryeri aktarımlarında eşleştirme için kullanılır.',
 title:'Ortak ilan başlığıdır. Her pazaryerinde ayrıca düzenlenebilir.',
 brand:'Üreticinin ürün üzerinde kullandığı marka adını girin.',
 barcode:'Paket üzerindeki gerçek EAN veya GTIN kodunu yazın. Bazı kanallar bu kodu zorunlu tutar.',
 gtin:'Varsa ürünün uluslararası ticari ürün numarasını yazın.',
 invoiceTitle:'Faturada kullanacağınız ürün adını yazın.',
 origin:'Ürünün menşe ülkesini iki harfli kodla girin. Örneğin TR.',
 amount:'İlan oluşturulurken tüm seçili kanallara başlangıç adedi olarak iletilir.',
 description0:'Ürünün müşteriye gösterilecek ortak açıklamasıdır. Kanal sekmesinde değiştirilebilir.',
 images:'Dosyaları yükleyip sıralayın. İlk görsel kapaktır.'
};

function field(name,label,control,required=false){
 const help=captions[name]||label+' bilgisi stok kartında saklanır.';
 return '<div class="detailed-product-field"><div class="detailed-product-label"><label for="detailed-'+name+'">'+esc(label)+
  (required?' <span class="listing-required-mark">* Zorunlu</span>':'')+'</label>'+
  '<span class="detailed-product-help"><button class="product-field-help" type="button" aria-label="'+esc(label+' açıklaması')+
  '" aria-describedby="product-help-'+name+'">?</button><span class="product-help-tooltip" id="product-help-'+name+
  '" role="tooltip">'+esc(help)+'</span></span></div>'+control+'</div>';
}

function input(name,label,attributes='',required=false){
 return field(name,label,'<input id="detailed-'+name+'" name="'+name+'" '+attributes+(required?' required':'')+'>',required);
}

function select(name,label,options,required=false,attributes=''){
 return field(name,label,'<select id="detailed-'+name+'" name="'+name+'" '+attributes+(required?' required':'')+'>'+
  options.map(([value,text])=>'<option value="'+esc(value)+'">'+esc(text)+'</option>').join('')+'</select>',required);
}

const heading=(id,label,index)=>'<button type="button" id="manual-tab-'+id+'" role="tab" aria-controls="manual-panel-'+id+
 '" aria-selected="'+(index===0)+'" tabindex="'+(index===0?0:-1)+'" class="btn" data-manual-tab="'+id+'">'+label+'</button>';

function section(id,index,content){
 return '<section id="manual-panel-'+id+'" role="tabpanel" aria-labelledby="manual-tab-'+id+
 '" data-manual-panel="'+id+'" '+(index?'hidden':'')+'>'+content+'</section>';
}

export function detailedProductView(details,descriptions){
 const tabs=[['general','Genel'],['content','Görseller & Açıklamalar'],['quick','Hızlı Ürün Ekle'],['marketplaces','Pazaryerleri']];
 const text='maxlength="500"';
 const decimal='maxlength="12" inputmode="decimal" pattern="[0-9]{1,7}([.,][0-9]{1,3})?"';
 const money='maxlength="18" inputmode="decimal"';
 const general='<div class="detailed-general-layout"><div><fieldset class="product-required-group"><legend>Zorunlu Alanlar</legend><div class="manual-field-grid">'+
  select('status','Durum',[['active','Aktif'],['draft','Pasif · Taslak']],true)+select('productType','Ürün tipi',[['standard','Normal ürün']],true)+
  field('categoryId','Mağaza kategorisi',stockCategorySearch({required:true}),true)+
  input('sku','Ürün kodu','maxlength="180"',true)+input('title','İlan başlığı',text,true)+input('brand','Marka','maxlength="180"',true)+
  '</div></fieldset><fieldset class="product-extra-group"><legend>Ek Alanlar</legend><div class="manual-field-grid">'+
  input('barcode','Barkod','maxlength="32" inputmode="numeric"')+input('model','Model','maxlength="180"')+
  Object.entries(details).map(([name,label])=>input(name,label,
   ['desi','weightKg','widthCm','heightCm','depthCm'].includes(name)?decimal:
    name==='gtin'?'maxlength="14" inputmode="numeric"':name==='origin'?'maxlength="2" placeholder="TR" pattern="[A-Za-z]{2}"':
    name==='mpn'?'maxlength="180"':name==='expiry'?'type="date"':name==='packageCount'?'type="number" min="1" step="1" max="1000"':
    name==='secondaryShippingPrice'?money:text)).join('')+
  '</div></fieldset></div><div><fieldset><legend>Fiyat Alanları</legend><div class="manual-field-grid">'+
  select('currency','Para birimi',currencies)+select('vat','KDV (%)',[['','Seçin'],['0','0'],['1','1'],['10','10'],['20','20']],true)+
  input('purchasePrice','Alış fiyatı',money)+input('criticalPrice','Kritik satış fiyatı',money)+input('salePrice','Ortak satış fiyatı',money)+
  '<div class="detailed-rate-fields" data-rate-fields hidden>'+input('rate','1 birim için TL kuru','maxlength="13" inputmode="decimal"')+
  '<button type="button" class="btn" data-refresh-rate>TCMB satış kurunu getir</button><p class="form-help" data-rate-status role="status"></p></div>'+
  select('discountType','n11 indirim türü',[['none','İndirim yok'],['amount','İndirim tutarı'],['percent','İndirim oranı (%)'],['sale_price','İndirimli fiyat']])+
  '<div data-discount-field hidden>'+input('discountValue','n11 indirim değeri',money)+'</div><p class="form-help" data-price-preview role="status"></p>'+
  '<div class="detailed-channel-prices" data-channel-prices></div></div></fieldset></div><div><fieldset><legend>Stok Adedi</legend><div class="manual-field-grid">'+
  input('amount','İlk ilan stok adedi','type="number" value="0" min="0" max="100000000" step="1"',true)+
  '</div></fieldset><fieldset><legend>Bağlantı sağlanacak platformlar</legend><div class="publication-channel-selection" data-detailed-platforms></div><p class="form-help" data-platform-status role="status"></p>'+
  '<button type="button" class="btn" data-open-requirements hidden>Pazaryeri koşullarını gör</button></fieldset></div></div>';
 const content='<fieldset class="product-required-group"><legend>Görseller & Açıklamalar</legend><div class="manual-field-grid">'+
  field('images','Ürün görselleri','<input id="detailed-images" type="file" accept="image/png,image/jpeg,image/webp" multiple data-detailed-images><p class="form-help">En fazla 12 PNG, JPEG veya WebP dosyası. Dosya başına 5 MB.</p><div class="detailed-image-link"><label>Görsel bağlantısı<input type="url" maxlength="2048" placeholder="https://" data-image-link></label><button type="button" class="btn" data-add-image-link>Bağlantıyı ekle</button></div><ol class="stock-content-gallery" data-detailed-gallery></ol>',true)+
  productDescriptionEditor(descriptions)+'</div></fieldset>';
 const quick='<fieldset><legend>Ürün bağlantısından getir</legend><div class="manual-field-grid">'+
  input('sourceUrl','Pazaryeri ürün bağlantısı','type="url" placeholder="https://" maxlength="2048"')+
  '</div><div class="product-editor-actions"><button type="button" class="btn primary" data-source-preview>Ürün bilgilerini getir</button></div>'+
  '<p class="form-help" data-source-status role="status"></p><div data-source-result></div></fieldset>';
 return '<form class="form-grid manual-product-form detailed-product-form" data-manual-product novalidate>'+
  '<nav class="product-workspace-tabs" role="tablist" aria-label="Yeni ürün bölümleri">'+tabs.map(([id,label],index)=>heading(id,label,index)).join('')+'</nav>'+
  '<div class="manual-product-panels">'+section('general',0,general)+section('content',1,content)+section('quick',1,quick)+
  section('marketplaces',1,'<p class="form-help">Bir alanı seçerek düzenleyebilirsiniz. Kaydettiğinizde stok kartı oluşturulur. İlanı göndermeden önce pazaryeri kategorisini ve o kategoriye ait zorunlu özellikleri sonraki adımda doğrulayın.</p><div data-platform-preview></div>')+
  '</div><footer class="manual-product-footer"><p class="form-error" role="alert"></p><button type="submit" class="btn primary">Kaydet ve pazaryerlerine devam et</button></footer></form>';
}

export function detailedPlatformOptions(channels){
 return channels.map(channel=>'<label><input type="checkbox" name="listingProvider" value="'+esc(channel.id)+'">'+
  '<span class="publication-marketplace">'+(marketplaceLogo(channel.label)||'')+esc(channel.label)+'</span></label>').join('');
}

export function detailedChannelPrices(channels){
 return channels.map(channel=>input('price-'+channel.id,channel.label+' satış fiyatı','maxlength="18" inputmode="decimal" placeholder="Ortak fiyatı kullan"')).join('');
}

export function detailedPlatformPreview({common,rows}){
 const controls=list=>list.map(({field,label})=>'<button type="button" class="btn" data-correct-field="'+esc(field)+'"><span class="publication-missing">'+esc(label)+'</span></button>').join('');
 if(!rows.length)return '<button type="button" class="btn" data-select-platforms>Genel bölümünden pazaryeri seçin</button>';
 const shared=common.length?'<fieldset class="product-required-group"><legend>Ortak alanlar</legend><div class="manual-field-grid">'+controls(common)+'</div></fieldset>':'';
 return shared+'<div class="manual-field-grid">'+rows.map(({channel,missing,later})=>
  '<fieldset><legend><span class="publication-marketplace">'+(marketplaceLogo(channel.label)||'')+esc(channel.label)+'</span></legend>'+
  '<div class="detailed-product-field">'+controls(missing)+
  '<strong>Kaydettikten sonra doğrulayın</strong><ul class="publication-missing">'+later.map(label=>'<li>'+esc(label)+'</li>').join('')+'</ul>'+
  (channel.id==='koctas'?'<small>Katalogda barkod eşleşmesi gerekir.</small>':
   channel.id==='pttavm'?'<small>Yalnızca ayrı kategori özelliği gerektirmeyen ürünler.</small>':'<small>Zorunlu özellikler kategori seçilince görünür.</small>')+
  '</div></fieldset>').join('')+'</div>';
}

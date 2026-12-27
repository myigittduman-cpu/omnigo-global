import {originField,bindOriginField,publicationChannelIds,mountListingGalleryPicker,mountPublicationBatch,publicationPreparation,publicationDraftDefaults,publicationGalleryImages,publicationImageLimit} from './new-product-publication.js';
import {listingImageField,mountImageSelection,bindSellerImageLinks} from './listing-image-selection.js';
import {bindListingScreen,listingMissingFields,listingMissingText,listingReviewMessage,markRequiredLabel,sellerFields,sellerValues} from './listing-draft-details.js';
import * as storeCategories from './listing-store-category-fields.js';
import {listingSourceDefaults,offerDefaults,verifiedOrigin} from './listing-card-defaults.js';
import {acceptDialogFieldDefaults} from './dialog-drafts.js';
import {categoryControls,bindCategoryFields} from './listing-category-fields.js';
import {mountMarketplacePublication,n11BarcodeValue,publicationFields} from './trendyol-publication.js';
import {directDraftData,directDraftFields,directDraftImages,hasValidGtin,mountDirectListing} from './direct-listing-publication.js';
import {listingResult,mountDeliveryChoices,mountN11CatalogMatch} from './detailed-listing.js';
import {api} from './api.js';
import {contentError,loadingState} from './content-state.js';
import {parseMoneyAmount,displayMoneyAmount} from './money-value.js';
import {esc,icon} from './ui.js';
import {marketplaceLogo} from './marketplace-branding.js';

const cell=(name,value,aria,attributes='')=>`<input name="${name}" value="${esc(value??'')}" aria-label="${aria}" ${attributes}>`;
const numeric='type="number" min="0" max="100000000" step="1"';
const ean13Channels=new Set(['hepsiburada','koctas','mediamarkt','teknosa']);
const sellerBarcodeChannels=new Set(['pttavm','pazarama']);
function requiredListingFields(details){
 const selectingCatalog=hasN11Catalog(details);
 const names=new Set();
 const category=details.querySelector('[name=categoryId]');
 if(details.querySelector('[data-direct-dialog]')&&!category.value.trim())names.add('Pazaryeri kategorisi');
 const images=details.querySelector('[name=images],[name=directImages]');
 if(images&&!selectingCatalog&&!images.value.trim())names.add('Ürün görselleri');
 for(const identity of details.querySelectorAll('[data-missing-identity]'))names.add(identity.dataset.missingIdentity);
 if(selectingCatalog&&details.querySelector('[data-n11-gtin="missing"]'))names.add('Stok kartında geçerli GTIN');
 for(const label of details.querySelectorAll('[data-listing-incomplete]'))label.removeAttribute('data-listing-incomplete');
 for(const label of details.querySelectorAll('label:has(.listing-required-mark:not([hidden]))')){
  const field=[...label.querySelectorAll('input,textarea,select')].find(input=>!input.closest('[hidden]')&&input.value!=='__custom');
  if(!field||(selectingCatalog&&field.closest('[data-listing-features]'))||(selectingCatalog&&(field===images||field.name==='title'))||
   (field.name==='shippingTemplate'&&details.querySelector('[name="seller.shippingChoice"]')?.value==='İkinci şablon'))continue;
  const value=field.matches('[data-direct-category], [data-direct-search], [data-category-shortcut]')
   ?category.value:field.matches('[data-value-search]')?field.closest('[data-value-picker]').querySelector('select').value:field.value;
  if(String(value).trim()!=='')continue;
  label.dataset.listingIncomplete='';
  const name=label.querySelector('.listing-required-mark').parentElement.textContent.replace('* Zorunlu','').trim();
  if(field!==images)names.add(name);
 }
 return [...names];
}
function hasN11Catalog(details){
 const value=details.querySelector('[name="seller.catalogId"]')?.value??'';
 return /^[1-9][0-9]*$/.test(value.trim());
}

function validSellerBarcode(value){
 return hasValidGtin(value)||typeof value==='string'&&/^[A-Za-z0-9._-]{1,40}$/.test(value)&&/[A-Za-z]/.test(value);
}

export function validN11Barcode(value){
 return value===''||hasValidGtin(value)||typeof value==='string'&&
  /^(?=.*[A-Za-zÇĞİÖŞÜçğıöşü])[A-Za-zÇĞİÖŞÜçğıöşü0-9._-]{1,40}$/u.test(value);
}

export function validChannelBarcode(value,cardBarcode){
 return value===''?hasValidGtin(cardBarcode):validSellerBarcode(value);
}

export function pttavmDraftDefaults(item,draft){
 const seller=draft?.sellerFields;
 const volume=String(seller?.volume??item.manualDetails?.desi??'').trim().replace(',','.');
 const urls=(seller?.imageUrls??'').split(/\r?\n/).map(url=>url.trim()).filter(Boolean);
 const images=draft?.submissionFields?.images;
 return {
  brandId:draft?.brandId?.trim()||item.brand||'',
  desi:draft?.submissionFields?.desi??volume,
  images:images?.length?images:(urls.length&&urls.every(url=>url.startsWith('https://'))?urls:undefined)
 };
}

const assistedChannels=new Set(['hepsiburada','idefix','pttavm','pazarama','trendyol','amazontr','mediamarkt','teknosa']);
const firstText=(...values)=>values.find(value=>typeof value==='string'&&value.trim())??'';
const marketplaceCode=value=>Number.isSafeInteger(value)&&value>0?String(value):firstText(value);
// Resolve a channel-local view before rendering. Do not mutate the card or reapply
// suggestions when a publication job refreshes while the user is editing.
export function listingEditorDefaults({channel,item,draft,product,hepsiburada,listingDefaults,detailed}){
 const hb=channel.id==='hepsiburada';
 const newHb=hb&&!hepsiburada?.prefill&&hepsiburada?.matchesCard==null&&item.barcode&&listingDefaults?.newHepsiburada?.barcode===item.barcode;
 const source=hb?(newHb?listingDefaults.newHepsiburada:hepsiburada?.prefill):listingDefaults?.[channel.id];
 if(!detailed||item.removed||!assistedChannels.has(channel.id)||!source||typeof source!=='object'||Array.isArray(source)||
  (hb&&!newHb&&(hepsiburada?.matchesCard!==true||!item.barcode||hepsiburada.barcode!==item.barcode)))return {item,draft};
 const brand=firstText(item.brand,source.brand,hb||channel.id==='pttavm'?source.brandId:'');
 const saved=draft??{};
 const profile=product?.profile;
 const offer=offerDefaults(item,channel,true);
 const terms=hb?(listingDefaults?.hepsiburadaTerms??{}):source;
 const sourceCategory=marketplaceCode(source.categoryId);
 const categoryId=firstText(saved.categoryId,channel.categoryId,sourceCategory);
 const sameCategory=Boolean(categoryId&&categoryId===sourceCategory);
 const initial={...saved,
  title:firstText(saved.title,channel.title,item.title),
  brandId:firstText(saved.brandId,hb||channel.id==='pttavm'?brand:marketplaceCode(source.brandId)),
  categoryId,description:firstText(saved.description,channel.description,source.description),
  shippingTemplate:firstText(saved.shippingTemplate,source.shippingTemplate),
  vatRate:saved.vatRate??profile?.vatRate??source.vatRate??null,
  quantity:hb&&draft?draft.quantity:saved.quantity??profile?.quantity??offer.quantity??terms.quantity??null,
  priceCents:hb&&draft?draft.priceCents:saved.priceCents??profile?.prices?.[channel.id]??offer.priceCents??terms.priceCents??null
 };
 const section=channel.direct?'publicationDraft':'submissionFields';
 const original=saved[section]??{};
 const fields={...original};
 const inputs=channel.direct?['condition','logisticClass','leadTime']:['preparingDay','desi','origin','warranty','weight'];
 for(const key of inputs){
  const suggested=source[section]?.[key]??source.values?.[key];
  if(suggested!=null&&(fields[key]==null||fields[key]===''))fields[key]=suggested;
 }
 if(sameCategory){
  if(channel.direct){
   fields.fields={...source.publicationDraft?.fields,...original.fields};
  }else if(Array.isArray(source.attributes)){
   const attributes=[...(saved.attributes??[])];
   const names=new Set(attributes.map(row=>row.name));
   for(const row of source.attributes){
    if(attributes.length>=50)break;
    if(row?.name&&row.value!=null&&!names.has(row.name)){
     attributes.push({name:row.name,value:row.value});names.add(row.name);
    }
   }
   initial.attributes=attributes;
  }
 }
 const cap=publicationImageLimit(channel);
 const gallery=publicationGalleryImages(product);
 const previous=directDraftImages(original);
 const legacy=channel.id==='pttavm'?pttavmDraftDefaults(item,draft).images:null;
 const suggested=source[section]?.images??source.images;
 const urls=Array.isArray(suggested)?suggested.filter(url=>typeof url==='string'&&/^https:\/\/\S+$/i.test(url)):[];
 if(!previous.length){
  const images=legacy?.length?legacy:gallery.length?gallery:[...new Set(urls)];
  if(images.length)fields.images=images.slice(0,cap);
  else if(channel.direct&&!original.images&&/^https:\/\//.test(item.imageUrl??''))fields.images=[item.imageUrl];
 }
 initial[section]=fields;
 return {item:{...item,brand,listingDefaults:source},draft:initial};
}

function bindChannelBarcode(details,provider,item,signal){
 const {barcode,channelGtinSource}=item;
 const hasCardGtin=hasValidGtin(barcode);
 if(sellerBarcodeChannels.has(provider)){
  if(provider==='pttavm'&&details.querySelector('[data-publication-form]')){
   for(const duplicate of details.querySelectorAll('[name="seller.imageUrls"],[name="seller.volume"]')){
    duplicate.closest('label').hidden=true;
   }
  }
  const field=details.querySelector('[name="seller.barcode"]');
  if(!field)return;
  field.inputMode='text';
  field.maxLength=40;
  field.autocapitalize='off';
  field.spellcheck=false;
  field.placeholder=hasCardGtin?'Stok kartından · '+barcode:'Satıcı barkodu veya EAN girin';
  if(!field.value&&hasCardGtin)field.value=barcode;
  const suggestion=channelGtinSource?field.value:'';
  const source=details.ownerDocument.createElement('small');
  source.className='form-help';
  const describe=()=>{
   source.textContent=suggestion&&field.value===suggestion?'Doğrulanan barkod · '+channelGtinSource:
    hasCardGtin&&field.value===barcode?'Stok kartındaki barkod kullanılır.':
    field.value.trim()?'Bu pazaryerine özel barkod':hasCardGtin?'Boş bırakılırsa kart barkodu kullanılır.':'Kartta geçerli barkod yok. Ürün etiketini veya satıcı panelini kontrol edin.';
  };
  field.after(source);describe();
  field.addEventListener('input',describe,{signal});
  markRequiredLabel(field.closest('label'),!hasCardGtin);
  // A missing value blocks publication, but an incomplete draft can be saved.
  const validate=()=>field.setCustomValidity(!field.value.trim()||validChannelBarcode(field.value.trim(),barcode)?'':'En fazla 40 karakterlik satıcı barkodu veya geçerli bir GTIN girin.');
  field.addEventListener('input',validate,{signal});
  validate();
 }
 if(provider!=='n11')return;
 const field=details.querySelector('[name="n11Barcode"]');
 if(!field)return;
 const catalog=details.querySelector('[name="seller.catalogId"]');
 const hint=details.querySelector('[data-n11-gtin]');
 if(!hasCardGtin)markRequiredLabel(hint,true);
 const update=()=>{
  const selected=hasN11Catalog(details);
  const title=details.querySelector('[name=title]');
  if(title)markRequiredLabel(title.closest('label'),!selected);
  const images=details.querySelector('textarea[name=images]');
  if(images){
   if(!images.hasAttribute('data-default-required'))images.dataset.defaultRequired=String(images.required);
   images.required=!selected&&images.dataset.defaultRequired==='true';
   markRequiredLabel(images.closest('label'),!selected);
  }
  field.closest('label').hidden=selected;
  hint.hidden=!selected;
  field.setCustomValidity(selected||validN11Barcode(n11BarcodeValue(field.value))?'':'En fazla 40 karakterlik satıcı barkodu veya geçerli bir GTIN girin.');
 };
 catalog?.addEventListener('input',update,{signal});
 field.addEventListener('input',update,{signal});
 update();
}

function trendyolIdentity(item,submission,product,saved){
 const hasCardBarcode=hasValidGtin(item.barcode);
 const placeholder=hasCardBarcode?'Stok kartından · '+item.barcode:'Trendyol ürün barkodunu girin';
 const barcodeHint=saved?.trendyolBarcode?'Kayıtlı Trendyol barkodu':item.verifiedGtin?'Doğrulanan barkod · '+item.channelGtinSource:
  hasCardBarcode?'Boş bırakılırsa kart barkodu kullanılır.':'Ürün etiketini veya Trendyol satıcı panelini kontrol edin.';
 const known=verifiedOrigin([product?.origin||item.manualDetails?.origin]);
 const source=item.sourceOrigin;
 const conflict=known&&source&&known!==source;
 const selected=saved?.origin?verifiedOrigin([saved.origin]):conflict?'':known||source;
 const originHint=conflict?'Kart ve kaynak ilanın menşeleri farklı. Ürün etiketini kontrol edin.':
  saved?.origin&&selected?'Kayıtlı Trendyol taslağı':known?'Stok kartında kayıtlı menşe':source?'Kaynak ilanda belirtilen menşe':'Ürün etiketindeki üretim ülkesini seçin.';
 if(!submission.trendyolBarcode){
  if(hasCardBarcode)submission.trendyolBarcode=item.barcode;
  else if(hasValidGtin(item.verifiedGtin))submission.trendyolBarcode=item.verifiedGtin;
 }
 return originField(selected,true,originHint)+
  '<label>Trendyol ürün barkodu'+(hasCardBarcode?'':' *')+'<input name="trendyolBarcode" maxlength="40" placeholder="'+esc(placeholder)+'"'+(hasCardBarcode?'':' required')+'><small class="form-help">'+esc(barcodeHint)+'</small></label>';
}

function variantRow(row,id){
 return `<tr data-variant-row>
  <td>${cell('name-'+id,row.name,'Seçenek bileşimi','maxlength="180" required')}</td>
  <td>${cell('sku-'+id,row.sku,'Varyant stok kodu','maxlength="180" required')}</td>
  <td>${cell('barcode-'+id,row.barcode,'Varyant barkodu','maxlength="14" inputmode="numeric"')}</td>
  <td>${cell('quantity-'+id,row.quantity??0,'Varyant stok adedi',numeric+' required')}</td>
  <td>${cell('price-'+id,displayMoneyAmount(row.priceCents),'Varyant satış fiyatı','maxlength="20" inputmode="decimal"')}</td>
  <td><button type="button" class="btn secondary" data-remove-variant>Kaldır</button></td>
 </tr>`;
}
function variantValues(form){
 return [...form.querySelectorAll('[data-variant-row]')].map(row=>{
  const [name,sku,barcode,quantity,price]=[...row.querySelectorAll('input')].map(field=>field.value);
  return {name,sku,barcode,quantity:Number(quantity),priceCents:parseMoneyAmount(price,{optional:true})};
 });
}
function errorAndStatus(){
 return '<p class="form-error" role="alert" data-editor-error></p><p role="status" data-editor-status></p>';
}
function listingCardIdentity(channel,item,hasChannelEan){
 const publishes=channel.direct||publicationChannelIds.has(channel.id);
 const needsCardGtin=publishes&&!hasChannelEan&&!['ciceksepeti','trendyol','n11'].includes(channel.id);
 const needsEan13=ean13Channels.has(channel.id);
 const mark='<span class="listing-required-mark">* Zorunlu</span>';
 const barcodeLabel=needsCardGtin?(needsEan13?'Barkod (EAN-13)':'Barkod (GTIN)'):'Barkod';
 const needsBarcode=needsCardGtin&&(!hasValidGtin(item.barcode)||(needsEan13&&item.barcode.length!==13));
 const identity=(name,value,required,missing)=>'<span'+(missing?' class="publication-missing" data-missing-identity="'+name+'"':'')+'>'+
  name+(required?' '+mark:'')+': '+esc(value||'—')+'</span>';
 return '<p>'+identity('Stok kodu',item.sku,publishes,publishes&&!item.sku?.trim())+' · '+
  identity(barcodeLabel,item.barcode,needsCardGtin,needsBarcode)+' · Marka: '+esc(item.brand||'—')+'</p>';
}
function draftForm(channel,saved,locked,item,storeRules,schema,hepsiburada,detailed,product,prefill,draft){
 const defaults=prefill?.defaults??offerDefaults(item,channel,storeRules);
 const profile=product?.profile;
 const details=product?.details??{};
 const gallery=(product?.images??[]).map(id=>'gallery:'+id);
 const galleryLimit=publicationImageLimit(channel);
 const dimensions={origin:product?.origin,weight:details.weightKg?.replace(',','.'),desi:details.desi?.replace(',','.')};
 const value=(key,fallback='')=>draft?.[key]??fallback;
 const submission={...(detailed?{...dimensions,images:gallery.slice(0,galleryLimit)}:{}),
  ...(channel.id==='hepsiburada'?hepsiburada.values:{}),...draft?.submissionFields};
 const publicationInputs={
  trendyol:channel.id==='trendyol'?trendyolIdentity(item,submission,product,draft?.submissionFields):'',
  n11:'<label>Kargoya hazırlık süresi (gün) *<input name="preparingDay" type="number" min="0" max="30" step="1" required></label>'+
   '<label>n11 satıcı barkodu<input name="n11Barcode" maxlength="40" placeholder="İsteğe bağlı">'+
   '<small>Boş bırakırsanız kart barkodu kullanılır. Barkodsuz ürünler stok koduyla gönderilir.</small></label>'+
   (hasValidGtin(item.barcode)?'<p class="form-help" data-n11-gtin="valid" hidden>Katalog eşleştirmesinde stok kartının geçerli GTIN’i kullanılır.</p>':
    '<p class="form-help" data-n11-gtin="missing" hidden>Stok kartı GTIN’i * · Katalog eşleştirmesi için kartta geçerli bir GTIN gerekir.</p>'),
  idefix:'<label>Kargoya hazırlık süresi (gün) *<input name="preparingDay" type="number" min="0" max="30" step="1" required></label>',
  hepsiburada:'<label>Garanti süresi (ay) *<input name="warranty" type="number" min="0" max="240" step="1" required></label><label>Paket ağırlığı (kg) *<input name="weight" type="number" min="0.01" max="300" step="0.01" required></label>',
  koctas:'<label>Koçtaş ürün durumu *<input name="condition" maxlength="30" pattern="[A-Za-z0-9_-]+" required></label><label>Kargoya hazırlık süresi (gün) *<input name="preparingDay" type="number" min="0" max="30" step="1" required></label>',
  pttavm:'<label>Paket desisi *<input name="desi" type="number" min="0.01" max="300" step="0.01" placeholder="Paket desisini girin" required></label>',
  pazarama:'<label>Paket desisi *<input name="desi" type="number" min="1" max="300" step="1" required></label>'
 };
 const publication=Object.hasOwn(publicationInputs,channel.id)&&!locked;
 const labels={categoryId:'Pazaryeri kategori kodu',brandId:channel.id==='hepsiburada'?'Hepsiburada marka adı':'Pazaryeri marka kodu',shippingTemplate:channel.id==='koctas'?'Koçtaş lojistik sınıfı':'Teslimat şablonu'};
 const ptt=channel.id==='pttavm'?pttavmDraftDefaults(item,draft):null;
 if(ptt){
  labels.brandId='PTT AVM marka adı';
  submission.desi=Number(ptt.desi)>0?ptt.desi:'';
  if(!submission.images?.length&&ptt.images)submission.images=ptt.images;
 }
 const inputValue=name=>{
  if(name==='brandId'&&ptt)return ptt.brandId;
  if(name==='brandId'&&channel.id==='hepsiburada')return value(name,item.brand);
  return value(name,name==='categoryId'&&(storeRules||channel.direct)?channel.categoryId:'');
 };
 const catalogOffer=channel.id==='koctas';
 const standardPublication=publicationChannelIds.has(channel.id)&&!catalogOffer;
 const descriptionRequired=standardPublication||channel.id==='ciceksepeti';
 const unused=channel.direct?Object.keys(labels):catalogOffer?(storeRules?['brandId']:['categoryId','brandId']):channel.id==='pttavm'?['shippingTemplate']:[];
 const requiredKeys={
  n11:['categoryId','shippingTemplate'],hepsiburada:['categoryId','brandId'],
  pazarama:['categoryId','brandId'],idefix:['categoryId','brandId'],
  pttavm:['categoryId','brandId'],koctas:['shippingTemplate'],trendyol:['categoryId','brandId']
 }[channel.id]||[];
 return `<details class="product-channel-draft">
  <summary><span class="product-channel-brand" aria-hidden="true">${marketplaceLogo(channel.label)||icon('channels')}</span>
   <span class="product-channel-name">${esc(channel.label)}</span>
   <span class="product-channel-state" data-draft-state>${saved?'Taslak kayıtlı':'Taslak yok'}</span>
   <span class="publication-missing" data-draft-missing></span>
   <span class="product-channel-chevron" aria-hidden="true"></span></summary>
  <div class="product-channel-content">
  <form class="form-grid" id="listing-draft-${esc(channel.id)}" data-listing-draft>
   <fieldset ${locked?'disabled':''}>
    <legend>İlan bilgileri</legend>
    ${listingCardIdentity(channel,item,sellerBarcodeChannels.has(channel.id)&&schema?.barcode?.channelOnly)}
    <div class="manual-field-grid product-listing-fields">
     <label class="product-field-wide">İlan başlığı${standardPublication||channel.direct?' *':''}<input name="title" maxlength="500" value="${esc(value('title',channel.title))}"></label>
     ${Object.entries(labels).map(([name,label])=>`<label ${unused.includes(name)&&(channel.direct||!draft?.[name])?'hidden':''}>${label}${requiredKeys.includes(name)?' *':''}<input name="${name}" maxlength="120" value="${esc(inputValue(name))}"></label>`).join('')}
     ${catalogOffer?'<p class="form-help">Koçtaş kataloğundaki ürünü kartın EAN barkoduyla bulup teklif hazırlayın.</p>':''}
     ${channel.id==='pttavm'?'<p class="form-help">PTT AVM’nin en alt kategori kodunu girin. Bu gönderim yalnız ayrı kategori özelliği gerektirmeyen ürünleri destekler.</p>':''}
     ${channel.direct?directDraftFields(channel,item,detailed,draft):(storeRules?storeCategories.categoryControls:categoryControls)(channel.id,item,detailed)}
     ${storeRules?sellerFields(schema,draft,item,{hideVariants:detailed,catalogSku:hepsiburada.catalogSku,hepsiburada:detailed&&channel.id==='hepsiburada'}):''}
     ${channel.id==='trendyol'?'<button type="button" class="btn secondary" data-category-load>Trendyol kategori listesini aç</button><label class="product-field-wide" hidden data-category-picker>Trendyol kategori yolu<select></select></label>':''}
     <label>${profile?'İlk ilan stok adedi':'Stok adedi'} *<input name="quantity" ${numeric} ${profile?'readonly':''} value="${esc(draft?draft.quantity:profile?.quantity??defaults.quantity)}"></label>
     <label>Satış fiyatı (₺) *<input name="price" maxlength="20" inputmode="decimal" value="${esc(displayMoneyAmount(draft?draft.priceCents:profile?.prices?.[channel.id]??defaults.priceCents))}"></label>
     <label ${channel.direct?'hidden':''}>KDV (%)${standardPublication?' *':''}<input name="vatRate" type="number" min="0" max="100" step="1" value="${esc(value('vatRate',profile?.vatRate??''))}"></label>
     <label class="product-field-half">Pazaryerine özel açıklama${descriptionRequired?' *':''}<textarea name="description" maxlength="8000" rows="4">${esc(value('description',channel.description))}</textarea>${channel.id==='ciceksepeti'?'<small>Yayın için en az 30 karakter düz metin girin.</small>':''}</label>
     <label class="product-field-half" ${channel.direct||(catalogOffer||channel.id==='pttavm')&&!draft?.attributes?.length?'hidden':''}>Kategori özellikleri<textarea name="attributes" rows="4" maxlength="18500" placeholder="Her satıra Özellik: değer yazın.">${esc((draft?.attributes||[]).map(attribute=>attribute.name+': '+attribute.value).join('\n'))}</textarea></label>
    </div>
    ${detailed?'':'<div class="product-editor-actions"><button type="submit" class="btn primary">Taslağı kaydet</button></div>'}
   </fieldset>${detailed&&!locked?'':errorAndStatus()}
  </form>${channel.direct&&!locked?`<section data-direct-actions>
   <p class="form-help" role="status" data-direct-job></p>
   <div class="product-editor-actions">
    <button type="button" class="btn secondary" data-direct-preview>Taslağı doğrula</button>
    <button type="button" class="btn primary" disabled data-direct-submit>İlanı gönder</button>
   </div><div role="status" data-direct-result></div>
  </section>`:''}${publication?`<form class="form-grid stock-publication-form" data-publication-form>
   <fieldset><legend>Canlı ilan gönderimi</legend>
   <p class="form-help">Kategori kurallarına uygun görselleri seçip ilan taslağını kaydedin.</p>
   <p role="status" data-publication-status></p>
   <div class="manual-field-grid product-publication-fields">
    ${publicationInputs[channel.id].replace(/<input name="([^"]+)"/g,(_input,name)=>'<input name="'+name+'" value="'+esc(submission[name]??'')+'"')}
    ${channel.id==='trendyol'?'<p class="form-help">Galeri görselleri 1200 × 1800 piksel ve 96 DPI olarak hazırlanır. En çok 8 görsel seçin.</p>':''}
    ${channel.id==='hepsiburada'?'<p class="form-help product-field-wide">'+
      (hepsiburada.matchesCard===false?'Hepsiburada barkodu '+esc(hepsiburada.barcode)+' ile kartın barkodu farklı. Barkodu kutu etiketinden doğrulayın. ':'')+
      'Garanti süresini ürünün garanti belgesinden, paket ağırlığını kapalı paketin tartımından veya tedarikçinin brüt ağırlık kaydından alın.</p>':''}
    ${channel.id==='koctas'?'':listingImageField('images',submission.images??[],{required:!detailed,maxLength:detailed?24600:16500})}
   </div><div class="product-editor-actions"><button type="button" class="btn" data-save-publication>Taslağı kaydet</button><button type="submit" class="btn primary" disabled>${channel.id==='koctas'?'Katalogda ara':'İlanı gönder'}</button></div></fieldset>
  </form>`:''}${detailed&&!locked?`<footer class="detailed-listing-footer">${errorAndStatus()}<div class="product-editor-actions">
   <button type="submit" form="listing-draft-${esc(channel.id)}" class="btn" data-listing-save>Taslağı kaydet</button>
   <button type="submit" form="listing-draft-${esc(channel.id)}" class="btn primary" data-listing-save data-save-and-publish>Kaydet ve aktar</button></div></footer>`:''}</div></details>`;
}
function draftValues(form,provider){
 const source=new FormData(form);
 const optionalNumber=name=>source.get(name)===''?null:Number(source.get(name));
 const attributes=source.get('attributes').split(/\r?\n/).map(line=>line.trim()).filter(Boolean).map(line=>{
  const index=line.indexOf(':');
  if(index<1)throw new Error('Kategori özelliklerini “Ad: değer” biçiminde girin.');
  return {name:line.slice(0,index).trim(),value:line.slice(index+1).trim()};
 });
 return {provider,...sellerValues(form),...Object.fromEntries(['title','categoryId','brandId','description','shippingTemplate'].map(name=>[name,source.get(name)])),
  quantity:optionalNumber('quantity'),vatRate:optionalNumber('vatRate'),priceCents:parseMoneyAmount(source.get('price'),{optional:true}),attributes};
}
export function bindListingStock(panel,{key,stockSource,signal,alive,fields,notice}){
 // A product refresh is read-only. Draft fields, defaults and save versions belong to the editor.
 const hints=fields.map(field=>{
  const hint=field.ownerDocument.createElement('small');
  hint.hidden=true;
  hint.className='form-help publication-missing';
  field.after(hint);
  return hint;
 });
 function refresh(){
  if(signal.aborted||!alive())return;
  const source=stockSource();
  const quantity=source?.key===key&&!source.removed&&!source.pending?
   source.storeQuantity??source.quantity??source.verifiedTotalQuantity:null;
  const known=Number.isSafeInteger(quantity)&&quantity>=0;
  let mismatch=false;
  fields.forEach((field,index)=>{
   const differs=known&&field.value!==''&&Number(field.value)!==quantity;
   mismatch||=differs;
   const message=differs?'Stok kartında '+quantity+' adet var. İlan adedini kontrol edin.':'';
   hints[index].hidden=!message;
   if(hints[index].textContent!==message)hints[index].textContent=message;
  });
  const message=known?'Stok kartı · '+quantity+' adet'+(mismatch?' · İlan adedi farklı. Aktarımdan önce kontrol edin.':''):
   'Stok kartı adedi doğrulanamadı. Aktarımdan önce stoğu kontrol edin.';
  if(notice.textContent!==message)notice.textContent=message;
  notice.classList.toggle('publication-missing',!known||mismatch);
 }
 panel.addEventListener('stock-listing-source',refresh,{signal});
 for(const field of fields)field.addEventListener('input',refresh,{signal});
 refresh();
 return refresh;
}

export async function mountInventoryProductConfiguration(panel,item,{company,current,signal,onSaved,openContent,newProduct=false,listingPrefill=null,stockSource=()=>item}){
 const url='/inventory/product-configuration?'+new URLSearchParams({company,productKey:item.key});
 const readUrl=listingPrefill?url+'&'+new URLSearchParams({sourceProvider:listingPrefill.source,targetProvider:listingPrefill.target}):url;
 panel.innerHTML=loadingState('İlan bilgileri yükleniyor…');
 const alive=()=>current()&&panel.isConnected;
 try{
  let {version,variants,channels,listingDrafts,sellerFieldSchema,batchPublicationEnabled,publicationProduct,hepsiburadaPublication={values:{}},listingDefaults,listingPrefill:source}=await api(readUrl,'GET',undefined,{signal});
  if(!alive())return;
  const storeRules=batchPublicationEnabled||Object.keys(sellerFieldSchema??{}).length>0;
  const locked=Boolean(item.removed);
  const detailed=batchPublicationEnabled===true;
  const profile=publicationProduct?.profile;
  if(publicationProduct?.details)item={...item,manualDetails:{...item.manualDetails,...publicationProduct.details}};
  const byProvider=new Map(listingDrafts.map(draft=>[draft.provider,draft]));
  let prefill=null;
  if(listingPrefill){
   const target=channels.find(channel=>channel.id===listingPrefill.target);
   if(!detailed||!target||(!target.direct&&!publicationChannelIds.has(target.id)))
    throw new Error('Bu pazaryeri için yeni ilan ekranı kullanılamıyor.');
   prefill=listingSourceDefaults({request:listingPrefill,source,channels,item,profile,draft:byProvider.get(target.id),imageLimit:publicationImageLimit(target)});
   channels=[target];
   item=prefill.card;
  }
  if(detailed){
   channels=channels.filter(channel=>channel.direct||publicationChannelIds.has(channel.id));
   if(profile){const preferred=new Set(profile.providers);channels.sort((a,b)=>Number(preferred.has(b.id))-Number(preferred.has(a.id)));}
  }
  const publicationUrl='/inventory/product-publication?'+new URLSearchParams({company,productKey:item.key});
  const canPrepare=detailed&&!locked&&!prefill&&channels.length>0;
  let next=variants.length,busy=false;
  const editors=new Map();
  const initial=channels.map(channel=>listingEditorDefaults({channel,item,product:publicationProduct,detailed,listingDefaults,
   hepsiburada:hepsiburadaPublication,draft:prefill?.defaults??byProvider.get(channel.id)}));
  const imageNames=new Map(),galleryIds=[...(publicationProduct?.images??[])];
  panel.addEventListener('stock-content-version',event=>{version=Math.max(version,event.detail);},{signal});
  panel.innerHTML=`<div class="stock-product-config">
   ${detailed?'':`<section class="product-editor-section" aria-labelledby="product-variants-title">
    <header class="product-editor-heading"><h3 id="product-variants-title">Varyantlar</h3>
    <p class="form-help">Renk veya ölçü gibi seçenekleri ayrı stok kodu, stok adedi ve fiyatla kaydedin.</p></header>
    <form class="form-grid" data-variant-form>
     <fieldset ${locked?'disabled':''}><legend class="screen-reader">Varyant bilgileri</legend>
      <div class="product-workspace-table" tabindex="0" aria-label="Ürün varyantları"><table class="corporate-table">
       <thead><tr><th scope="col">Seçenek</th><th scope="col">Stok kodu</th><th scope="col">Barkod</th><th scope="col">Stok</th><th scope="col">Satış fiyatı</th><th scope="col">İşlem</th></tr></thead>
       <tbody>${variants.map(variantRow).join('')}<tr data-variant-empty ${variants.length?'hidden':''}><td colspan="6">Henüz varyant eklenmedi.</td></tr></tbody>
      </table></div>
      <div class="product-editor-actions">
       <button type="button" class="btn" data-add-variant>Varyant ekle</button>
       <button type="submit" class="btn primary">Varyantları kaydet</button>
      </div>
     </fieldset>${errorAndStatus()}
    </form>
   </section>`}
   <section data-new-listing class="product-editor-section" aria-labelledby="product-new-listing-title">
    ${prefill?`<header class="product-editor-heading">
     <h3 id="product-new-listing-title">${esc(prefill.target.label)} · Yeni ilan</h3>
     <p class="form-help">Kaynak · ${esc(prefill.from.label)}${byProvider.has(prefill.target.id)?' · Kayıtlı taslak bilgileri korundu.':''}</p>
     <p class="form-help">Bilgileri kontrol edin. Hedef kategoriyi seçince eşleşen özellikler doldurulur, eksik alanları tamamlayabilirsiniz.</p>
     ${profile&&(!profile.active||!profile.providers.includes(prefill.target.id))?'<p class="form-help publication-missing">İlan aktarımı kapalı. Taslağı kaydedebilir, ardından Yeni Pazaryeri İlanı bölümünde bu pazaryerini etkinleştirebilirsiniz.</p>':''}
    </header>`:`<header class="product-editor-heading"><h3 id="product-new-listing-title">${newProduct?'Pazaryerlerine ilan aç':'Yeni pazaryeri ilanları'}</h3>
    <div class="product-editor-actions" data-listing-overview-actions>
     ${canPrepare?'<button type="button" class="btn primary" data-publication-batch>Pazaryerlerine aktar</button>':''}
     <button type="button" class="btn" data-open-product-content>Görseller ve Açıklamalar</button>
    </div>
    <p class="form-help">Düzenlemek için pazaryerine çift tıklayın veya dokunun.</p>
    </header>`}
    <p class="form-help" role="status" data-listing-stock></p>
    ${detailed&&profile&&!locked&&!prefill?'<form class="detailed-publication-settings" data-listing-settings><fieldset><legend>Bağlantı sağlanacak platformlar</legend>'+
     '<label><input type="checkbox" name="active" '+(profile.active?'checked':'')+'> İlan aktarımına açık</label><div class="publication-channel-selection">'+
     channels.map(channel=>'<label><input type="checkbox" name="provider" value="'+esc(channel.id)+'" '+(profile.providers.includes(channel.id)?'checked':'')+'>'+esc(channel.label)+'</label>').join('')+
     '</div><button class="btn" type="submit">Platform seçimini kaydet</button></fieldset>'+errorAndStatus()+'</form>':''}
    ${canPrepare&&!profile?publicationPreparation(channels,item,publicationProduct??{},listingDrafts):''}
    ${canPrepare&&profile?'<div class="product-editor-actions"><button class="btn" type="button" data-prepare-profile>Seçili yeni taslakları hazırla</button>'+errorAndStatus()+'</div>':''}
    <div class="product-channel-list">${channels.map((channel,index)=>draftForm(channel,byProvider.get(channel.id),locked,initial[index].item,storeRules,sellerFieldSchema?.[channel.id],hepsiburadaPublication,detailed,publicationProduct,prefill,initial[index].draft)).join('')||'<p class="form-help">Bu mağazada pazaryeri tanımlı değil.</p>'}</div>
   </section></div>`;
  panel.querySelectorAll('[data-new-listing] label,[data-listing-draft] p').forEach(label=>markRequiredLabel(label));
  if(!prefill)panel.querySelector('[data-open-product-content]').onclick=openContent;
  const preparation=panel.querySelector('[data-publication-preparation]');
  if(preparation)bindOriginField(preparation,alive,signal);
  const prepareProfile=panel.querySelector('[data-prepare-profile]');
  const selected=()=>new Set(profile?.providers??new FormData(preparation).getAll('provider'));
  mountPublicationBatch(panel.querySelector('[data-publication-batch]'),{company,item,channels,current:alive,signal,
   version:()=>version,saved:byProvider,selection:selected,
   editDraft:provider=>{if(alive()&&!busy)editors.get(provider)?.openDraft?.();},
   draftMissing:provider=>requiredListingFields(editors.get(provider).details),
   onPreview:rows=>rows.forEach(row=>editors.get(row.provider)?.review(row))});
  const form=panel.querySelector('[data-variant-form]'),body=form?.querySelector('tbody');
  if(form){
   const add=form.querySelector('[data-add-variant]'),empty=body.querySelector('[data-variant-empty]');
   function countRows(){const count=body.rows.length-1;add.disabled=count>=100;empty.hidden=count!==0;}
   countRows();
   add.onclick=()=>{
    if(busy||!alive())return;
    empty.insertAdjacentHTML('beforebegin',variantRow({},next++));
    empty.previousElementSibling.querySelector('input').focus();
    countRows();
   };
   body.onclick=event=>{
    const remove=event.target.closest('[data-remove-variant]');
    if(busy||!alive()||!remove)return;
    const row=remove.closest('tr'),focus=row.nextElementSibling===empty?row.previousElementSibling:row.nextElementSibling;
    row.remove();countRows();
    (focus?.querySelector('input')??add).focus();
   };
  }
  function setBusy(value){
   busy=value;
   panel.querySelectorAll('fieldset,[data-listing-save]').forEach(control=>{control.disabled=locked||value;});
  }
  async function save(form,payload,message){
   if(!alive()||busy||locked)return false;
   const feedbackHost=form.closest('.product-channel-content')??form;
   const error=feedbackHost.querySelector('[data-editor-error]'),status=feedbackHost.querySelector('[data-editor-status]');
   error.textContent='';status.textContent='';
   try{
    const values=payload();
    setBusy(true);
    const result=await api(url,'PUT',{version,...values},{signal});
    if(alive()){
     version=result.version;
     for(const draft of result.listingDrafts??[])byProvider.set(draft.provider,draft);
     status.textContent=message;
     onSaved(result.version);
     return true;
    }
   }catch(failure){if(alive())error.textContent=failure.message;}
   finally{if(alive())setBusy(false);}
   return false;
  }
  if(form)form.onsubmit=async event=>{event.preventDefault();return save(form,()=>({section:'variants',variants:variantValues(form)}),'Varyantlar kaydedildi.');};
  const settings=panel.querySelector('[data-listing-settings]');
  if(settings)settings.onsubmit=async event=>{
   event.preventDefault();
   const data=new FormData(settings),providers=data.getAll('provider'),active=data.has('active');
   // Preserve saved selections outside this form when updating the visible channels.
   const visible=new Set(channels.map(channel=>channel.id));
   for(const id of profile.providers)if(!visible.has(id))providers.push(id);
   if(await save(settings,()=>({section:'publicationSettings',providers,active}),'Platform seçimi kaydedildi.')){
    profile.providers=providers;profile.active=active;
    return true;
   }
   return false;
  };
  for(const [index,form] of [...panel.querySelectorAll('[data-listing-draft]')].entries()){
   const {item,draft:initialDraft}=initial[index];
   const details=form.closest('details');
   if(prefill)details.querySelector('summary').hidden=true;
   const openDraft=prefill?null:bindListingScreen(details,{signal,canClose:()=>alive()&&!busy});
   const bind=storeRules?storeCategories.bindCategoryFields:bindCategoryFields;
   const channel=channels[index];
   if(!channel.direct)bind(form,{company,item,provider:channel.id,hasDraft:byProvider.has(channel.id),alive,signal,detailed});
   bindChannelBarcode(details,channel.id,item,signal);
   const load=form.querySelector('[data-category-load]');
   if(load)load.onclick=async()=>{
    load.disabled=true;
    const error=form.querySelector('[role=alert]');
    error.textContent='';
    try{
     const query=new URLSearchParams({company,productKey:item.key,provider:'trendyol',action:'categories'});
     const {items}=await api('/inventory/product-publication?'+query,'GET',undefined,{signal});
     if(!alive())return;
     if(!items.length)throw new Error('Trendyol kategori listesi boş döndü.');
     const picker=form.querySelector('[data-category-picker]'),select=picker.querySelector('select');
     const field=form.elements.namedItem('categoryId');
     select.replaceChildren(new Option('Kategori seçin',''),...items.map(row=>new Option(row.path,String(row.id))));
     select.value=field.value;
     select.onchange=()=>{if(select.value)field.value=select.value;};
     field.oninput=()=>{select.value=field.value;};
     picker.hidden=false;load.hidden=true;select.focus();
    }catch(failure){if(alive())error.textContent=failure.message;}
    finally{load.disabled=false;}
   };
   const submissionForm=details.querySelector('[data-publication-form]');
   const setOrigin=channel.id==='trendyol'?bindOriginField(submissionForm,alive,signal):null;
   const channelUrl=publicationUrl+'&provider='+channel.id;
   const shipping=details.querySelector('[name=preparingDay]');
   const sellerDays=form.elements.namedItem('seller.dispatchDays');
   if(detailed){
    if(shipping&&sellerDays){
     if(!shipping.value)shipping.value=sellerDays.value;
     sellerDays.closest('label').hidden=true;
    }
    mountDeliveryChoices(form,channel.id,{url:channelUrl,signal,alive});
    if(channel.id==='n11')mountN11CatalogMatch(form,{url:channelUrl,signal,alive});
   }
   let readSkuTimer;
   const readHbSku=async()=>{
    if(!alive()||!details.open)return;
    const field=details.querySelector('[data-hb-sku]');
    if(!field||field.value)return;
    try{
     const next=await api(url,'GET',undefined,{signal});
     if(alive()&&next.hepsiburadaPublication?.catalogSku){field.value=next.hepsiburadaPublication.catalogSku;return;}
    }catch(failure){if(alive())details.querySelector('[data-editor-error]').textContent=failure.message;}
    if(alive()&&details.open)readSkuTimer=setTimeout(readHbSku,60000);
   };
   if(detailed&&channel.id==='hepsiburada'){
    signal.addEventListener('abort',()=>clearTimeout(readSkuTimer),{once:true});
    details.addEventListener('toggle',()=>{if(!details.open)clearTimeout(readSkuTimer);},{signal});
   }
   const refreshJob=submissionForm?mountMarketplacePublication(details,{company,item,channel,current:alive,signal,version:()=>version,detailed,
    onRefresh(job){
     if(!detailed||channel.id!=='hepsiburada')return;
     const field=details.querySelector('[data-hb-sku]');
     if(field&&job?.catalogSku){field.value=job.catalogSku;return;}
     if(job?.state!=='approved')return;
     clearTimeout(readSkuTimer);void readHbSku();
    }
   }):null;
   const imageField=submissionForm?.elements.namedItem('images')??form.elements.namedItem('directImages');
   const pick=details.querySelector('[data-gallery-pick]');
   bindSellerImageLinks(form,{current:alive,signal});
   const state=details.querySelector('[data-draft-state]');
   let lastReview=null;
   let updateState=()=>{state.textContent=byProvider.has(channel.id)?'Taslak kayıtlı':'Taslak yok';};
   if(detailed){
    const summary=details.querySelector('[data-draft-missing]');
    details.querySelector('.product-channel-content').insertAdjacentHTML('afterbegin','<p class="form-help publication-missing" data-listing-missing role="status"></p>');
    const missing=details.querySelector('[data-listing-missing]');
    updateState=()=>{
     const reported=listingMissingFields(lastReview?.missingFields);
     const fields=listingMissingFields([...requiredListingFields(details),...reported]);
     const reviewed=lastReview&&lastReview.state!=='blocked'&&!reported.length;
     state.textContent=reviewed?listingResult({state:lastReview.state}):byProvider.has(channel.id)?'Taslak kayıtlı':'Taslak yok';
     state.title=fields.join(', ');
     missing.textContent=listingMissingText(fields);
     summary.textContent=reviewed?'':missing.textContent;
    };
    const edited=()=>{lastReview=null;updateState();};
    details.addEventListener('input',edited,{signal});
    details.addEventListener('change',edited,{signal});
    const observer=new MutationObserver(updateState);
    for(const grid of details.querySelectorAll('[data-category-fields],[data-direct-fields-grid]'))observer.observe(grid,{childList:true,subtree:true,attributes:true,attributeFilter:['data-ready']});
    signal?.addEventListener('abort',()=>observer.disconnect(),{once:true});
   }
   const offer=()=>({
    ...draftValues(form,channel.id),...(channel.direct?{publicationDraft:directDraftData(form)}:{}),
    ...(submissionForm?{submissionFields:publicationFields(submissionForm)}:{})
   });

   const saveDraft=async()=>{
    if(submissionForm?.elements.namedItem('n11Barcode')?.reportValidity()===false)return false;
    if(sellerBarcodeChannels.has(channel.id)&&form.elements.namedItem('seller.barcode')?.reportValidity()===false)return false;
    const saved=await save(form,()=>({section:'listingDraft',draft:offer()}),'İlan taslağı kaydedildi.');
    if(saved){
     lastReview=null;
     for(const part of [form,submissionForm])if(part)acceptDialogFieldDefaults(part,[...part.elements].map(field=>field.name),{reorder:true});
     updateState();
    }
    return saved;
   };
   // Navigation may only save a draft, never invoke a marketplace submit handler.
   const listingDraftGuard={busy:()=>busy||!alive(),save:saveDraft};
   form.listingDraftGuard=listingDraftGuard;
   if(submissionForm)submissionForm.listingDraftGuard=listingDraftGuard;
   const setPreviewIssues=channel.direct&&!locked?mountDirectListing(form,{company,item,channel,draft:initialDraft,alive,signal,
    version:()=>version,ensureSaved:()=>form.reportValidity()&&saveDraft(),detailed}):null;
   const review=row=>{
    lastReview=row;
    setPreviewIssues?.(row.issues,row.categoryId);
    updateState();
   };
   editors.set(channel.id,{id:channel.id,channel,details,form,offer,imageField,submissionForm,updateState,review,openDraft,setOrigin});
   if(pick&&imageField){
    if(detailed&&channel.direct){
     const gallery=publicationGalleryImages(publicationProduct).slice(0,publicationImageLimit(channel));
     if(!byProvider.has(channel.id)&&gallery.length&&!initialDraft?.publicationDraft?.images?.length)imageField.value=gallery.join('\n');
    }
    mountImageSelection(imageField,{company,key:item.key,current:alive,signal,names:imageNames,gallery:galleryIds,cap:publicationImageLimit(channel)});
    if(!locked)mountListingGalleryPicker(pick,{company,item,imageField,channel,current:alive,signal,version:()=>version,names:imageNames,
     folderSelectionEnabled:detailed&&publicationProduct?.folderSelectionEnabled===true&&variants.length===0,
     onBusy:setBusy,
     onVersion(next,images){
      version=next;
      galleryIds.splice(0,galleryIds.length,...images.map(image=>image.id));
      if(publicationProduct)publicationProduct.images=galleryIds;
      onSaved(next,images);
     }
    });
   }
   updateState();
   const saveSubmission=details.querySelector('[data-save-publication]');
   if(saveSubmission)saveSubmission.onclick=async()=>{
    const saved=await saveDraft();
    if(saved&&alive())submissionForm.querySelector('[data-publication-status]').textContent='İlan taslağı kaydedildi.';
   };
   // A text search must never implicitly click a draft or publication button.
   details.addEventListener('keydown',event=>{
    if(event.key==='Enter'&&!event.isComposing&&event.target.matches('input[type="search"],input[role="combobox"]'))event.preventDefault();
   },{signal});
   form.onsubmit=async event=>{
    event.preventDefault();
    if(!event.submitter&&form.ownerDocument.activeElement?.matches('input[type="search"],input[role="combobox"]'))return;
    if(!detailed||!event.submitter?.hasAttribute('data-save-and-publish'))return saveDraft();
    if(busy||!alive())return;
    const error=details.querySelector('[data-editor-error]'),status=details.querySelector('[data-editor-status]');
    const missing=requiredListingFields(details);
    const code=form.elements.categoryId.value.trim();
    const grid=form.querySelector('[data-category-fields],[data-direct-fields-grid]');
    const checkCategory=channel.id!=='koctas'&&(!code||(!hasN11Catalog(details)&&grid?.dataset.ready!=='true'));
    if(!form.reportValidity())return;
    if(!await saveDraft()||!alive())return false;
    if(profile&&(profile.active!==true||!profile.providers.includes(channel.id))){
     error.textContent='Taslak kaydedildi. Gönderim için ilan aktarımını ve bu pazaryerini platform seçiminde etkinleştirin.';
     return;
    }
    if(checkCategory||missing.length){
     error.textContent='Taslak kaydedildi. '+(checkCategory?'Gönderim için kategoriyi seçip ürün özelliklerini yenileyin.':'İlanı göndermek için işaretli alanları tamamlayın.');
     return;
    }
    if(submissionForm&&!submissionForm.reportValidity())return;
    setBusy(true);
    try{
     const {rows}=await api(publicationUrl,'POST',{action:'batch-submit',confirmed:true,version,channels:[{provider:channel.id}]},{signal});
     if(!alive())return;
     const row=rows[0];
     if(row)review(row);
     if(row?.state==='blocked'){
      status.textContent='';
      error.textContent=listingReviewMessage(row)||'Taslak kaydedildi. İlanı göndermek için işaretli alanları tamamlayın.';
     }else{
      status.textContent=listingResult(row);
      void refreshJob?.();
      if(channel.direct)details.dispatchEvent(new Event('toggle'));
     }
    }catch(failure){if(alive())error.textContent=failure.message;}
    finally{if(alive())setBusy(false);}
   };
   if(prefill){
    // Only the explicit save-and-publish button can send a targeted listing.
    if(submissionForm)submissionForm.onsubmit=async event=>{event.preventDefault();return saveDraft();};
    details.open=true;
   }
  }
  const refreshStock=bindListingStock(panel,{key:item.key,stockSource,signal,alive,
   notice:panel.querySelector('[data-listing-stock]'),
   fields:[preparation?.elements.quantity,...[...editors.values()].map(editor=>editor.form.elements.quantity)].filter(Boolean)});
  async function prepareDrafts(host,defaults,saveBeforeLeave=false){
   if(busy||!alive())return false;
   const entries=[...selected()].filter(id=>editors.has(id)&&!byProvider.has(id)).map(id=>editors.get(id));
   host.querySelector('[data-editor-error]').textContent='';
   if(!entries.length){
    if(saveBeforeLeave)host.querySelector('[data-editor-error]').textContent='Ortak bilgiler yalnızca yeni taslaklara uygulanır. Kayıtlı taslağı ilgili pazaryerinin bölümünden düzenleyin.';
    else host.querySelector('[data-editor-status]').textContent='Seçili pazaryerlerinin taslakları kayıtlı.';
    return false;
   }
   const saved=await save(host,()=>({section:'newListingDrafts',drafts:entries.map(editor=>{
    const draft=editor.offer(),fields=editor.form.elements;
    if(defaults.title&&fields.title.value===fields.title.defaultValue)draft.title=defaults.title;
    if(defaults.description&&fields.description.value===fields.description.defaultValue)draft.description=defaults.description;
    if(fields.quantity.value===fields.quantity.defaultValue)draft.quantity=defaults.quantity??draft.quantity;
    draft.priceCents??=defaults.priceCents;draft.vatRate??=defaults.vatRate;
    if(draft.provider==='trendyol'&&defaults.origin&&!draft.submissionFields.origin)draft.submissionFields.origin=defaults.origin;
    const imageFields=draft.publicationDraft??draft.submissionFields;
    if(defaults.images.length&&editor.imageField&&!imageFields.images?.length){
     imageFields.images=defaults.images.slice(0,publicationImageLimit(editor.channel));
    }
    return draft;
   })}),entries.length+' yeni pazaryeri taslağı kaydedildi.');
   if(!saved||!alive())return false;
   for(const editor of entries){
    const draft=byProvider.get(editor.id),fields=editor.form.elements;
    fields.quantity.value=draft.quantity??'';fields.title.value=draft.title;fields.description.value=draft.description;
    fields.price.value=displayMoneyAmount(draft.priceCents);fields.vatRate.value=draft.vatRate??'';
    if(draft.submissionFields?.origin)editor.setOrigin?.(draft.submissionFields.origin);
    if(editor.imageField){
     const images=draft.publicationDraft?directDraftImages(draft.publicationDraft):draft.submissionFields?.images??[];
     editor.imageField.value=images.join('\n');
     editor.imageField.dispatchEvent(new Event('input',{bubbles:true}));
    }
    editor.updateState();
   }
   refreshStock();
   return true;
  }
  if(preparation)preparation.onsubmit=async event=>{
   event.preventDefault();if(!preparation.reportValidity())return false;
   try{return await prepareDrafts(preparation,publicationDraftDefaults(preparation,publicationProduct??{}),event.detail?.saveBeforeLeave);}
   catch(error){preparation.querySelector('[role=alert]').textContent=error.message;return false;}
  };
  if(prepareProfile)prepareProfile.onclick=()=>prepareDrafts(prepareProfile.parentElement,{
   quantity:profile.quantity,vatRate:profile.vatRate,origin:publicationProduct?.origin,
   images:publicationGalleryImages(publicationProduct)
  });
 }catch(failure){if(alive()&&failure.name!=='AbortError')panel.innerHTML=contentError(failure.message);}
}

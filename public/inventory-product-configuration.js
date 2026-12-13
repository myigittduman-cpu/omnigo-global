import {bindListingScreen,markRequiredLabel,sellerFields,sellerValues} from './listing-draft-details.js';
import * as storeCategories from './listing-store-category-fields.js';
import {offerDefaults} from './listing-card-defaults.js';
import {categoryControls,bindCategoryFields} from './listing-category-fields.js';
import {mountMarketplacePublication} from './trendyol-publication.js';
import {directDraftData,directDraftFields,mountDirectListing} from './direct-listing-publication.js';
import {api} from './api.js';
import {contentError,loadingState} from './content-state.js';
import {parseMoneyAmount,displayMoneyAmount} from './money-value.js';
import {esc,icon} from './ui.js';
import {marketplaceLogo} from './marketplace-branding.js';

const cell=(name,value,aria,attributes='')=>`<input name="${name}" value="${esc(value??'')}" aria-label="${aria}" ${attributes}>`;
const numeric='type="number" min="0" max="100000000" step="1"';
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
 return '<p class="form-error" role="alert"></p><p role="status"></p>';
}
function draftForm(channel,draft,locked,item,storeRules,schema){
 const defaults=offerDefaults(item,channel,storeRules);
 const value=(key,fallback='')=>draft?.[key]??fallback;
 const publicationFields={
  trendyol:'<label>Menşe ülke kodu<input name="origin" maxlength="2" pattern="[A-Za-z]{2}" required></label>',
  n11:'<label>Kargoya hazırlık süresi (gün) *<input name="preparingDay" type="number" min="0" max="30" step="1" required></label>',
  idefix:'<label>Kargoya hazırlık süresi (gün) *<input name="preparingDay" type="number" min="0" max="30" step="1" required></label>',
  hepsiburada:'<label>Garanti süresi (ay) *<input name="warranty" type="number" min="0" max="240" step="1" required></label><label>Paket ağırlığı (kg) *<input name="weight" type="number" min="0.01" max="300" step="0.01" required></label>',
  koctas:'<label>Koçtaş ürün durum kodu *<input name="condition" maxlength="30" pattern="[A-Za-z0-9_-]+" required></label><label>Kargoya hazırlık süresi (gün) *<input name="preparingDay" type="number" min="0" max="30" step="1" required></label>',
  pttavm:'<label>Paket desisi *<input name="desi" type="number" min="0" max="300" step="0.01" required></label>',
  pazarama:'<label>Paket desisi *<input name="desi" type="number" min="1" max="300" step="1" required></label>'
 };
 const publication=Object.hasOwn(publicationFields,channel.id)&&!locked;
 const imageHelpId='publication-images-help-'+channel.id;
 const labels={categoryId:'Pazaryeri kategori kodu',brandId:channel.id==='hepsiburada'?'Hepsiburada marka adı':'Pazaryeri marka kodu',shippingTemplate:channel.id==='koctas'?'Koçtaş lojistik sınıfı kodu':'Teslimat şablonu'};

 const catalogOffer=channel.id==='koctas';
 const unused=channel.direct?Object.keys(labels):catalogOffer?(storeRules?['brandId']:['categoryId','brandId']):channel.id==='pttavm'?['brandId','shippingTemplate']:[];
 const requiredKeys={
  n11:['categoryId','shippingTemplate'],hepsiburada:['categoryId','brandId'],
  pazarama:['categoryId','brandId'],idefix:['categoryId','brandId'],
  pttavm:['categoryId'],koctas:['shippingTemplate']
 }[channel.id]||[];
 return `<details class="product-channel-draft">
  <summary><span class="product-channel-brand" aria-hidden="true">${marketplaceLogo(channel.label)||icon('channels')}</span>
   <span class="product-channel-name">${esc(channel.label)}</span>
   <span class="product-channel-state" data-draft-state>${draft?'Taslak kayıtlı':'Taslak yok'}</span>
   <span class="product-channel-chevron" aria-hidden="true"></span></summary>
  <div class="product-channel-content">
  <form class="form-grid" data-listing-draft>
   <fieldset ${locked?'disabled':''}>
    <legend>İlan bilgileri</legend>
    <p>Stok kodu: ${esc(item.sku)} · Barkod: ${esc(item.barcode||'—')} · Marka: ${esc(item.brand||'—')}</p>
    <div class="manual-field-grid product-listing-fields">
     <label class="product-field-wide">İlan başlığı${storeRules||channel.direct?' *':''}<input name="title" maxlength="500" value="${esc(value('title',channel.title))}"></label>
     ${Object.entries(labels).map(([name,label])=>`<label ${unused.includes(name)&&(channel.direct||!draft?.[name])?'hidden':''}>${label}${requiredKeys.includes(name)?' *':''}<input name="${name}" maxlength="120" value="${esc(value(name,name==='categoryId'&&(storeRules||channel.direct)?channel.categoryId:name==='brandId'&&channel.id==='hepsiburada'?item.brand:''))}"></label>`).join('')}
     ${catalogOffer?'<p class="form-help">Koçtaş kataloğundaki ürünü kartın EAN barkoduyla bulup teklif hazırlayın.</p>':''}
     ${channel.id==='pttavm'?'<p class="form-help">PTT AVM’nin en alt kategori kodunu girin. Bu gönderim yalnız ayrı kategori özelliği gerektirmeyen ürünleri destekler.</p>':''}
     ${storeRules&&channel.id==='pttavm'?'<p>Ürün görseli * · '+(item.imageUrl?'Ana kartta görsel mevcut':'Ana kartın görsellerini kontrol edin')+'</p>':''}
     ${channel.direct?directDraftFields(channel,item):(storeRules?storeCategories.categoryControls:categoryControls)(channel.id,item)}
     ${storeRules?sellerFields(schema,draft,item):''}
     ${channel.id==='trendyol'?'<button type="button" class="btn secondary" data-category-load>Trendyol kategori listesini aç</button><label class="product-field-wide" hidden data-category-picker>Trendyol kategori yolu<select></select></label>':''}
     <label>Stok adedi *<input name="quantity" ${numeric} value="${esc(draft?draft.quantity:defaults.quantity)}"></label>
     <label>Satış fiyatı (₺) *<input name="price" maxlength="20" inputmode="decimal" value="${esc(displayMoneyAmount(draft?draft.priceCents:defaults.priceCents))}"></label>
     <label ${channel.direct?'hidden':''}>KDV (%)${storeRules&&!catalogOffer?' *':''}<input name="vatRate" type="number" min="0" max="100" step="1" value="${esc(value('vatRate'))}"></label>
     <label class="product-field-half">Pazaryerine özel açıklama${channel.id==='ciceksepeti'?' *':''}<textarea name="description" maxlength="8000" rows="4">${esc(value('description',channel.description))}</textarea></label>
     <label class="product-field-half" ${channel.direct||(catalogOffer||channel.id==='pttavm')&&!draft?.attributes?.length?'hidden':''}>Kategori özellikleri<textarea name="attributes" rows="4" maxlength="18500" placeholder="Her satıra Özellik: değer yazın.">${esc((draft?.attributes||[]).map(attribute=>attribute.name+': '+attribute.value).join('\n'))}</textarea></label>
    </div>
    <div class="product-editor-actions"><button type="submit" class="btn primary">İlan taslağını kaydet</button></div>
   </fieldset>${errorAndStatus()}
  </form>${channel.direct&&!locked?`<section data-direct-actions>
   <p class="form-help" role="status" data-direct-job></p>
   <div class="product-editor-actions">
    <button type="button" class="btn secondary" data-direct-preview>Taslağı doğrula</button>
    <button type="button" class="btn primary" disabled data-direct-submit>İlanı gönder</button>
   </div><div role="status" data-direct-result></div>
  </section>`:''}${publication?`<form class="form-grid stock-publication-form" data-publication-form>
   <fieldset><legend>Canlı ilan gönderimi</legend>
   <p class="form-help">Taslağı kaydedip pazaryerine gönderin. Onay durumu burada güncellenir.</p>
   <p role="status" data-publication-status></p>
   <div class="manual-field-grid product-publication-fields">
    ${publicationFields[channel.id]}
    ${channel.id==='koctas'?'':`<label>Herkese açık görsel adresleri *<textarea name="images" rows="3" maxlength="16500" required aria-describedby="${imageHelpId}"></textarea><small id="${imageHelpId}">Her satıra bir HTTPS adresi yazın.</small></label>`}
   </div><div class="product-editor-actions"><button type="submit" class="btn primary" disabled>${channel.id==='koctas'?'Katalogda ara':'İlanı gönder'}</button></div></fieldset>
  </form>`:''}</div></details>`;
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
export async function mountInventoryProductConfiguration(panel,item,{company,current,signal,onSaved,openContent}){
 const url='/inventory/product-configuration?'+new URLSearchParams({company,productKey:item.key});
 panel.innerHTML=loadingState('Varyantlar ve ilan taslakları yükleniyor…');
 const alive=()=>current()&&panel.isConnected;
 try{
  let {version,variants,channels,listingDrafts,sellerFieldSchema}=await api(url,'GET',undefined,{signal});
  if(!alive())return;
  const locked=Boolean(item.removed);
  let next=variants.length,busy=false;
  const byProvider=new Map(listingDrafts.map(draft=>[draft.provider,draft]));
  panel.innerHTML=`<div class="stock-product-config">
   <section class="product-editor-section" aria-labelledby="product-variants-title">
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
   </section>
   <section data-new-listing class="product-editor-section" aria-labelledby="product-new-listing-title">
    <header class="product-editor-heading"><h3 id="product-new-listing-title">Yeni pazaryeri ilanları</h3>
    <p class="form-help">Düzenlemek için pazaryerine çift tıklayın veya dokunun. Taslak Omnigo’da saklanır.</p>
    </header>
    <button type="button" class="btn product-content-shortcut" data-open-product-content>Görseller ve Açıklamalar’a git</button>
    <div class="product-channel-list">${channels.map(channel=>draftForm(channel,byProvider.get(channel.id),locked,item,Number(company)===1,sellerFieldSchema?.[channel.id])).join('')||'<p class="form-help">Bu mağazada pazaryeri tanımlı değil.</p>'}</div>
   </section></div>`;
  panel.querySelectorAll('[data-new-listing] label,[data-listing-draft] p').forEach(markRequiredLabel);
  panel.querySelector('[data-open-product-content]').onclick=openContent;
  const form=panel.querySelector('[data-variant-form]'),body=form.querySelector('tbody');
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
  function setBusy(value){
   busy=value;
   panel.querySelectorAll('fieldset').forEach(fieldset=>{fieldset.disabled=locked||value;});
  }
  async function save(form,payload,message){
   if(!alive()||busy||locked)return false;
   const error=form.querySelector('[role=alert]'),status=form.querySelector('[role=status]');
   error.textContent='';status.textContent='';
   try{
    const values=payload();
    setBusy(true);
    const result=await api(url,'PUT',{version,...values},{signal});
    if(alive()){
     version=result.version;status.textContent=message;
     onSaved();
     return true;
    }
   }catch(failure){if(alive())error.textContent=failure.message;}
   finally{if(alive())setBusy(false);}
   return false;
  }
  form.onsubmit=async event=>{event.preventDefault();return save(form,()=>({section:'variants',variants:variantValues(form)}),'Varyantlar kaydedildi.');};
  for(const [index,form] of [...panel.querySelectorAll('[data-listing-draft]')].entries()){
   const details=form.closest('details');
   bindListingScreen(details);
   const bind=Number(company)===1?storeCategories.bindCategoryFields:bindCategoryFields;
   const channel=channels[index];
   if(!channel.direct)bind(form,{company,item,provider:channel.id,hasDraft:byProvider.has(channel.id),alive,signal});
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
   if(details.querySelector('[data-publication-form]'))mountMarketplacePublication(details,{company,item,channel:channels[index],current:alive,signal,version:()=>version});
   const saveDraft=async()=>{
    const saved=await save(form,()=>({section:'listingDraft',draft:{
     ...draftValues(form,channel.id),...(channel.direct?{publicationDraft:directDraftData(form)}:{})
    }}),'İlan taslağı kaydedildi.');
    if(saved)details.querySelector('[data-draft-state]').textContent='Taslak kayıtlı';
    return saved;
   };
   if(channel.direct&&!locked)mountDirectListing(form,{company,item,channel,draft:byProvider.get(channel.id),alive,signal,
    version:()=>version,ensureSaved:()=>form.reportValidity()&&saveDraft()});
   form.onsubmit=event=>{event.preventDefault();return saveDraft();};
  }
 }catch(failure){if(alive()&&failure.name!=='AbortError')panel.innerHTML=contentError(failure.message);}
}

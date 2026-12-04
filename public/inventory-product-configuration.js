import {mountTrendyolPublication} from './trendyol-publication.js';
import {api} from './api.js';
import {contentError,loadingState} from './content-state.js';
import {parseMoneyAmount,displayMoneyAmount} from './money-value.js';
import {esc} from './ui.js';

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
function draftForm(channel,draft,locked){
 const value=(key,fallback='')=>draft?.[key]??fallback;
 const labels={categoryId:'Pazaryeri kategori kodu',brandId:'Pazaryeri marka kodu',shippingTemplate:'Teslimat şablonu'};
 return `<details class="panel stock-cards-panel"><summary>${esc(channel.label)}</summary>
  <form class="form-grid" data-listing-draft>
   <fieldset ${locked?'disabled':''}>
    <legend>İlan taslağı</legend>
    <div class="manual-field-grid">
     <label>İlan başlığı<input name="title" maxlength="500" value="${esc(value('title',channel.title))}"></label>
     ${Object.entries(labels).map(([name,label])=>`<label>${label}<input name="${name}" maxlength="120" value="${esc(value(name))}"></label>`).join('')}
     <label>Stok adedi<input name="quantity" ${numeric} value="${esc(value('quantity'))}"></label>
     <label>Satış fiyatı (₺)<input name="price" maxlength="20" inputmode="decimal" value="${esc(displayMoneyAmount(draft?.priceCents))}"></label>
     <label>KDV (%)<input name="vatRate" type="number" min="0" max="100" step="1" value="${esc(value('vatRate'))}"></label>
     <label>İlan açıklaması<textarea name="description" maxlength="8000" rows="4">${esc(value('description',channel.description))}</textarea></label>
     <label>Kategori özellikleri <small>Her satıra özellik adı: değer yazın.</small><textarea name="attributes" rows="4" maxlength="18500">${esc((draft?.attributes||[]).map(attribute=>attribute.name+': '+attribute.value).join('\n'))}</textarea></label>
    </div>
    <button type="submit" class="btn primary">İlan taslağını kaydet</button>
   </fieldset>${errorAndStatus()}
  </form>${channel.id==='trendyol'&&!locked?`<form class="form-grid stock-publication-form" data-publication-form>
   <fieldset><legend>Canlı ilan gönderimi</legend><div class="manual-field-grid">
    <label>Menşe ülke kodu<input name="origin" maxlength="2" pattern="[A-Za-z]{2}" required></label>
    <label>Herkese açık görsel adresleri <small>Her satıra bir HTTPS adresi yazın.</small><textarea name="images" rows="3" maxlength="16500" required></textarea></label>
   </div><button type="submit" class="btn primary" disabled>Trendyol’a gönder</button></fieldset>
   <p role="status" data-publication-status></p>
  </form>`:''}</details>`;
}
function draftValues(form,provider){
 const source=new FormData(form);
 const optionalNumber=name=>source.get(name)===''?null:Number(source.get(name));
 const attributes=source.get('attributes').split(/\r?\n/).map(line=>line.trim()).filter(Boolean).map(line=>{
  const index=line.indexOf(':');
  if(index<1)throw new Error('Kategori özelliklerini “Ad: değer” biçiminde girin.');
  return {name:line.slice(0,index).trim(),value:line.slice(index+1).trim()};
 });
 return {provider,...Object.fromEntries(['title','categoryId','brandId','description','shippingTemplate'].map(name=>[name,source.get(name)])),
  quantity:optionalNumber('quantity'),vatRate:optionalNumber('vatRate'),priceCents:parseMoneyAmount(source.get('price'),{optional:true}),attributes};
}
export async function mountInventoryProductConfiguration(panel,item,{company,current,signal,onSaved}){
 const url='/inventory/product-configuration?'+new URLSearchParams({company,productKey:item.key});
 panel.innerHTML=loadingState('Varyantlar ve ilan taslakları yükleniyor…');
 const alive=()=>current()&&panel.isConnected;
 try{
  let {version,variants,channels,listingDrafts}=await api(url,'GET',undefined,{signal});
  if(!alive())return;
  const locked=Boolean(item.removed);
  let next=variants.length,busy=false;
  const byProvider=new Map(listingDrafts.map(draft=>[draft.provider,draft]));
  panel.innerHTML=`<div class="stock-product-config">
   <section><h3>Varyantlar</h3>
    <p class="form-help">Her seçenek bileşimi için ayrı stok kodu kullanın. Buradaki stok ve fiyat değerleri ürün varyantına aittir.</p>
    <form class="form-grid" data-variant-form>
     <fieldset ${locked?'disabled':''}><legend>Varyant bilgileri</legend>
      <div class="product-workspace-table" tabindex="0" aria-label="Ürün varyantları"><table class="corporate-table">
       <thead><tr><th scope="col">Seçenek</th><th scope="col">Stok kodu</th><th scope="col">Barkod</th><th scope="col">Stok</th><th scope="col">Satış fiyatı</th><th scope="col">İşlem</th></tr></thead>
       <tbody>${variants.map(variantRow).join('')}</tbody>
      </table></div>
      <div class="stock-cards-sections">
       <button type="button" class="btn" data-add-variant>Varyant ekle</button>
       <button type="submit" class="btn primary">Varyantları kaydet</button>
      </div>
     </fieldset>${errorAndStatus()}
    </form>
   </section>
   <section data-new-listing><h3>Yeni ilan taslakları</h3>
    <p class="form-help">Pazaryerine göre kategori, özellik, fiyat ve teslimat bilgilerini hazırlayın. Taslak kaydetme Omnigo içinde yapılır.</p>
    ${channels.map(channel=>draftForm(channel,byProvider.get(channel.id),locked)).join('')||'<p>Bu mağazada pazaryeri tanımlı değil.</p>'}
   </section></div>`;
  const form=panel.querySelector('[data-variant-form]'),body=form.querySelector('tbody');
  const add=form.querySelector('[data-add-variant]');
  function countRows(){add.disabled=body.rows.length>=100;}
  countRows();
  add.onclick=()=>{
   if(busy||!alive())return;
   body.insertAdjacentHTML('beforeend',variantRow({},next++));
   body.lastElementChild.querySelector('input').focus();
   countRows();
  };
  body.onclick=event=>{
   const remove=event.target.closest('[data-remove-variant]');
   if(busy||!alive()||!remove)return;
   const row=remove.closest('tr'),focus=row.nextElementSibling||row.previousElementSibling;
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
   if(channels[index].id==='trendyol'&&!locked)mountTrendyolPublication(form.closest('details'),{company,item,current:alive,signal,version:()=>version});
   form.onsubmit=async event=>{event.preventDefault();return save(form,()=>({section:'listingDraft',draft:draftValues(form,channels[index].id)}),'İlan taslağı kaydedildi.');};
  }
 }catch(failure){if(alive()&&failure.name!=='AbortError')panel.innerHTML=contentError(failure.message);}
}

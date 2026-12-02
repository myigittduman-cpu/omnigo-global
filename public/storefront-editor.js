import {api} from './api.js';
import {esc,openDialog,toast} from './ui.js';
import {createValueDraftGuard} from './value-draft-guard.js';
import {bindMoneyInputs} from './money-inputs.js';
import {displayMoneyAmount,parseMoneyAmount} from './money-value.js';
import {siteSections} from './storefront-view.js';
import {bindStorefrontEditorPreview} from './storefront-editor-preview.js';
import {storefrontEditorContent} from './storefront-editor-view.js';
import {bindStorefrontMedia} from './storefront-media.js';
import {bindSiteSectionDrag} from './storefront-sections.js';
export function openStorefrontEditor(data,{company,current,onSaved}){
 const site=data.site,meta=new Map(data.products.map(p=>[p.key,p])),previewData={...data};let version=data.version,dialog,fields,preview,media,busy=false,query='',page=0,searchSequence=0;
 let products=site.products.map(p=>({key:p.key,price:displayMoneyAmount(p.priceCents),imageKey:p.imageKey??null}));
 let order=[...site.sections,...Object.keys(siteSections).filter(key=>!site.sections.includes(key))],enabled=new Set(site.sections);
 const initial={...site,images:site.images||{banner:null,logo:null,gallery:[]},products:structuredClone(products)};
 const read=()=>fields?{...Object.fromEntries(['brand','tagline','heroTitle','heroText','categoryLabels','theme','accent'].map(name=>[name,fields.querySelector('[name="'+name+'"]').value])),images:media?.read()??initial.images,sections:order.filter(key=>enabled.has(key)),products:products.map(p=>({key:p.key,price:dialog.querySelector('[data-site-price="'+p.key+'"]')?.value??p.price,imageKey:media?media.product(p.key):(p.imageKey??null)}))}:initial;
 const valid=()=>dialog?.open&&fields?.isConnected&&dialog.querySelector('[data-site-fields]')===fields&&current();
 const error=message=>{dialog.querySelector('[data-site-edit-status]').textContent=message;};
 const guard=createValueDraftGuard({label:'E-Ticaret Sitesi taslağı',read,current:valid,
  restore:value=>{products=structuredClone(value.products);order=[...value.sections,...Object.keys(siteSections).filter(k=>!value.sections.includes(k))];enabled=new Set(value.sections);for(const name of ['brand','tagline','heroTitle','heroText','categoryLabels','theme','accent'])fields.querySelector('[name="'+name+'"]').value=value[name];media?.restore(value);paintSections();paintSelected();preview?.update();},
  write:async value=>{
   if(media?.isBusy())throw Error('Görsel yüklemesinin bitmesini bekleyin.');
   const config={...value,products:value.products.map(p=>({key:p.key,priceCents:parseMoneyAmount(p.price),imageKey:p.imageKey??null}))};
   const controls=[...dialog.querySelectorAll('input,select,textarea,button')].map(el=>[el,el.disabled]);controls.forEach(([el])=>el.disabled=true);
   try{const result=await api('/storefront?company='+company,'PUT',{version,site:config});if(!valid())return false;version=result.version;onSaved(result);toast('Site taslağı kaydedildi.');error('Taslak kaydedildi.');return true;}
   finally{controls.forEach(([el,disabled])=>el.disabled=disabled);}
  }});
 const canLeave=guard.canLeave;guard.canLeave=async()=>{if(media?.isBusy()){error('Görsel yüklemesinin bitmesini bekleyin.');return false;}return canLeave();};
 dialog=openDialog('E-Ticaret Sitesi · Site oluşturucu',storefrontEditorContent(site),{className:'storefront-dialog storefront-builder-dialog',draftGuard:guard});
 const exit=dialog.querySelector('.dialog-head .close');exit.className='btn site-builder-exit';exit.textContent='Oluşturucudan çık';exit.setAttribute('aria-label','Oluşturucudan çık');
 fields=dialog.querySelector('[data-site-fields]');for(const name of ['theme','accent'])fields.querySelector('[name="'+name+'"]').value=site[name];
 const lifecycle=new AbortController();dialog.addEventListener('close',()=>{if(!dialog.open||!valid())lifecycle.abort();},{signal:lifecycle.signal});
 const syncPrices=()=>{products=read().products;};
 function paintSections(){dialog.querySelector('[data-site-sections]').innerHTML=order.map((key,index)=>`<li data-site-section-row="${key}"><button type="button" class="site-section-handle" data-site-drag="${key}" aria-label="${siteSections[key]} bölümünü sürükle">⋮⋮</button><label><input type="checkbox" data-site-section="${key}" ${enabled.has(key)?'checked':''} ${key==='products'?'disabled':''}>${siteSections[key]}</label><button class="btn" data-site-move="${key}" data-step="-1" aria-label="${siteSections[key]} yukarı" ${index===0?'disabled':''}>↑</button><button class="btn" data-site-move="${key}" data-step="1" aria-label="${siteSections[key]} aşağı" ${index===order.length-1?'disabled':''}>↓</button></li>`).join('');}
 function paintSelected(){dialog.querySelector('[data-site-selected]').innerHTML=products.length?`<div class="table-scroll"><table class="corporate-table"><thead><tr><th>Ürün</th><th>Site fiyatı (TL)</th><th>Seçim</th></tr></thead><tbody>${products.map(p=>`<tr><td>${esc(meta.get(p.key)?.title||'Kullanılamayan ürün')}<small>${esc(meta.get(p.key)?.sku||'')}</small></td><td><input type="text" inputmode="decimal" data-money-input required data-site-price="${p.key}" aria-label="${esc(meta.get(p.key)?.title||'Ürün')} site fiyatı" value="${esc(p.price)}"></td><td><button class="btn" data-site-remove="${p.key}">Çıkar</button></td></tr>`).join('')}</tbody></table></div>`:'<p>Henüz ürün seçilmedi.</p>';dialog.querySelector('[data-site-product-images]').innerHTML=products.map(p=>`<label class="site-media-upload">${esc(meta.get(p.key)?.title||'Ürün')} · Site görseli<input type="file" accept="image/jpeg,image/png,image/webp" data-site-image-upload="product" data-site-image-product="${p.key}"></label><div data-site-product-image="${p.key}"></div>`).join('');media?.paint();}
 async function search(){
  const sequence=++searchSequence,host=dialog.querySelector('[data-site-catalog]');host.textContent='Ürünler yükleniyor…';
  try{const result=await api('/storefront/products?'+new URLSearchParams({company,query,page}));if(!valid()||sequence!==searchSequence)return;page=result.page;for(const p of result.items)meta.set(p.key,p);
   host.innerHTML=`<div class="site-catalog-list">${result.items.map(p=>`<label><input type="checkbox" data-site-pick="${p.key}" ${products.some(v=>v.key===p.key)?'checked':''}><span>${esc(p.title)}<small>${esc(p.sku)}</small></span></label>`).join('')||'<p>Ürün bulunamadı.</p>'}</div><div class="site-catalog-pager"><span>${result.total} ürün · Sayfa ${page+1}</span><button class="btn" data-site-page="-1" ${page===0?'disabled':''}>Önceki</button><button class="btn" data-site-page="1" ${!result.hasMore?'disabled':''}>Sonraki</button></div>`;
  }catch(e){if(valid()&&sequence===searchSequence)host.textContent=e.message;}
 }
 dialog.querySelector('[data-site-search]').onsubmit=event=>{event.preventDefault();query=event.target.elements.query.value.trim();page=0;void search();};
 dialog.addEventListener('change',event=>{
  if(busy||!valid())return;
  const key=event.target.dataset.sitePick;if(key){syncPrices();if(event.target.checked){if(products.length>=100){event.target.checked=false;error('En fazla 100 ürün seçebilirsiniz.');return;}products.push({key,price:''});}else products=products.filter(p=>p.key!==key);paintSelected();}
  const section=event.target.dataset.siteSection;if(section){if(event.target.checked)enabled.add(section);else enabled.delete(section);}
  preview.update();
 },{signal:lifecycle.signal});
 dialog.addEventListener('click',async event=>{
  const button=event.target.closest('button');if(!button||button.disabled||busy||!valid())return;
  if(button.dataset.siteMove){const at=order.indexOf(button.dataset.siteMove),next=at+Number(button.dataset.step);if(next>=0&&next<order.length){[order[at],order[next]]=[order[next],order[at]];paintSections();}}
  if(button.dataset.sitePage){page+=Number(button.dataset.sitePage);void search();}
  if(button.dataset.siteRemove){syncPrices();products=products.filter(p=>p.key!==button.dataset.siteRemove);paintSelected();dialog.querySelectorAll('[data-site-pick]').forEach(el=>el.checked=products.some(p=>p.key===el.dataset.sitePick));}
  if(button.dataset.siteMove||button.dataset.siteRemove)preview.update();
  if(button.hasAttribute('data-site-close')){if(await guard.canLeave())dialog.close();}
  if(button.hasAttribute('data-site-save')){busy=true;button.disabled=true;try{await guard.save();}catch(e){error(e.message);}finally{busy=false;button.disabled=false;}}
 },{signal:lifecycle.signal});
 bindMoneyInputs(dialog);paintSections();paintSelected();media=bindStorefrontMedia(dialog,{data,company,current:valid,signal:lifecycle.signal,onChange:()=>preview?.update(),onError:error});guard.accept();previewData.media=media.urls;preview=bindStorefrontEditorPreview(dialog,{data:previewData,company,read,metadata:meta,current:valid,signal:lifecycle.signal});bindSiteSectionDrag(dialog.querySelector('[data-site-sections]'),{read:()=>order,write:value=>{order=value;paintSections();preview.update();},current:()=>valid()&&!busy&&!media.isBusy(),signal:lifecycle.signal});void search();return dialog;
}

import {api} from './api.js';
import {esc,openDialog,toast} from './ui.js';
import {createValueDraftGuard} from './value-draft-guard.js';
import {bindMoneyInputs} from './money-inputs.js';
import {displayMoneyAmount,parseMoneyAmount} from './money-value.js';
import {siteSections} from './storefront-view.js';
export function openStorefrontEditor(data,{company,current,onSaved}){
 const site=data.site,meta=new Map(data.products.map(p=>[p.key,p]));let version=data.version,dialog,fields,busy=false,query='',page=0,searchSequence=0;
 let products=site.products.map(p=>({key:p.key,price:displayMoneyAmount(p.priceCents)}));
 let order=[...site.sections,...Object.keys(siteSections).filter(key=>!site.sections.includes(key))],enabled=new Set(site.sections);
 const initial={...site,products:structuredClone(products)};
 const read=()=>fields?{...Object.fromEntries(['brand','tagline','heroTitle','heroText','categoryLabels','theme','accent'].map(name=>[name,fields.querySelector('[name="'+name+'"]').value])),sections:order.filter(key=>enabled.has(key)),products:products.map(p=>({key:p.key,price:dialog.querySelector('[data-site-price="'+p.key+'"]')?.value??p.price}))}:initial;
 const valid=()=>dialog?.open&&fields?.isConnected&&dialog.querySelector('[data-site-fields]')===fields&&current();
 const error=message=>{dialog.querySelector('[data-site-edit-status]').textContent=message;};
 const guard=createValueDraftGuard({label:'E-Ticaret Sitesi taslağı',read,current:valid,
  restore:value=>{products=structuredClone(value.products);order=[...value.sections,...Object.keys(siteSections).filter(k=>!value.sections.includes(k))];enabled=new Set(value.sections);for(const name of ['brand','tagline','heroTitle','heroText','categoryLabels','theme','accent'])fields.querySelector('[name="'+name+'"]').value=value[name];paintSections();paintSelected();},
  write:async value=>{
   const config={...value,products:value.products.map(p=>({key:p.key,priceCents:parseMoneyAmount(p.price)}))};
   const controls=[...dialog.querySelectorAll('input,select,textarea,button')].map(el=>[el,el.disabled]);controls.forEach(([el])=>el.disabled=true);
   try{const result=await api('/storefront?company='+company,'PUT',{version,site:config});if(!valid())return false;version=result.version;onSaved(result);toast('Site taslağı kaydedildi.');error('Taslak kaydedildi. Önizleme güncel taslağı kullanır.');return true;}
   finally{controls.forEach(([el,disabled])=>el.disabled=disabled);}
  }});
 const field=(name,label,max,area=false)=>`<label>${label}${area?`<textarea name="${name}" maxlength="${max}">${esc(site[name])}</textarea>`:`<input name="${name}" maxlength="${max}" value="${esc(site[name])}">`}</label>`;
 dialog=openDialog('E-Ticaret Sitesi · Taslağı düzenle',`<div class="storefront-editor"><p class="panel-note">Site taslağı yalnız Omnigo içinde kaydedilir. Gerçek satış kapalıdır.</p><div class="site-editor-fields" data-site-fields>${field('brand','Marka adı',100)}${field('tagline','Kısa tanıtım',180)}${field('heroTitle','Ana başlık',120)}${field('heroText','Banner açıklaması',500,true)}${field('categoryLabels','Kategori başlıkları (virgülle ayırın)',200)}<label>Tema<select name="theme"><option value="navy">Lacivert</option><option value="light">Açık</option><option value="forest">Orman yeşili</option></select></label><label>Vurgu<select name="accent"><option value="gold">Altın</option><option value="teal">Turkuaz</option><option value="coral">Mercan</option></select></label></div><h3>Sayfa bölümleri</h3><ol class="site-section-list" data-site-sections></ol><h3>Siteye eklenecek ürünler</h3><form class="site-catalog-search" data-site-search><label>Ürün ara<input type="search" name="query" autocomplete="off" placeholder="Ürün adı veya stok kodu"></label><button class="btn" type="submit">Ara</button></form><div data-site-catalog aria-live="polite"></div><h3>Seçilen ürünler ve site fiyatları</h3><p class="panel-note">Site fiyatları bağımsızdır; pazaryeri satış fiyatları değişmez.</p><div data-site-selected></div><p role="status" data-site-edit-status></p><div class="site-editor-actions"><button class="btn primary" data-site-save>Taslağı kaydet</button><button class="btn" type="button" data-site-close>Kapat</button></div></div>`,{className:'storefront-dialog',draftGuard:guard});
 fields=dialog.querySelector('[data-site-fields]');for(const name of ['theme','accent'])fields.querySelector('[name="'+name+'"]').value=site[name];
 const lifecycle=new AbortController();dialog.addEventListener('close',()=>{if(!dialog.open||!valid())lifecycle.abort();},{signal:lifecycle.signal});
 const syncPrices=()=>{products=read().products;};
 function paintSections(){dialog.querySelector('[data-site-sections]').innerHTML=order.map((key,index)=>`<li><label><input type="checkbox" data-site-section="${key}" ${enabled.has(key)?'checked':''} ${key==='products'?'disabled':''}>${siteSections[key]}</label><button class="btn" data-site-move="${key}" data-step="-1" aria-label="${siteSections[key]} yukarı" ${index===0?'disabled':''}>↑</button><button class="btn" data-site-move="${key}" data-step="1" aria-label="${siteSections[key]} aşağı" ${index===order.length-1?'disabled':''}>↓</button></li>`).join('');}
 function paintSelected(){dialog.querySelector('[data-site-selected]').innerHTML=products.length?`<div class="table-scroll"><table class="corporate-table"><thead><tr><th>Ürün</th><th>Site fiyatı (TL)</th><th>Seçim</th></tr></thead><tbody>${products.map(p=>`<tr><td>${esc(meta.get(p.key)?.title||'Kullanılamayan ürün')}<small>${esc(meta.get(p.key)?.sku||'')}</small></td><td><input type="text" inputmode="decimal" data-money-input required data-site-price="${p.key}" aria-label="${esc(meta.get(p.key)?.title||'Ürün')} site fiyatı" value="${esc(p.price)}"></td><td><button class="btn" data-site-remove="${p.key}">Çıkar</button></td></tr>`).join('')}</tbody></table></div>`:'<p>Henüz ürün seçilmedi.</p>';}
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
 },{signal:lifecycle.signal});
 dialog.addEventListener('click',async event=>{
  const button=event.target.closest('button');if(!button||button.disabled||busy||!valid())return;
  if(button.dataset.siteMove){const at=order.indexOf(button.dataset.siteMove),next=at+Number(button.dataset.step);if(next>=0&&next<order.length){[order[at],order[next]]=[order[next],order[at]];paintSections();}}
  if(button.dataset.sitePage){page+=Number(button.dataset.sitePage);void search();}
  if(button.dataset.siteRemove){syncPrices();products=products.filter(p=>p.key!==button.dataset.siteRemove);paintSelected();dialog.querySelectorAll('[data-site-pick]').forEach(el=>el.checked=products.some(p=>p.key===el.dataset.sitePick));}
  if(button.hasAttribute('data-site-close')){if(await guard.canLeave())dialog.close();}
  if(button.hasAttribute('data-site-save')){busy=true;button.disabled=true;try{await guard.save();}catch(e){error(e.message);}finally{busy=false;button.disabled=false;}}
 },{signal:lifecycle.signal});
 bindMoneyInputs(dialog);paintSections();paintSelected();guard.accept();void search();return dialog;
}

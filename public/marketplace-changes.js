import {tableSizeControl} from './table-size.js';
import {api} from './api.js';
import {esc} from './ui.js';
import {currentLocale,html,t} from './i18n.js';
import {contentError,loadingState} from './content-state.js';
import {latestPageRead} from './latest-page-read.js';
import {marketplaceLogo} from './marketplace-branding.js';

const labels={added:'Yeni ilan',changed:'Güncellendi',review:'İnceleme gerekiyor',resolved:'İnceleme tamamlandı',removed:'Katalogda görünmüyor'};
const display=value=>value===null||value===undefined||value===''?'—':esc(String(value));

export function changesView(items){
 if(!items.length)return html`<p class="comparison-empty">Bu seçim için kayıtlı değişiklik yok.</p>`;
 const date=new Intl.DateTimeFormat(currentLocale(),{dateStyle:'short',timeStyle:'medium',timeZone:'Europe/Istanbul'});
 const rows=items.map(item=>{
  const time=new Date(item.at);
  const fields=item.changes.length?item.changes:[{field:labels[item.status]??'İlan durumu'}];
  const group=item.highlighted?'<tbody class="comparison-highlight">':'<tbody>';
  const marker=item.highlighted?'<small class="comparison-marker">'+t('Bildirimdeki değişiklik')+'</small>':'';
  return group+fields.map(({field,before,after},i)=>html`<tr>
   ${i===0?`<th scope="rowgroup" rowspan="${fields.length}">${marker}<strong>${display(item.title||item.sku)}</strong><small>${display(item.sku)}</small></th>
    <td rowspan="${fields.length}"><div class="comparison-identity">${marketplaceLogo(item.provider,'')}<span>${display(item.provider)}
      <small>${Number.isFinite(time.valueOf())?esc(date.format(time)):'—'}</small></span></div></td>
    <td rowspan="${fields.length}">${esc(t(labels[item.status]??'İlan değişikliği'))}</td>`:''}
   <td>${display(field)}</td><td>${display(before)}</td><td>${display(after)}</td>
  </tr>`).join('')+'</tbody>';
 }).join('');
 return html`<div class="comparison-scroll" tabindex="0" role="region" aria-label="Pazaryeri değişiklik geçmişi">
   <table class="comparison-table comparison-history"><thead><tr>
    <th scope="col">Ürün / Stok kodu</th><th scope="col">Pazaryeri / Aktarım zamanı</th><th scope="col">İşlem</th>
    <th scope="col">Değişen bilgi</th><th scope="col">Önceki değer</th><th scope="col">Yeni değer</th>
   </tr></thead>${rows}</table></div>`;
}

export function marketplaceChanges(panel,endpoint,alive){
 const state={page:0,pageSize:10},read=latestPageRead(state,()=>alive()&&!panel.hidden);
 let form,body,nav,message,context;
 async function update(page,quiet=false){
  if(!alive()||panel.hidden||(quiet&&(state.loading||state.page>0)))return;
  const request=read.begin();
  const search=new URLSearchParams({...context,page,pageSize:state.pageSize});
  if(!quiet)message.textContent=t('Değişiklikler yükleniyor…');
  try{
   const result=await api(endpoint('/marketplace-changes?'+search),'GET',undefined,{signal:request.signal});
   if(!request.active())return;
   const rows=changesView(result.items);
   const left=body.querySelector('.comparison-scroll')?.scrollLeft||0;
   if(rows!==state.rendered){
    body.innerHTML=state.rendered=rows;
    if(left)body.querySelector('.comparison-scroll')?.scrollTo(left,0);
   }
   state.page=result.page;
   message.textContent=t('Son aktarımlarda kaydedilen değişiklikler')+' · '+t('Sayfa')+' '+(state.page+1);
   if(context.auditId&&state.page===0&&!result.items[0]?.highlighted)
    message.textContent=t('Bildirimdeki kayıt artık görüntülenemiyor. Ürünün erişilebilir geçmişi aşağıda.');
   const pager=html`${tableSizeControl(state.pageSize,10)}<button type="button" data-step="-1" class="btn" ${state.page===0?'disabled':''}>Önceki</button>
     <button type="button" data-step="1" class="btn" ${result.hasMore?'':'disabled'}>Sonraki</button>`;
   if(state.pager!==pager)nav.innerHTML=state.pager=pager;
   if(!quiet)panel.closest('dialog').scrollTop=0;
  }catch(error){
   if(request.active()){
    message.textContent=error.message;
    if(!quiet){state.rendered=state.pager=null;body.innerHTML=contentError(error.message);nav.replaceChildren();}
   }
  }finally{request.finish();}
 }
 function open(data,item,notice){
  const options=data.providers.filter(p=>p.name!=='Shopify').map(p=>`<option value="${esc(p.name)}">${esc(p.name)}</option>`).join('');
  state.rendered=state.pager=null;
  state.page=0;
  panel.hidden=false;
  panel.innerHTML=html`<form class="comparison-filters">
    ${item?`<div><strong>${display(item.name||item.sku)}</strong><small>${display(item.sku)}</small></div>`:
     '<label>'+t('Ürün ara')+'<input type="search" name="query" maxlength="120" autocomplete="off" placeholder="'+t('Ürün adı veya stok kodu')+'"></label>'}
    <label>Pazaryeri<select name="provider"><option value="">Tüm pazaryerleri</option>${options}</select></label>
    <button type="submit" class="btn">Listele</button><button type="button" class="btn secondary" data-reload>Yenile</button>
   </form><div class="comparison-caption" role="status"></div><div data-results>${loadingState('Değişiklikler yükleniyor…')}</div>
   <nav class="comparison-pages" aria-label="Değişiklik sayfaları"></nav>`;
  form=panel.querySelector('form');body=panel.querySelector('[data-results]');nav=panel.querySelector('nav');message=panel.querySelector('[role=status]');
  if(notice)form.elements.provider.value=notice.provider;
  const filter=()=>{
   context={provider:form.elements.provider.value,query:form.elements.query?.value.trim()||'',...(item?{key:item.key}:{})};
   if(notice&&context.provider===notice.provider)context.auditId=notice.auditId;
   void update(0);
  };
  form.onsubmit=event=>{event.preventDefault();filter();};
  form.elements.provider.onchange=filter;
  form.querySelector('[data-reload]').onclick=filter;
  nav.onchange=event=>{
   if(!event.target.matches('select[data-table-size]'))return;
   state.pageSize=Number(event.target.value);void update(0);
  };
  nav.onclick=event=>{
   const button=event.target.closest('button[data-step]');
   if(button&&!state.loading)void update(state.page+Number(button.dataset.step));
  };
  filter();
 }
 return {open,refresh:()=>update(state.page,true),close:()=>{read.cancel();panel.hidden=true;}};
}

import {api} from './api.js';
import {contentError,loadingState} from './content-state.js';
import {latestPageRead} from './latest-page-read.js';
import {marketplaceLogo} from './marketplace-branding.js';
import {paginationButtons} from './pagination-controls.js';
import {confirmPendingChanges} from './pending-changes.js';
import {esc,openDialog} from './ui.js';

const pageSize=10;
const saleLabel=active=>active===true?'Satışa açık':active===false?'Satışa kapalı':'Durum doğrulanamadı';
const cardKey=item=>item.cardKey??item.key;
const rowMessage=row=>row.error||(row.saving?'Kaydediliyor…':row.pending||row.requests.size?'Aktarım sırada':row.message);

function offerCell(provider,offers,row){
 const brand=marketplaceLogo(provider)||esc(provider);
 const listings=offers.map(offer=>{
  const status=row.statuses.get(offer.key);
  const active=offer.active;
  const label=[provider,offers.length>1?offer.sku:'',saleLabel(active)].filter(Boolean).join(' · ');
  const title=[label,offer.reason,status?.message].filter(Boolean).join(' · ');
  const checked=row.draft.get(offer.key)??active;
  return `<label class="listing-sale-option" title="${esc(title)}">
   ${typeof active==='boolean'?'<input type="checkbox" data-sale-offer="'+esc(offer.key)+'" aria-label="'+esc(label)+'" '+(checked?'checked':'')+
    (offer.writable&&!row.saving&&!row.pending&&!row.requests.size?'':' disabled')+'>':'<span role="img" aria-label="'+esc(label)+'">?</span>'}
   ${offers.length>1?'<small>'+esc(offer.sku)+'</small>':''}
  </label>`;
 });
 return `<td><div class="listing-sale-market">${brand}${listings.join('')||
  '<span class="listing-sale-absent" title="İlan yok" aria-label="İlan yok">—</span>'}</div></td>`;
}

function rowContents(row,providers){
 const item=row.item;
 const byProvider=new Map();
 for(const offer of row.offers){
  if(!byProvider.has(offer.provider))byProvider.set(offer.provider,[]);
  byProvider.get(offer.provider).push(offer);
 }
 return `<th scope="row"><strong>${esc(item.title)}</strong>
  <small>${esc([item.sku,item.barcode].filter(Boolean).join(' · '))}</small></th>
  ${providers.map(provider=>offerCell(provider,byProvider.get(provider)??[],row)).join('')}
  <td class="listing-sale-save"><button type="button" data-listing-sale-save class="btn" aria-label="${esc(item.title)} satış durumunu kaydet"
   ${row.saving||row.pending||row.requests.size||!row.draft.size?'disabled':''}>Kaydet</button>
   <small role="status" data-sale-row-message>${esc(rowMessage(row)||'')}</small></td>`;
}

export function openListingSale({endpoint,current,refresh}){
 const rows=new Map(),model={};
 let dialog,view,items=[],providers=[],page=0,query='',timer,polling=false,dismissal,pageRevision=0;
 const lifetime=new AbortController();
 const alive=()=>current()&&dialog?.open&&view?.isConnected;
 const read=latestPageRead(model,alive);
 const dirtyRows=()=>[...rows.values()].filter(row=>row.draft.size);
 const loadOnExit=event=>{
  if(alive()&&([...rows.values()].some(row=>row.saving)||dirtyRows().length)){
   event.preventDefault();event.returnValue='';
  }
 };
 const draftGuard={
  attach(){window.addEventListener('beforeunload',loadOnExit);},
  dispose(){window.removeEventListener('beforeunload',loadOnExit);},
  async canLeave({source='',target=''}={}){
   if([...rows.values()].some(row=>row.saving))return false;
   const drafts=dirtyRows();
   if(!alive()||!drafts.length)return true;
   dismissal??=confirmPendingChanges({changes:drafts.map(row=>row.item.title),source,target,current:alive,
    save:async()=>{for(const row of drafts)if(!await save(row))return false;return true;},
    discard:()=>{for(const row of drafts)row.draft.clear();return true;}
   }).finally(()=>{dismissal=undefined;});
   return dismissal;
  }
 };
 dialog=openDialog('Pazaryerinde Ürün Aç/Kapat',`<div class="listing-sale-view">
  <form class="listing-sale-search" role="search"><label>Stok kartı ara<input type="search" name="query" maxlength="120" placeholder="Ürün adı, stok kodu veya barkod" autocomplete="off"></label>
   <button type="submit" class="btn">Ara</button></form>
  <div class="listing-sale-results" data-sale-results role="region" aria-label="Pazaryeri satış durumları" tabindex="0"></div>
  <nav data-sale-pages aria-label="Stok kartı sayfaları"></nav>
 </div>`,{className:'inventory-dialog listing-sale-dialog',draftGuard});
 view=dialog.querySelector('.listing-sale-view');
 const form=view.querySelector('form'),results=view.querySelector('[data-sale-results]'),pages=view.querySelector('[data-sale-pages]');
 const salePath=params=>endpoint('/listing-sale?'+new URLSearchParams(params));

 function paintRow(row){
  const element=results.querySelector(`[data-sale-row="${cardKey(row.item)}"]`);
  if(!element)return;
  const focused=document.activeElement;
  const focusKey=element.contains(focused)?focused.dataset.saleOffer:null;
  const focusSave=element.contains(focused)&&focused.hasAttribute('data-listing-sale-save');
  element.innerHTML=rowContents(row,providers);
  if(focusKey)element.querySelector(`[data-sale-offer="${focusKey}"]:not(:disabled)`)?.focus({preventScroll:true});
  if(focusSave)element.querySelector('[data-listing-sale-save]:not(:disabled)')?.focus({preventScroll:true});
 }

 function applyResults(pageRows,data){
  let refreshStock=false;
  for(const row of pageRows){
   const entry=data.cards[cardKey(row.item)];
   if(!entry)continue;
   row.offers=entry.offers;
   row.pending=entry.pending;
   for(const [id,status] of Object.entries(entry.statuses)){
    if(!status.done||!row.requests.delete(id))continue;
    row.statuses.set(status.listingKey,status);
    const offer=row.offers.find(offer=>offer.key===status.listingKey);
    if(status.state==='succeeded'){
     if(offer)offer.active=status.active;
     refreshStock=true;
    }else row.failures.push([offer?.provider,status.message||'Pazaryeri işlemi tamamlanamadı.'].filter(Boolean).join(' · '));
    if(!row.requests.size)row.message=row.failures.length?[...new Set(row.failures)].join(' · '):'Satış durumu doğrulandı.';
   }
  }
  if(refreshStock)void refresh({quiet:true});
 }

 function schedule(){
  if(!alive()||model.loading||timer||polling||!items.some(row=>row.pending||row.requests.size))return;
  timer=setTimeout(poll,3500);
 }

 async function poll(){
  timer=undefined;
  if(!alive()||model.loading)return;
  const pending=items.filter(row=>!row.saving&&(row.pending||row.requests.size));
  if(!pending.length)return;
  const cards=pending.map(row=>cardKey(row.item)).join(',');
  const requests=pending.flatMap(row=>[...row.requests]).slice(0,100).join(',');
  const revision=pageRevision;
  polling=true;
  try{
   const data=await api(salePath({cards,requests}),'GET',undefined,{signal:lifetime.signal});
   if(!alive()||revision!==pageRevision)return;
   const ready=pending.filter(row=>!row.saving);
   applyResults(ready,data);
   if(!model.loading)ready.forEach(paintRow);
  }catch{
   if(alive()&&revision===pageRevision)for(const row of pending){
    if(row.saving)continue;
    row.message='Aktarım sonucu yeniden kontrol ediliyor.';
    if(!model.loading)paintRow(row);
   }
  }finally{polling=false;schedule();}
 }

 async function load(){
  pageRevision++;
  const request=read.begin();
  clearTimeout(timer);timer=undefined;
  results.setAttribute('aria-busy','true');view.classList.add('listing-sale-loading');pages.inert=true;
  if(!items.length)results.innerHTML=loadingState('Stok kartları yükleniyor…',{compact:true});
  try{
   const params=new URLSearchParams({query,page,pageSize,filter:'all'});
   const result=await api(endpoint('?'+params),'GET',undefined,{signal:request.signal});
   if(!request.active())return;
   const pageRows=result.items.filter(item=>!item.removed&&!item.pending).map(item=>{
    const key=cardKey(item);
    if(!rows.has(key))rows.set(key,{item,offers:[],pending:false,saving:false,draft:new Map(),requests:new Set(),statuses:new Map(),failures:[]});
    return rows.get(key);
   });
   const excludedProviders=new Set(['Shopify']);
   if(pageRows.length){
    const cards=pageRows.map(row=>cardKey(row.item)).join(',');
    const requests=pageRows.flatMap(row=>[...row.requests]).slice(0,100).join(',');
    const state=await api(salePath({cards,requests}),'GET',undefined,{signal:request.signal});
    if(!request.active())return;
    applyResults(pageRows.filter(row=>!row.saving),state);
    for(const provider of state.excludedProviders??[])excludedProviders.add(provider);
   }
   items=pageRows;page=result.page??page;
   providers=[...new Set([...(result.catalogs??[]).map(row=>row.providerLabel),...items.flatMap(row=>row.offers.map(offer=>offer.provider))])]
    .filter(provider=>!excludedProviders.has(provider));
   const order=result.providers??[];
   providers.sort((a,b)=>(order.indexOf(a)+1||Infinity)-(order.indexOf(b)+1||Infinity));
   results.innerHTML=items.length?`<table class="listing-sale-table" data-table-fit data-local-sticky-head style="--sale-channels:${providers.length}">
    <thead><tr><th scope="col">Ürün / SKU</th>${providers.map(provider=>'<th scope="col">'+esc(provider)+'</th>').join('')}<th scope="col">İşlem</th></tr></thead>
    <tbody>${items.map(row=>'<tr data-sale-row="'+esc(cardKey(row.item))+'">'+rowContents(row,providers)+'</tr>').join('')}</tbody></table>`
    :'<p class="form-help">Eşleşen stok kartı bulunamadı.</p>';
   results.scrollTo({top:0,left:0});
   const count=Math.ceil(result.total/pageSize);
   pages.innerHTML=count>1?paginationButtons({page,count,attribute:'data-sale-page'}):'';
  }catch(error){
   if(request.active()){items=[];results.innerHTML=contentError(error.message);pages.replaceChildren();}
  }finally{
   if(request.finish()){
    results.removeAttribute('aria-busy');view.classList.remove('listing-sale-loading');pages.inert=false;schedule();
   }
  }
 }

 async function save(row){
  if(!alive()||row.saving||!row.draft.size||row.pending||row.requests.size)return false;
  const fingerprint=JSON.stringify([...row.draft]);
  const changes=row.attempt?.fingerprint===fingerprint?row.attempt.changes:
   [...row.draft].map(([listingKey,active])=>({listingKey,active,requestId:crypto.randomUUID()}));
  row.attempt={fingerprint,changes};
  row.saving=true;row.error='';row.message='';row.statuses.clear();row.failures=[];
  paintRow(row);
  try{
   const result=await api(salePath({card:cardKey(row.item)}),'POST',{confirmed:true,changes},{confirmed:true});
   if(!alive())return false;
   row.requests=new Set(result.requests.map(({requestId})=>requestId));
   row.pending=true;row.draft.clear();row.attempt=undefined;
   return true;
  }catch(error){
   if(alive())row.error=error.message;
   return false;
  }finally{row.saving=false;if(alive()){paintRow(row);schedule();}}
 }

 form.onsubmit=event=>{event.preventDefault();query=form.elements.query.value.trim();page=0;void load();};
 results.onchange=event=>{
  const input=event.target;
  if(!input.matches('[data-sale-offer]')||model.loading)return;
  const row=rows.get(input.closest('[data-sale-row]').dataset.saleRow);
  const offer=row.offers.find(offer=>offer.key===input.dataset.saleOffer);
  if(input.checked===offer.active)row.draft.delete(offer.key);
  else row.draft.set(offer.key,input.checked);
  row.error='';row.message='';
  const element=input.closest('[data-sale-row]');
  element.querySelector('[data-listing-sale-save]').disabled=!row.draft.size;
  element.querySelector('[data-sale-row-message]').textContent='';
 };
 results.onclick=event=>{
  const button=event.target.closest('[data-listing-sale-save]');
  if(button&&!button.disabled&&!model.loading)void save(rows.get(button.closest('[data-sale-row]').dataset.saleRow));
 };
 pages.onclick=event=>{
  const button=event.target.closest('[data-sale-page]');
  if(button&&!button.disabled&&!model.loading){page=Number(button.dataset.salePage);void load();}
 };
 dialog.addEventListener('close',()=>{clearTimeout(timer);read.cancel();lifetime.abort();},{once:true});
 form.elements.query.focus();void load();
}

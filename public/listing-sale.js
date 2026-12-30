import {tableSizeControl} from './table-size.js';
import {api} from './api.js';
import {contentError,loadingState} from './content-state.js';
import {latestPageRead} from './latest-page-read.js';
import {marketplaceLogo} from './marketplace-branding.js';
import {paginationButtons} from './pagination-controls.js';
import {confirmPendingChanges} from './pending-changes.js';
import {esc,openDialog} from './ui.js';
import {watchStockChanges} from './workspace-page-cache.js';


const saleLabel=active=>active===true?'Satışa açık':active===false?'Satışa kapalı':'Durum doğrulanamadı';
const cardKey=item=>item.cardKey??item.key;
const rowMessage=row=>row.error||(row.saving?'Kaydediliyor…':row.pending||row.requests.size?'Aktarım sırada':
 row.draft.size?row.draft.size+' ilan değişecek.':row.message);

/** Group a single card for display only. Writes and receipts still use distinct listing keys. */
export function saleOfferGroups(offers,draft=new Map()){
 const groups=new Map(),seen=new Map();
 for(const offer of offers){
  const {key,provider}=offer;
  const sku=String(offer.sku??'');
  const id=JSON.stringify([provider,sku,sku.trim()?null:key]);
  if(!groups.has(id))groups.set(id,{key,provider,sku,targets:[],writable:true,repeated:false});
  const group=groups.get(id);
  const previous=seen.get(key);
  if(previous){
   if(previous.group===group){
    group.repeated=true;
    if(previous.offer.active!==offer.active)group.conflict=true;
    if(offer.writable!==true)group.writable=false;
    continue;
   }
   // A key shared by two different targets cannot be addressed safely by the batch endpoint.
   previous.group.writable=group.writable=false;
  }
  seen.set(key,{group,offer});
  group.targets.push(offer);
  if(!key||offer.writable!==true||typeof offer.active!=='boolean')group.writable=false;
 }
 return [...groups.values()].map(group=>{
  const states=group.targets.map(offer=>draft.get(offer.key)??offer.active);
  const known=!group.conflict&&states.every(value=>typeof value==='boolean');
  return {...group,known,writable:known&&group.writable,checked:known&&states.every(Boolean),mixed:known&&states.includes(true)&&states.includes(false)};
 });
}

export function setSaleChoice(row,key,checked){
 if(row.saving||row.pending||row.requests.size||typeof checked!=='boolean')return false;
 const group=saleOfferGroups(row.offers,row.draft).find(group=>group.key===key);
 if(!group?.writable)return false;
 for(const offer of group.targets){
  if(offer.active===checked)row.draft.delete(offer.key);
  else row.draft.set(offer.key,checked);
 }
 return true;
}

function offerCell(provider,groups,row){
 const brand=marketplaceLogo(provider)||esc(provider);
 const listings=groups.map(({key,sku,targets,known,mixed,checked,writable,repeated})=>{
  const multiple=targets.length>1;
  const code=groups.length>1||multiple||repeated?sku:'';
  // The switch edits the listing flag. Stock depletion must not change the user's selection.
  const empty=checked&&targets.every(offer=>offer.outOfStock===true);
  const state=empty?'İlan etkin · Stok yok':mixed?'Kısmen satışa açık':saleLabel(known?checked:null);
  const label=[provider,code,multiple?targets.length+' ilan':'',state].filter(Boolean).join(' · ');
  const notes=targets.flatMap(offer=>[offer.reason,row.statuses.get(offer.key)?.message]);
  const title=[label,...new Set(notes.filter(Boolean))].join(' · ');
  return `<label class="listing-sale-option" title="${esc(title)}">
   ${known?'<input type="checkbox" data-sale-offer="'+esc(key)+'" aria-label="'+esc(label)+'" '+(checked?'checked':'')+
    (mixed?' data-sale-mixed':'')+(writable&&!row.saving&&!row.pending&&!row.requests.size?'':' disabled')+'>':'<span role="img" aria-label="'+esc(label)+'">?</span>'}
   ${code?'<small>'+esc(code)+'</small>':''}${empty?'<small>Stok yok</small>':''}
  </label>`;
 });
 return `<td><div class="listing-sale-market">${brand}${listings.join('')||
  '<span class="listing-sale-absent" title="İlan yok" aria-label="İlan yok">—</span>'}</div></td>`;
}

export function listingSaleRow(row,providers){
 const item=row.item;
 const byProvider=new Map();
 for(const offer of saleOfferGroups(row.offers,row.draft)){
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

export function openListingSale({endpoint,current,refresh,company}){
 const rows=new Map(),model={};
 let dialog,view,items=[],providers=[],pageSize=10,page=0,query='',timer,polling=false,dismissal,pageRevision=0;
 const lifetime=new AbortController();
 const alive=()=>current()&&dialog?.open&&view?.isConnected;
 const read=latestPageRead(model,alive);
 const dirtyRows=()=>[...rows.values()].filter(row=>row.draft.size);
 const editing=()=>[...rows.values()].some(row=>row.saving||row.draft.size);
 let refreshQueued=false;
 const loadOnExit=event=>{
  if(alive()&&editing()){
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
   dismissal??=confirmPendingChanges({changes:drafts.map(row=>row.item.title+' · '+row.draft.size+' ilan'),source,target,current:alive,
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

 function paint(element,markup){
  const focused=document.activeElement;
  const focusRow=element.contains(focused)?focused.closest('[data-sale-row]')?.dataset.saleRow:null;
  element.innerHTML=markup;
  for(const input of element.querySelectorAll('[data-sale-mixed]'))input.indeterminate=true;
  if(!focusRow)return;
  const target=results.querySelector(`[data-sale-row="${focusRow}"]`);
  const selector=focused.dataset.saleOffer?`[data-sale-offer="${focused.dataset.saleOffer}"]`:'[data-listing-sale-save]';
  target?.querySelector(selector+':not(:disabled)')?.focus({preventScroll:true});
 }

 function paintRow(row){
  const element=results.querySelector(`[data-sale-row="${cardKey(row.item)}"]`);
  if(element)paint(element,listingSaleRow(row,providers));
 }

 function applyResults(pageRows,data){
  let refreshStock=false;
  for(const row of pageRows){
   const entry=data.cards[cardKey(row.item)];
   if(!entry){row.offers=[];row.pending=false;continue;}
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

 // A stock event must not replace an unsaved choice or interrupt an in-flight submission.
 function refreshIfReady(){
  if(!refreshQueued||!alive()||editing())return;
  refreshQueued=false;
  void load({quiet:!view.classList.contains('listing-sale-loading')});
 }

 async function load({quiet=false}={}){
  pageRevision++;
  const request=read.begin();
  clearTimeout(timer);timer=undefined;
  if(!quiet){results.setAttribute('aria-busy','true');view.classList.add('listing-sale-loading');pages.inert=true;}
  if(!items.length)results.innerHTML=loadingState('Stok kartları yükleniyor…',{compact:true});
  try{
   const params=new URLSearchParams({query,page,pageSize,filter:'all'});
   const result=await api(endpoint('?'+params),'GET',undefined,{signal:request.signal});
   if(!request.active())return;
   const cardsOnPage=result.items.filter(item=>!item.removed&&!item.pending);
   const pageRows=cardsOnPage.map(item=>{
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
    if(quiet&&editing()){refreshQueued=true;return;}
    pageRows.forEach((row,index)=>{row.item=cardsOnPage[index];});
    applyResults(pageRows.filter(row=>!row.saving),state);
    for(const provider of state.excludedProviders??[])excludedProviders.add(provider);
   }else if(quiet&&editing()){refreshQueued=true;return;}
   items=pageRows;page=result.page??page;
   providers=[...new Set([...(result.catalogs??[]).map(row=>row.providerLabel),...items.flatMap(row=>row.offers.map(offer=>offer.provider))])]
    .filter(provider=>!excludedProviders.has(provider));
   const order=result.providers??[];
   providers.sort((a,b)=>(order.indexOf(a)+1||Infinity)-(order.indexOf(b)+1||Infinity));
   const top=quiet?results.scrollTop:0,left=quiet?results.scrollLeft:0;
   results.style.setProperty('--sale-channels',String(providers.length));
   paint(results,items.length?`<table class="listing-sale-table" data-table-fit data-local-sticky-head>
    <thead><tr><th scope="col">Ürün / SKU</th>${providers.map(provider=>'<th scope="col">'+esc(provider)+'</th>').join('')}<th scope="col">İşlem</th></tr></thead>
    <tbody>${items.map(row=>'<tr data-sale-row="'+esc(cardKey(row.item))+'">'+listingSaleRow(row,providers)+'</tr>').join('')}</tbody></table>`
    :'<p class="form-help">Eşleşen stok kartı bulunamadı.</p>');
   results.scrollTo({top,left,behavior:'instant'});
   const count=Math.ceil(result.total/pageSize);
   pages.innerHTML=result.total>10?tableSizeControl(pageSize,10)+paginationButtons({page,count,attribute:'data-sale-page'}):'';
  }catch(error){
   if(request.active()&&(!quiet||!items.length||[401,403,404].includes(error.status))){
    items=[];results.innerHTML=contentError(error.message);pages.replaceChildren();
   }
  }finally{
   if(request.finish()){
    results.removeAttribute('aria-busy');view.classList.remove('listing-sale-loading');pages.inert=false;schedule();
   }
  }
 }

 async function save(row){
  if(!alive()||row.saving||!row.draft.size||row.pending||row.requests.size)return false;
  const writable=new Set(saleOfferGroups(row.offers).filter(group=>group.writable).flatMap(group=>group.targets.map(offer=>offer.key)));
  if([...row.draft.keys()].some(key=>!writable.has(key))){
   row.error='İlan veya gönderim yetkisi değişti. Seçimleri yeniden kontrol edin.';
   paintRow(row);return false;
  }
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
  }finally{row.saving=false;if(alive()){paintRow(row);schedule();refreshIfReady();}}
 }

 form.onsubmit=event=>{event.preventDefault();query=form.elements.query.value.trim();page=0;void load();};
 results.onchange=event=>{
  const input=event.target;
  if(!input.matches('[data-sale-offer]')||view.classList.contains('listing-sale-loading'))return;
  const row=rows.get(input.closest('[data-sale-row]').dataset.saleRow);
  if(!setSaleChoice(row,input.dataset.saleOffer,input.checked))return;
  row.error='';row.message='';
  paintRow(row);refreshIfReady();
 };
 results.onclick=event=>{
  const button=event.target.closest('[data-listing-sale-save]');
  if(button&&!button.disabled&&!view.classList.contains('listing-sale-loading'))void save(rows.get(button.closest('[data-sale-row]').dataset.saleRow));
 };
 pages.onchange=event=>{pageSize=Number(event.target.value);page=0;void load();};
 pages.onclick=event=>{
  const button=event.target.closest('[data-sale-page]');
  if(button&&!button.disabled&&!pages.inert){page=Number(button.dataset.salePage);void load();}
 };
 const stopWatching=watchStockChanges(company,()=>{refreshQueued=true;refreshIfReady();});
 dialog.addEventListener('close',()=>{stopWatching();clearTimeout(timer);read.cancel();lifetime.abort();},{once:true});
 form.elements.query.focus();void load();
}

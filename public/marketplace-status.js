import {bindSetAnalysis} from './inventory-set-analysis.js';
import {marketplaceChanges} from './marketplace-changes.js';
import {api} from './api.js';
import {contentError,loadingState} from './content-state.js';
import {showDesktopDialog} from './desktop-dialog.js';
import {bindIdentifierCopy} from './product-identifiers.js';
import {html,t} from './i18n.js';
import {latestPageRead} from './latest-page-read.js';
import {watchStockChanges} from './workspace-page-cache.js';
import {saveReportFile,downloadStatus} from './report-download.js';
import {marketplaceSummary,marketplaceMatrix,marketplacePages,marketplaceDetail,listingSources} from './marketplace-status-view.js';

// Only a server-confirmed alias may change the selected card. Never guess from a SKU or title.
export function resolvedComparisonItem(result,requestedKey){
 if(!Array.isArray(result?.providers)||!Array.isArray(result.items))throw new Error(t('Pazaryeri verileri okunamadı.'));
 if(!result.items.length)return null;
 const key=result.resolvedKey??requestedKey;
 const item=result.items[0];
 if(result.items.length!==1||!key||item?.key!==key)throw new Error(t('Ürün kimliği doğrulanamadı.'));
 return item;
}

export function openMarketplaceStatus({endpoint,company,current,onCreate,notice,compareListings=false}){
 const dialog=document.createElement('dialog');
 dialog.className='inventory-dialog stock-comparison-dialog';
 dialog.setAttribute('aria-labelledby','comparison-title');
 dialog.innerHTML=html`<div class="dialog-head"><h2 id="comparison-title">Pazaryeri Analizi</h2>
  <button type="button" class="btn close" aria-label="Geri">Geri</button></div>
  <div class="dialog-body">
   <div class="comparison-switch" role="group" aria-label="Pazaryeri görünümü">
    <button type="button" class="btn" data-summary aria-pressed="true">Karşılaştırma</button>
    <button type="button" class="btn" data-changes aria-pressed="false" disabled>Değişiklik geçmişi</button>
   </div>
   <div data-history hidden></div>
   <div data-comparison-list>
    <div class="listing-scope" role="group" aria-label="Karşılaştırma kapsamı">
     <button type="button" class="btn" data-scope="cards" aria-pressed="true">Stok kartları</button>
     <button type="button" class="btn" data-scope="offers" aria-pressed="false">İlan karşılaştırması</button>
    </div>
    <div class="listing-pair" hidden>
     <label>Kaynak pazaryeri<select data-origin></select></label>
     <label>Hedef pazaryeri<select data-destination></select></label>
     <small>Satışa kapalı ve stoksuz ilanlar dahildir. Bu ekran 45 saniyede bir son katalog kayıtlarını okur.</small>
    </div>
    <details data-set-analysis><summary class="btn">Set analizi ve eşleşme kontrolü</summary><div></div></details>
    <div class="comparison-channels" role="group" aria-label="Kaynak pazaryeri"></div>
    <form class="comparison-filters" role="search">
     <label>Ürün ara<input type="search" name="query" maxlength="120" placeholder="Ürün adı, stok kodu veya barkod" autocomplete="off"></label>
     <label>Görünüm<select name="filter"><option value="all">Tüm ürünler</option>
      <option value="active">Stoklu ve satışa açık</option><option value="closed">Kapalı veya stoksuz</option></select></label>
     <button type="submit" class="btn">Ara</button>
     <button type="button" class="btn secondary" data-comparison-refresh>Yenile</button>
    </form>
    <div class="listing-counts" hidden role="group" aria-label="İlan durumu">
     <button class="btn" type="button" data-result="all">Tümü <strong></strong></button>
     <button class="btn" type="button" data-result="missing">Eksik <strong></strong></button>
     <button class="btn" type="button" data-result="present">Tam <strong></strong></button>
     <button class="btn" type="button" data-result="review">Kontrol / Veri yok <strong></strong></button>
    </div>
    <div class="comparison-report">
     <div class="comparison-caption" role="status" aria-live="polite"></div>
     <button type="button" class="btn" data-listing-excel hidden disabled>Excel’e aktar</button>
     <small data-export-feedback role="status" hidden></small>
    </div>
    <div data-comparison-table>${loadingState('Pazaryerleri kontrol ediliyor…')}</div>
    <nav class="comparison-pages" aria-label="Ürün sayfaları"></nav>
   </div>
   <div data-comparison-detail hidden></div>
  </div>`;
 document.body.append(dialog);
 const title=dialog.querySelector('h2'),list=dialog.querySelector('[data-comparison-list]'),detail=dialog.querySelector('[data-comparison-detail]');
 const summary=list.querySelector('.comparison-channels'),form=list.querySelector('form'),caption=list.querySelector('.comparison-caption');
 const table=list.querySelector('[data-comparison-table]'),pages=list.querySelector('nav');
 const alive=()=>dialog.open&&dialog.isConnected&&current();
 bindIdentifierCopy(dialog,alive);
 if(!notice)bindSetAnalysis(dialog,{endpoint,company,alive,inspect:(item,button)=>{
  if(!alive()||!data||data.showPrices===false||model.loading||selected||list.hidden)return false;
  previousScroll=dialog.scrollTop;
  trigger=button;
  showDetail(item);
  return true;
 }});
 let renderedPager='';
 const model={provider:'',target:'',presence:'',query:'',filter:'all',page:0,pageSize:10},read=latestPageRead(model,alive);
 const pair=list.querySelector('.listing-pair'),counts=list.querySelector('.listing-counts');
 const origin=pair.querySelector('[data-origin]'),destination=pair.querySelector('[data-destination]');
 const excel=list.querySelector('[data-listing-excel]'),feedback=list.querySelector('[data-export-feedback]');
 let exporting=null;
 function updateExport(){
  excel.hidden=!model.presence;
  excel.disabled=Boolean(exporting||model.loading||!data?.presence||(!data.total&&form.elements.query.value.trim()===model.query));
  excel.textContent=t(exporting?'Excel hazırlanıyor…':'Excel’e aktar');
 }
 function cancelExport(){
  exporting?.abort();
  feedback.hidden=true;
 }
 excel.onclick=async()=>{
  if(excel.disabled||!alive()||list.hidden||!model.presence)return;
  if(form.elements.query.value.trim()!==model.query){
   await load(applySearch());
   if(!alive()||list.hidden||excel.disabled||!data?.presence||!data.total||form.elements.query.value.trim()!==model.query)return;
  }
  const {provider,target,filter,presence,query}=model;
  const controller=new AbortController();
  const valid=()=>alive()&&!list.hidden&&!controller.signal.aborted;
  exporting=controller;
  feedback.hidden=true;
  updateExport();
  try{
   const params=new URLSearchParams({provider,target,filter,presence,query,export:'xlsx'});
   const [result,{comparisonWorkbook}]=await Promise.all([
    api(endpoint('/marketplace-status?'+params),'GET',undefined,{signal:controller.signal}),
    import('./marketplace-status-xlsx.js')
   ]);
   if(!valid())return;
   if(result?.company!==Number(company)||result.provider!==provider||result.target!==target||
      result.presence!==presence||result.filter!==filter||!Array.isArray(result.items)||result.items.length!==result.total){
    throw new Error(t('Excel için ürün listesi doğrulanamadı. Yenileyip tekrar deneyin.'));
   }
   if(!result.total)throw new Error(t('Bu filtrelerle aktarılacak ürün bulunamadı.'));
   const blob=await comparisonWorkbook({...result,query,showPrices:data.showPrices!==false&&result.showPrices!==false});
   if(!valid())return;
   const filename='Omnigo-Ilan-'+result.company+'-'+new Date().toISOString().slice(0,10)+'.xlsx';
   const saved=await saveReportFile(blob,filename,valid,globalThis,null,{browserDownload:true});
   if(valid()){
    feedback.textContent=downloadStatus(saved);
    feedback.hidden=false;
   }
  }catch(error){
   if(valid()){
    feedback.textContent=error.message||t('Excel dosyası hazırlanamadı.');
    feedback.hidden=false;
   }
  }finally{
   exporting=null;
   updateExport();
   if(pendingRefresh&&alive())void refresh();
  }
 };
 function syncScope(){
  for(const button of list.querySelectorAll('[data-scope]')){
   button.setAttribute('aria-pressed',String((button.dataset.scope==='offers')===Boolean(model.presence)));
  }
  pair.hidden=!model.presence;
  counts.hidden=!model.presence||!data?.presenceCounts;
  if(!model.presence)return;
  const names=(data?.providers??[]).map(p=>p.name).filter(name=>name!=='Shopify');
  for(const select of [origin,destination]){
   const values=['',...names.filter(name=>select===origin||name!==model.provider)];
   if(values.length!==select.options.length||values.some((v,i)=>v!==select.options[i].value)){
    select.replaceChildren(...values.map(v=>new Option(v||t(select===origin?'Tüm pazaryerleri':'Tüm diğer pazaryerleri'),v)));
   }
   select.value=select===origin?model.provider:model.target;
  }
  for(const button of counts.querySelectorAll('[data-result]')){
   const key=button.dataset.result;
   button.setAttribute('aria-pressed',String(key===model.presence));
   button.querySelector('strong').textContent=data?.presenceCounts?.[key]?.toLocaleString('tr-TR')??'—';
  }
 }
 let detailMarkup,summaryMarkup,matrixMarkup,data,selected,previousScroll=0,trigger,child=false,dirty=false;
 const historyPanel=dialog.querySelector('[data-history]'),history=marketplaceChanges(historyPanel,endpoint,alive);
 const changes=dialog.querySelector('[data-changes]'),comparison=dialog.querySelector('[data-summary]');
 const detailRead=latestPageRead({},()=>alive()&&Boolean(selected)&&!child&&historyPanel.hidden);
 let historyScroll=0,pendingRefresh=false;
 async function openNotice(){
  const request=read.begin();
  try{
   const key=notice.productKey;
   if(!/^[a-f0-9]{64}$/.test(key)||!Number.isSafeInteger(notice.auditId)||notice.auditId<1)
    throw new Error(t('Bildirimdeki ürün bilgisi doğrulanamadı.'));
   const result=await api(endpoint('/marketplace-status?'+new URLSearchParams({key})),'GET',undefined,{signal:request.signal});
   if(!request.active())return;
   const item=result.items.find(entry=>entry.key===key);
   if(!item||!result.providers.some(p=>p.name===notice.provider&&p.name!=='Shopify'))
    throw new Error(t('Bu ürün veya pazaryeri artık listede görünmüyor.'));
   list.hidden=true;
   history.open(result,item,notice);
  }catch(error){
   if(request.active())table.innerHTML=contentError(error.message);
  }finally{request.finish();}
 }
 function switchView(open){
  if(!alive()||child||open===!historyPanel.hidden||!data)return;
  cancelExport();
  changes.setAttribute('aria-pressed',String(open));
  comparison.setAttribute('aria-pressed',String(!open));
  if(open){historyScroll=dialog.scrollTop;read.cancel();table.removeAttribute('aria-busy');}
  list.hidden=open||Boolean(selected);
  detail.hidden=open||!selected;
  if(open){
   detailRead.cancel();
   history.open(data,selected);
   dialog.scrollTop=0;
  }else{
   history.close();
   dialog.scrollTop=historyScroll;
   void refresh();
  }
 }
 changes.onclick=()=>switchView(true);
 comparison.onclick=()=>switchView(false);
 const applySearch=()=>({query:form.elements.query.value.trim(),filter:form.elements.filter.value,page:0});
 function showDetail(item){
  cancelExport();
  selected=item;
  changes.disabled=true;
  title.textContent=t('Ürün Bazında Pazaryeri Analizi');
  detail.innerHTML=detailMarkup=marketplaceDetail(data,item,Boolean(onCreate));
  for(const button of detail.querySelectorAll('[data-create-market]'))button.disabled=true;
  list.hidden=true;
  detail.hidden=false;
  dialog.scrollTop=0;
  dialog.querySelector('.close').focus({preventScroll:true});
  void refresh();
 }
 async function refresh(){
  if(!alive()||document.hidden||child||model.loading||exporting)return;
  pendingRefresh=false;
  if(!historyPanel.hidden)return history.refresh();
  if(notice)return openNotice();
  if(!selected)return load({},false,true);
  const request=detailRead.begin();
  try{
   const result=await api(endpoint('/marketplace-status?'+new URLSearchParams({key:selected.key,resolveAlias:'1'})),'GET',undefined,{signal:request.signal});
   if(!request.active())return;
   const item=resolvedComparisonItem(result,selected.key);
   if(!item){
    dirty=true;
    back();
    return;
   }
   const source=detail.querySelector('[data-comparison-source]')?.value;
   const left=detail.querySelector('.comparison-scroll')?.scrollLeft||0;
   const codesLeft=detail.querySelector('.product-workspace-table')?.scrollLeft||0;
   const latest={...result,showPrices:data.showPrices!==false&&result.showPrices!==false,provider:source||data.provider};
   const markup=marketplaceDetail(latest,item,Boolean(onCreate));
   selected=item;
   data.providers=result.providers;
   data.showPrices=latest.showPrices;
   dirty=true;
   if(detailMarkup!==markup||detail.querySelector('[data-stale]')){
    detail.innerHTML=detailMarkup=markup;
    const scroll=detail.querySelector('.comparison-scroll');
    if(scroll)scroll.scrollLeft=left;
    const codes=detail.querySelector('.product-workspace-table');
    if(codes)codes.scrollLeft=codesLeft;
   }
   changes.disabled=false;
   for(const button of detail.querySelectorAll('[data-create-market]:not([data-awaiting-confirmation])'))button.disabled=false;
  }catch(error){
   if(request.active()){
    detail.querySelector('[data-stale]')?.remove();
    const warning=document.createElement('p');
    warning.dataset.stale='';
    warning.textContent=t('Son kontrol tamamlanamadı.')+' '+error.message;
    detail.append(warning);
    for(const button of detail.querySelectorAll('[data-create-market]'))button.disabled=true;
   }
  }finally{request.finish();}
 }
 async function load(filters={},move=false,quiet=false){
  if(!alive()||child||!historyPanel.hidden)return;
  pendingRefresh=false;
  Object.assign(model,filters);
  if(model.provider===model.target)model.target='';
  const {provider,page,pageSize,query,filter,presence,target}=model;
  const params=new URLSearchParams({provider,page,pageSize,query,filter});
  if(presence){params.set('presence',presence);params.set('target',target);}
  const request=read.begin();
  table.setAttribute('aria-busy','true');
  if(!quiet)cancelExport();
  updateExport();
  if(!quiet){
   changes.disabled=true;
   table.inert=true;
   caption.textContent=t('Ürünler yükleniyor…');
  }
  try{
   const result=await api(endpoint('/marketplace-status?'+params),'GET',undefined,{signal:request.signal});
   if(!request.active()||pendingRefresh||!historyPanel.hidden||selected)return;
   if(!Array.isArray(result?.providers)||!Array.isArray(result.items))throw new Error(t('Pazaryeri verileri okunamadı.'));
   if(presence&&(!result.presenceCounts||result.presence!==presence||result.target!==target))throw new Error(t('Pazaryeri verileri okunamadı.'));
   data=result;
   model.page=data.page;
   model.provider=data.provider;
   syncScope();
   const focused=document.activeElement?.dataset.channel;
   const focusedKey=document.activeElement?.dataset.comparisonProduct;
   const left=table.querySelector('.comparison-scroll')?.scrollLeft||0;
   const channels=marketplaceSummary(data);
   if(channels!==summaryMarkup){summary.innerHTML=channels;summaryMarkup=channels;}
   if(focused!==undefined)[...summary.children].find(el=>el.dataset.channel===focused)?.focus({preventScroll:true});
   caption.textContent=(data.provider||t('Tüm pazaryerleri'))+' · '+data.total.toLocaleString('tr-TR')+' '+t('ürün');
   if(presence){
    const source=data.providers.find(p=>p.name===provider);
    const destinationChannel=data.providers.find(p=>p.name===target);
    const scope=[provider||t('Tüm pazaryerleri'),target].filter(Boolean).join(' → ');
    const lines=[scope,data.total.toLocaleString('tr-TR')+' '+t('ürün')];
    if(provider&&!source?.ready)lines.push(t('Kaynak kataloğu doğrulanamadı.'));
    if(target&&!destinationChannel?.complete)lines.push(t('Hedef kataloğu eksik. Doğrulanamayan ürünler eksik sayılmaz.'));
    if(!target)lines.push(t('Eksik: en az bir pazaryerinde yok. Tam: tümünde var.'));
    lines.push(t('Turuncu: var · Kırmızı: yok · Mavi: eşleşme kontrolü · Gri: veri yok'));
    caption.textContent=lines.join(' · ');
   }
   const matrix=marketplaceMatrix(data);
   if(matrix!==matrixMarkup){
    table.innerHTML=matrix;matrixMarkup=matrix;
    if(focusedKey)Array.from(table.querySelectorAll('[data-comparison-product]'))
     .find(button=>button.dataset.comparisonProduct===focusedKey)?.focus({preventScroll:true});
   }
   const pager=marketplacePages(data);
   if(renderedPager!==pager)pages.innerHTML=renderedPager=pager;
   const scroll=table.querySelector('.comparison-scroll');
   if(scroll&&!Object.hasOwn(filters,'provider')&&!Object.hasOwn(filters,'target'))scroll.scrollLeft=left;
   if(move){
    const anchor=Object.hasOwn(filters,'provider')&&dialog.clientHeight>310?form:caption;
    const bar=dialog.querySelector(':scope > [data-workspace-heading]');
    const top=bar?.getBoundingClientRect().bottom??dialog.getBoundingClientRect().top;
    dialog.scrollTop+=anchor.getBoundingClientRect().top-top-10;
   }
  }catch(error){
   if(!request.active()||pendingRefresh||!historyPanel.hidden||selected)return;
   if(quiet&&data){caption.textContent=t('Son kontrol tamamlanamadı.')+' '+error.message;return;}
   data=null;
   summaryMarkup=matrixMarkup=null;
   summary.replaceChildren();
   renderedPager='';pages.replaceChildren();
   caption.textContent=provider;
   table.innerHTML=contentError(error.message);
   model.provider='';
   model.target='';
   syncScope();
   model.page=0;
  }finally{
   if(request.finish()){
    updateExport();
    changes.disabled=!data;
    table.inert=false;
    table.removeAttribute('aria-busy');
    // A write during this read invalidates its response, not the user's requested page.
    if(pendingRefresh&&!document.hidden)void load(filters,move,quiet);
   }
  }
 }
 function back(){
  if(notice){dialog.close();return;}
  if(!historyPanel.hidden){switchView(false);return;}
  if(!selected){dialog.close();return;}
  detailRead.cancel();
  selected=null;
  changes.disabled=!data;
  title.textContent=t('Pazaryeri Analizi');
  detail.hidden=true;
  detail.replaceChildren();
  list.hidden=false;
  dialog.scrollTop=previousScroll;
  trigger?.focus({preventScroll:true});
  if(dirty){dirty=false;void load({},false,true);}
 }
 dialog.querySelector('.close').onclick=back;
 dialog.addEventListener('cancel',event=>{event.preventDefault();back();});
 const heartbeat=setInterval(()=>{if(alive())void refresh();else clearInterval(heartbeat);},45000);
 const resume=()=>{if(!document.hidden)void refresh();};
 const stopWatching=watchStockChanges(company,()=>{
  if(!alive())return;
  pendingRefresh=true;
  if(selected){
   dirty=true;
   detailRead.cancel();
   for(const button of detail.querySelectorAll('[data-create-market]'))button.disabled=true;
  }
  void refresh();
 });
 document.addEventListener('visibilitychange',resume);
 dialog.addEventListener('close',()=>{
  cancelExport();
  clearInterval(heartbeat);
  stopWatching();
  document.removeEventListener('visibilitychange',resume);
  history.close();detailRead.cancel();read.cancel();dialog.remove();
 },{once:true});
 form.onsubmit=event=>{event.preventDefault();void load(applySearch(),true);};
 form.elements.query.addEventListener('input',()=>{cancelExport();updateExport();});
 pages.onchange=event=>{
  if(event.target.matches('select[data-table-size]'))void load({page:0,pageSize:Number(event.target.value)},true);
 };
 form.elements.filter.onchange=()=>void load(applySearch());
 origin.onchange=()=>void load({...applySearch(),provider:origin.value,presence:'all'});
 destination.onchange=()=>void load({...applySearch(),target:destination.value});
 list.onclick=event=>{
  if(!alive()||list.hidden)return;
  const button=event.target.closest('button');
  if(button?.hasAttribute('data-scope')){
   if(button.getAttribute('aria-pressed')==='true'&&data)return;
   form.elements.filter.value='all';
   void load({...applySearch(),target:'',presence:button.dataset.scope==='offers'?'all':''});
   return;
  }
  if(button?.hasAttribute('data-result')){
   void load({...applySearch(),presence:button.dataset.result});
   return;
  }
  if(button?.hasAttribute('data-comparison-refresh')){
   const search=applySearch();
   void load(search.query===model.query&&search.filter===model.filter?{}:search);
   return;
  }
  if(button?.hasAttribute('data-channel')){
   void load({...applySearch(),provider:button.dataset.channel,presence:model.presence?'all':''},dialog.clientHeight<480);
   return;
  }
  if(button?.hasAttribute('data-comparison-page')){void load({page:Number(button.dataset.comparisonPage)},true);return;}
  const row=event.target.closest('[data-comparison-row]');
  if(!row||model.loading||!data||(!button&&window.getSelection()?.toString()))return;
  const item=data.items.find(entry=>entry.key===row.dataset.comparisonRow);
  if(!item)return;
  previousScroll=dialog.scrollTop;
  trigger=row.querySelector('button');
  showDetail(item);
 };
 detail.onclick=event=>{
  const create=event.target.closest('[data-create-market]');
  if(!create||create.disabled||!selected||!onCreate||child||!alive())return;
  const sourceName=detail.querySelector('[data-comparison-source]')?.value;
  const source=data.providers.find(p=>p.name===sourceName),target=data.providers.find(p=>p.name===create.dataset.createMarket);
  if(!source?.code||!target?.code||!target.ready||!target.complete||target.name==='Shopify'||
     !listingSources(data,selected).includes(sourceName)||selected.markets[target.name]?.status!=='not_found')return;
  detailRead.cancel();
  child=true;
  onCreate(selected,{source:source.code,target:target.code},changed=>{
   child=false;
   if(!alive())return;
   if(changed){
    dirty=true;
    create.disabled=true;
    create.dataset.awaitingConfirmation='';
    create.textContent=t('Yeniden kontrol gerekli');
   }
   void refresh();
  });
 };
 if(notice){
  title.textContent=t('Ürün değişiklik geçmişi');
  dialog.querySelector('.comparison-switch').hidden=true;
  for(const el of list.children)el.hidden=el!==table;
  table.innerHTML=loadingState('Değişiklikler yükleniyor…');
 }
 showDesktopDialog(dialog);
 if(notice)void openNotice();
 else void load(compareListings?{presence:'all'}:{});
 return dialog;
}

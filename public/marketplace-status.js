import {api} from './api.js';
import {contentError,loadingState} from './content-state.js';
import {showDesktopDialog} from './desktop-dialog.js';
import {html,t} from './i18n.js';
import {latestPageRead} from './latest-page-read.js';
import {marketplaceSummary,marketplaceMatrix,marketplacePages,marketplaceDetail,listingSources} from './marketplace-status-view.js';

export function openMarketplaceStatus({endpoint,current,onCreate}){
 const dialog=document.createElement('dialog');
 dialog.className='inventory-dialog stock-comparison-dialog';
 dialog.setAttribute('aria-labelledby','comparison-title');
 dialog.innerHTML=html`<div class="dialog-head"><h2 id="comparison-title">Pazaryeri Durumları</h2>
  <button type="button" class="btn close" aria-label="Geri">Geri</button></div>
  <div class="dialog-body">
   <div data-comparison-list>
    <div class="comparison-channels" role="group" aria-label="Kaynak pazaryeri"></div>
    <form class="comparison-filters" role="search">
     <label>Ürün ara<input type="search" name="query" maxlength="120" placeholder="Ürün adı, stok kodu veya barkod" autocomplete="off"></label>
     <label>Görünüm<select name="filter"><option value="all">Tüm ürünler</option>
      <option value="active">Stoklu ve satışa açık</option><option value="closed">Kapalı veya stoksuz</option></select></label>
     <button type="submit" class="btn">Ara</button>
     <button type="button" class="btn secondary" data-comparison-refresh>Yenile</button>
    </form>
    <div class="comparison-caption" role="status" aria-live="polite"></div>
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
 const model={provider:'',query:'',filter:'all',page:0},read=latestPageRead(model,alive);
 let data,selected,previousScroll=0,trigger,child=false,dirty=false;
 const applySearch=()=>({query:form.elements.query.value.trim(),filter:form.elements.filter.value,page:0});
 function showDetail(item){
  selected=item;
  title.textContent=t('Ürün Pazaryeri Durumları');
  detail.innerHTML=marketplaceDetail(data,item,Boolean(onCreate));
  list.hidden=true;
  detail.hidden=false;
  dialog.scrollTop=0;
  dialog.querySelector('.close').focus({preventScroll:true});
 }
 async function load(filters={},move=false){
  if(!alive()||child)return;
  Object.assign(model,filters);
  const {provider,page,query,filter}=model;
  const request=read.begin();
  const left=table.querySelector('.comparison-scroll')?.scrollLeft||0;
  table.setAttribute('aria-busy','true');
  table.inert=true;
  caption.textContent=t('Ürünler yükleniyor…');
  try{
   const result=await api(endpoint('/marketplace-status?'+new URLSearchParams({provider,page,query,filter})),'GET',undefined,{signal:request.signal});
   if(!request.active())return;
   if(!Array.isArray(result?.providers)||!Array.isArray(result.items))throw new Error(t('Pazaryeri verileri okunamadı.'));
   data=result;
   model.page=data.page;
   model.provider=data.provider;
   const focused=document.activeElement?.dataset.channel;
   summary.innerHTML=marketplaceSummary(data);
   if(focused!==undefined)[...summary.children].find(el=>el.dataset.channel===focused)?.focus({preventScroll:true});
   caption.textContent=(data.provider||t('Tüm pazaryerleri'))+' · '+data.total.toLocaleString('tr-TR')+' '+t('ürün');
   table.innerHTML=marketplaceMatrix(data);
   pages.innerHTML=marketplacePages(data);
   const scroll=table.querySelector('.comparison-scroll');
   if(scroll&&!Object.hasOwn(filters,'provider'))scroll.scrollLeft=left;
   if(move){
    const anchor=Object.hasOwn(filters,'provider')&&dialog.clientHeight>310?form:caption;
    dialog.scrollTop+=anchor.getBoundingClientRect().top-dialog.getBoundingClientRect().top-10;
   }
  }catch(error){
   if(!request.active())return;
   data=null;
   summary.replaceChildren();
   pages.replaceChildren();
   caption.textContent=provider;
   table.innerHTML=contentError(error.message);
   model.provider='';
   model.page=0;
  }finally{
   if(request.finish()){
    table.inert=false;
    table.removeAttribute('aria-busy');
   }
  }
 }
 function back(){
  if(!selected){dialog.close();return;}
  selected=null;
  title.textContent=t('Pazaryeri Durumları');
  detail.hidden=true;
  detail.replaceChildren();
  list.hidden=false;
  dialog.scrollTop=previousScroll;
  trigger?.focus({preventScroll:true});
  if(dirty){dirty=false;void load();}
 }
 dialog.querySelector('.close').onclick=back;
 dialog.addEventListener('cancel',event=>{event.preventDefault();back();});
 dialog.addEventListener('close',()=>{read.cancel();dialog.remove();},{once:true});
 form.onsubmit=event=>{event.preventDefault();void load(applySearch(),true);};
 form.elements.filter.onchange=()=>void load(applySearch());
 list.onclick=event=>{
  if(!alive()||list.hidden)return;
  const button=event.target.closest('button');
  if(button?.hasAttribute('data-comparison-refresh')){
   const search=applySearch();
   void load(search.query===model.query&&search.filter===model.filter?{}:search);
   return;
  }
  if(button?.hasAttribute('data-channel')){void load({...applySearch(),provider:button.dataset.channel},dialog.clientHeight<480);return;}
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
  if(!create||!selected||!onCreate||child||!alive())return;
  const sourceName=detail.querySelector('[data-comparison-source]')?.value;
  const source=data.providers.find(p=>p.name===sourceName),target=data.providers.find(p=>p.name===create.dataset.createMarket);
  if(!source?.code||!target?.code||!target.ready||!target.complete||target.name==='Shopify'||
     !listingSources(data,selected).includes(sourceName)||selected.markets[target.name]?.status!=='not_found')return;
  child=true;
  onCreate(selected,{source:source.code,target:target.code},changed=>{
   child=false;
   if(!alive())return;
   if(changed){
    dirty=true;
    create.disabled=true;
    create.textContent=t('Yeniden kontrol gerekli');
   }
  });
 };
 showDesktopDialog(dialog);
 void load();
 return dialog;
}

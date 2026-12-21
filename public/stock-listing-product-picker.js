import {tableSizeControl} from './table-size.js';
import {api} from './api.js';
import {contentError,loadingState} from './content-state.js';
import {latestPageRead} from './latest-page-read.js';
import {paginationButtons} from './pagination-controls.js';
import {esc,openDialog} from './ui.js';
import {watchStockChanges} from './workspace-page-cache.js';

export function openStockListingProductPicker({endpoint,company,current,onSelect,title='Yeni Pazaryeri İlanı',resume=null}){
 const dialog=openDialog(title,`<div class="stock-listing-product-picker">
  <form role="search"><label>Stok kartı ara<input type="search" name="query" maxlength="120" placeholder="Ürün adı, stok kodu veya barkod" autocomplete="off"></label>
   <button type="submit" class="btn">Ara</button></form>
  <div data-product-pick-results aria-busy="true"></div>
  <nav aria-label="Stok kartı sayfaları" data-product-pick-pages></nav>
 </div>`,{className:'inventory-dialog stock-listing-picker-dialog'});
 const picker=dialog.querySelector('.stock-listing-product-picker'),form=picker.querySelector('form');
 const results=picker.querySelector('[data-product-pick-results]'),pages=picker.querySelector('[data-product-pick-pages]'),model={};
 const alive=()=>current()&&dialog.open&&picker.isConnected;
 const read=latestPageRead(model,alive);
 let items=[],pageSize=resume?.pageSize??10,query=resume?.query??'',page=resume?.page??0,refreshOnShow=false,rendered,pagination;
 form.elements.query.value=resume?.draft??query;
 pages.onchange=event=>{pageSize=Number(event.target.value);page=0;void load();};
 async function load(quiet=false){
  if(!alive())return;
  refreshOnShow=false;
  const request=read.begin();
  results.setAttribute('aria-busy','true');
  if(!quiet){
   rendered=null;results.scrollTop=0;pages.inert=true;
   results.innerHTML=loadingState('Stok kartları aranıyor…',{compact:true});
  }
  try{
   const params=new URLSearchParams({query,page,pageSize,filter:'all'});
   const result=await api(endpoint('?'+params),'GET',undefined,{signal:request.signal});
   if(!request.active())return;
   const focused=quiet&&results.contains(document.activeElement)?items[Number(document.activeElement.dataset.productPick)]?.key:null;
   const scroll=results.scrollTop;
   items=result.items.filter(item=>!item.removed&&!item.pending);
   const count=Math.ceil(result.total/pageSize);
   page=result.page??page;
   const rows=items.length?`<ul>${items.map((item,index)=>`<li><button type="button" class="btn" data-product-pick="${index}">
    <strong>${esc(item.title)}</strong><small>${esc([item.sku,item.barcode].filter(Boolean).join(' · '))}</small>
   </button></li>`).join('')}</ul>`:'<p class="form-help">Eşleşen stok kartı bulunamadı.</p>';
   const controls=result.total>10?tableSizeControl(pageSize,10)+paginationButtons({page,count,attribute:'data-product-pick-page'}):'';
   if(rows!==rendered)results.innerHTML=rendered=rows;
   if(controls!==pagination)pages.innerHTML=pagination=controls;
   if(resume||quiet){
    results.scrollTop=resume?.scroll??scroll;
    const index=items.findIndex(item=>item.key===(resume?.key??focused));
    results.querySelector('[data-product-pick="'+index+'"]')?.focus({preventScroll:true});
    resume=null;
   }
  }catch(error){if(request.active()){rendered=pagination=null;results.innerHTML=contentError(error.message);pages.replaceChildren();}}
  finally{if(request.finish()){results.setAttribute('aria-busy','false');pages.inert=false;}}
 }
 let searchDelay;
 const search=()=>{
  clearTimeout(searchDelay);
  if(!alive())return;
  resume=null;query=form.elements.query.value.trim();page=0;void load();
 };
 form.elements.query.oninput=()=>{
  clearTimeout(searchDelay);
  searchDelay=setTimeout(search,250);
 };
 form.onsubmit=event=>{event.preventDefault();search();};
 picker.onclick=event=>{
  const button=event.target.closest('button');
  if(!button||!alive()||model.loading)return;
  if(button.hasAttribute('data-product-pick-page')){page=Number(button.dataset.productPickPage);void load();return;}
  const item=items[Number(button.dataset.productPick)];
  if(!item)return;
  const position={pageSize,query,draft:form.elements.query.value,page,scroll:results.scrollTop,key:item.key};
  const restore=()=>openStockListingProductPicker({endpoint,company,current,onSelect,title,resume:position});
  dialog.addEventListener('close',()=>{if(current())onSelect(item,restore);},{once:true});
  dialog.close();
 };
 const stopWatching=watchStockChanges(company,()=>{
  if(!alive())return;
  if(document.hidden){read.cancel();refreshOnShow=true;return;}
  void load(true);
 });
 const onVisibility=()=>{if(refreshOnShow&&!document.hidden)void load(true);};
 document.addEventListener('visibilitychange',onVisibility);
 dialog.addEventListener('close',()=>{
  clearTimeout(searchDelay);read.cancel();stopWatching();document.removeEventListener('visibilitychange',onVisibility);
 },{once:true});
 form.elements.query.focus();void load();
}

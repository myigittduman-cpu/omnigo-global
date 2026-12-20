import {api} from './api.js';
import {contentError,loadingState} from './content-state.js';
import {latestPageRead} from './latest-page-read.js';
import {paginationButtons} from './pagination-controls.js';
import {esc,openDialog} from './ui.js';

export function openStockListingProductPicker({endpoint,current,onSelect,title='Yeni Pazaryeri İlanı',resume=null}){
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
 let items=[],query=resume?.query??'',page=resume?.page??0;
 form.elements.query.value=query;
 async function load(){
  const request=read.begin();
  results.setAttribute('aria-busy','true');results.scrollTop=0;pages.inert=true;
  results.innerHTML=loadingState('Stok kartları aranıyor…',{compact:true});
  try{
   const params=new URLSearchParams({query,page,pageSize:10,filter:'all'});
   const result=await api(endpoint('?'+params),'GET',undefined,{signal:request.signal});
   if(!request.active())return;
   items=result.items.filter(item=>!item.removed&&!item.pending);
   const count=Math.ceil(result.total/10);
   page=result.page??page;
   results.innerHTML=items.length?`<ul>${items.map((item,index)=>`<li><button type="button" class="btn" data-product-pick="${index}">
    <strong>${esc(item.title)}</strong><small>${esc([item.sku,item.barcode].filter(Boolean).join(' · '))}</small>
   </button></li>`).join('')}</ul>`:'<p class="form-help">Eşleşen stok kartı bulunamadı.</p>';
   pages.innerHTML=count>1?paginationButtons({page,count,attribute:'data-product-pick-page'}):'';
   if(resume){
    results.scrollTop=resume.scroll;
    const index=items.findIndex(item=>item.key===resume.key);
    results.querySelector('[data-product-pick="'+index+'"]')?.focus({preventScroll:true});
    resume=null;
   }
  }catch(error){if(request.active()){results.innerHTML=contentError(error.message);pages.replaceChildren();}}
  finally{if(request.finish()){results.setAttribute('aria-busy','false');pages.inert=false;}}
 }
 form.onsubmit=event=>{event.preventDefault();query=form.elements.query.value.trim();page=0;void load();};
 picker.onclick=event=>{
  const button=event.target.closest('button');
  if(!button||!alive()||model.loading)return;
  if(button.hasAttribute('data-product-pick-page')){page=Number(button.dataset.productPickPage);void load();return;}
  const item=items[Number(button.dataset.productPick)];
  if(!item)return;
  const position={query,page,scroll:results.scrollTop,key:item.key};
  const restore=()=>openStockListingProductPicker({endpoint,current,onSelect,title,resume:position});
  dialog.addEventListener('close',()=>{if(current())onSelect(item,restore);},{once:true});
  dialog.close();
 };
 dialog.addEventListener('close',read.cancel,{once:true});
 form.elements.query.focus();void load();
}

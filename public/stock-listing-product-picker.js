import {api} from './api.js';
import {contentError,loadingState} from './content-state.js';
import {latestPageRead} from './latest-page-read.js';
import {paginationButtons} from './pagination-controls.js';
import {esc,openDialog} from './ui.js';

export function openStockListingProductPicker({endpoint,current,onSelect}){
 const dialog=openDialog('Yeni Pazaryeri İlanı',`<div class="stock-listing-product-picker">
  <form role="search"><label>Stok kartı ara<input type="search" name="query" maxlength="120" placeholder="Ürün adı, stok kodu veya barkod" autocomplete="off"></label>
   <button type="submit" class="btn">Ara</button></form>
  <div data-product-pick-results></div>
 </div>`,{className:'inventory-dialog stock-listing-picker-dialog'});
 const picker=dialog.querySelector('.stock-listing-product-picker'),form=picker.querySelector('form');
 const results=picker.querySelector('[data-product-pick-results]'),model={};
 const alive=()=>current()&&dialog.open&&picker.isConnected;
 const read=latestPageRead(model,alive);
 let items=[],query='',page=0;
 async function load(){
  const request=read.begin();
  results.innerHTML=loadingState('Stok kartları aranıyor…',{compact:true});
  try{
   const params=new URLSearchParams({query,page,pageSize:10,filter:'all'});
   const result=await api(endpoint('?'+params),'GET',undefined,{signal:request.signal});
   if(!request.active())return;
   items=result.items.filter(item=>!item.removed&&!item.pending);
   const count=Math.ceil(result.total/10);
   results.innerHTML=(items.length?`<ul>${items.map((item,index)=>`<li><button type="button" class="btn" data-product-pick="${index}">
    <strong>${esc(item.title)}</strong><small>${esc([item.sku,item.barcode].filter(Boolean).join(' · '))}</small>
   </button></li>`).join('')}</ul>`:'<p class="form-help">Eşleşen stok kartı bulunamadı.</p>')+
    (count>1?`<nav aria-label="Stok kartı sayfaları">${paginationButtons({page,count,attribute:'data-product-pick-page'})}</nav>`:'');
  }catch(error){if(request.active())results.innerHTML=contentError(error.message);}
  finally{request.finish();}
 }
 form.onsubmit=event=>{event.preventDefault();query=form.elements.query.value.trim();page=0;void load();};
 results.onclick=event=>{
  const button=event.target.closest('button');
  if(!button||!alive()||model.loading)return;
  if(button.hasAttribute('data-product-pick-page')){page=Number(button.dataset.productPickPage);void load();return;}
  const item=items[Number(button.dataset.productPick)];
  if(!item)return;
  dialog.addEventListener('close',()=>{if(current())onSelect(item);},{once:true});
  dialog.close();
 };
 dialog.addEventListener('close',read.cancel,{once:true});
 form.elements.query.focus();void load();
}

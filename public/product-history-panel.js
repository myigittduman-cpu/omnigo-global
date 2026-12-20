import {api} from './api.js';
import {loadingState,contentError} from './content-state.js';
import {inventoryHistoryView} from './inventory-history-view.js';
import {scrollTableStart} from './table-page-scroll.js';

export function mountProductHistory(panel,{company,key,current}){
 panel.innerHTML=`<p class="form-help">Stok hareketleri ve kayıtlı stok gönderimleri. Tarihler Türkiye saatine göredir.</p><form class="inventory-history-filters"><label>Başlangıç tarihi<input type="date" name="from"></label><label>Bitiş tarihi<input type="date" name="to"></label><button type="submit" class="btn">Uygula</button><button type="button" class="btn" data-history-clear>Tüm tarihler</button></form><div data-product-history>${loadingState('Hareketler yükleniyor…')}</div>`;
 const form=panel.querySelector('form'),target=panel.querySelector('[data-product-history]');
 let page=0,controller=null,from='',to='';
 async function load(quiet=false,scrollToTable=false){
  if(!current())return;
  controller?.abort();controller=new AbortController();const own=controller;
  target.setAttribute('aria-busy','true');
  try{
   const params=new URLSearchParams({company,productKey:key,from,to,page});
   const data=await api('/inventory/history?'+params,'GET',undefined,{signal:own.signal});
   if(!current()||own.signal.aborted)return;
   const previous=target.querySelector('.inventory-history-table-wrap');
   const left=previous?.scrollLeft||0,top=previous?.scrollTop||0;
   page=data.page??page;
   target.innerHTML=inventoryHistoryView({...data,marketplaceManagement:false},{product:true,page});
   const scroll=target.querySelector('table')?.parentElement;
   if(quiet&&scroll){scroll.scrollLeft=left;scroll.scrollTop=top;}
   if(scrollToTable)scrollTableStart(target,'.inventory-history-table-wrap');
  }catch(error){if(current()&&!own.signal.aborted&&(!quiet||[401,403,404].includes(error.status)))target.innerHTML=contentError(error.message);}
  finally{if(controller===own)target.removeAttribute('aria-busy');}
 }
 const reset=()=>{page=0;from=form.elements.from.value;to=form.elements.to.value;void load();};
 form.onsubmit=event=>{event.preventDefault();reset();};
 form.querySelector('[data-history-clear]').onclick=()=>{form.reset();reset();};
 target.onclick=event=>{
  const button=event.target.closest('button[data-history-page]');
  if(!button||button.disabled)return;
  page=Number(button.dataset.historyPage);
  void load(false,true);
 };
 void load();return {dispose:()=>controller?.abort(),refresh:()=>load(true)};
}

import {api} from './api.js';
import {loadingState,contentError} from './content-state.js';
import {inventoryHistoryView} from './inventory-history-view.js';

export function mountProductHistory(panel,{company,key,current}){
 panel.innerHTML=`<p class="form-help">Stok hareketleri ve kayıtlı stok gönderimleri. Tarihler Türkiye saatine göredir.</p><form class="inventory-history-filters"><label>Başlangıç tarihi<input type="date" name="from"></label><label>Bitiş tarihi<input type="date" name="to"></label><button type="submit" class="btn">Uygula</button><button type="button" class="btn" data-history-clear>Tüm tarihler</button></form><div data-product-history>${loadingState('Hareketler yükleniyor…')}</div>`;
 const form=panel.querySelector('form'),target=panel.querySelector('[data-product-history]');
 let page=0,cursors=[''],next=null,controller=null;
 async function load(){
  if(!current())return;
  controller?.abort();controller=new AbortController();const own=controller;
  target.setAttribute('aria-busy','true');
  try{
   const params=new URLSearchParams({company,productKey:key,from:form.elements.from.value,to:form.elements.to.value,before:cursors[page]});
   const data=await api('/inventory/history?'+params,'GET',undefined,{signal:own.signal});
   if(!current()||own.signal.aborted)return;
   next=data.nextCursor;target.innerHTML=inventoryHistoryView({...data,marketplaceManagement:false},{product:true,page});
  }catch(error){if(current()&&!own.signal.aborted)target.innerHTML=contentError(error.message);}
  finally{if(controller===own)target.removeAttribute('aria-busy');}
 }
 const reset=()=>{page=0;cursors=[''];void load();};
 form.onsubmit=event=>{event.preventDefault();reset();};
 form.querySelector('[data-history-clear]').onclick=()=>{form.reset();reset();};
 target.onclick=event=>{const button=event.target.closest('button');if(!button||button.disabled)return;if(button.hasAttribute('data-history-next')&&next){cursors[++page]=next;void load();}if(button.hasAttribute('data-history-prev')&&page>0){page--;void load();}};
 void load();return {dispose:()=>controller?.abort(),refresh:load};
}

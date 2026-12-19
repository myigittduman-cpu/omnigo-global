import {api} from './api.js';
import {esc,openDialog,platform} from './ui.js';
import {confirmAction} from './action-confirmation.js';
import {loadingState,contentError} from './content-state.js';

const label=state=>state===true?'Satışa açık':state===false?'Satışa kapalı':'Durum doğrulanıyor';

export function openListingSale(item,{endpoint,current,refresh}){
 const dialog=openDialog('Pazaryerinde Ürün Aç/Kapat','<div class="listing-sale-view"><div class="listing-sale-product"><strong>'+
  esc(item.title)+'</strong><small>'+esc(item.sku)+'</small></div><p data-listing-sale-notice role="status"></p>'+
  '<div data-listing-sale-results>'+loadingState('Pazaryeri ilanları yükleniyor…')+'</div></div>',
  {className:'inventory-dialog listing-sale-dialog'});
 const view=dialog.querySelector('.listing-sale-view'),list=view.querySelector('[data-listing-sale-results]');
 const notice=view.querySelector('[data-listing-sale-notice]');
 const alive=()=>current()&&view.isConnected&&dialog.open;
 const controller=new AbortController();
 let offers=[],requestId,timer,busy=false,confirmed=null,readSerial=0;
 const payload=()=>new URLSearchParams({card:item.cardKey??item.key,...(requestId?{requestId}:{})});
 async function load(){
  const serial=++readSerial;
  try{
   const result=await api(endpoint('/listing-sale?'+payload()),'GET',undefined,{signal:controller.signal});
   if(!alive()||serial!==readSerial)return;
   if(result.status){
    if(result.status.state==='succeeded')confirmed=result.status;
    notice.textContent=result.status.message||'İşlem sırada. Pazaryeri yanıtı burada görünecek.';
    if(!result.status.done)timer=setTimeout(load,3500);
    else if(result.status.state==='succeeded')void refresh({quiet:true});
   }else if(result.pending)timer=setTimeout(load,3500);
   offers=result.offers.map(offer=>offer.key===confirmed?.listingKey?{...offer,active:confirmed.active}:offer);
   const oldAction=document.activeElement?.closest('[data-sale-offer]')?.dataset.saleOffer;
   list.innerHTML=offers.length?'<ul class="listing-sale-offers">'+offers.map((offer,index)=>
    '<li><span class="listing-sale-brand">'+platform(offer.provider)+'<span><strong>'+esc(offer.provider)+'</strong><small>'+esc(offer.sku)+'</small></span></span>'+
    '<span class="listing-sale-state" data-active="'+esc(offer.active)+'">'+label(offer.active)+(offer.reason?'<small>'+esc(offer.reason)+'</small>':'')+'</span>'+
    (offer.writable?'<span class="listing-sale-actions">'+[true,false].map(active=>'<button type="button" class="btn" data-sale-value="'+active+
     '" data-sale-offer="'+index+'" '+(offer.active===active?'disabled':'')+'>'+(active?'Satışa aç':'Satışa kapat')+'</button>').join('')+'</span>':'')+'</li>').join('')+
    '</ul>':'<p class="form-help">Bu stok kartında kayıtlı pazaryeri ilanı bulunmuyor.</p>';
   if(oldAction)list.querySelector('[data-sale-offer="'+oldAction+'"]:not(:disabled)')?.focus({preventScroll:true});
  }catch(error){if(alive()&&!controller.signal.aborted&&serial===readSerial)notice.textContent=error.message;}
 }
 list.onclick=async event=>{
  const target=event.target.closest('[data-sale-offer]');
  if(!target||busy||!alive()||target.disabled)return;
  const offer=offers[Number(target.dataset.saleOffer)],active=target.dataset.saleValue==='true';
  if(!offer?.writable)return;
  busy=true;
  try{
   const action=active?'satışa açılsın mı?':'satışa kapatılsın mı?';
   if(!await confirmAction(item.title+' · '+offer.provider+' · '+offer.sku+' '+action,{approveLabel:active?'Satışa aç':'Satışa kapat'})||!alive())return;
   clearTimeout(timer);
   const id=crypto.randomUUID();
   requestId=undefined;
   const result=await api(endpoint('/listing-sale?'+payload()),'POST',{requestId:id,listingKey:offer.key,active,confirmed:true});
   if(!alive())return;
   requestId=result.requestId;
   notice.textContent='İşlem sıraya alındı.';
   await load();
  }catch(error){if(alive())notice.textContent=error.message;}
  finally{busy=false;}
 };
 dialog.addEventListener('close',()=>{clearTimeout(timer);controller.abort();},{once:true});
 void load();
}

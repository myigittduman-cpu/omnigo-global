import {api} from './api.js';
import {esc,openDialog,toast} from './ui.js';
import {commerceHealthDetails,commerceProviderName} from './commerce-health-card.js';
import {marketplaceLogo} from './marketplace-branding.js';
import {openDirectConnectionControl} from './direct-connection-control.js';
const providers={'Koçtaş':'koctas','Pazarama':'pazarama','n11':'n11','Hepsiburada':'hepsiburada','PTT AVM':'pttavm','idefix':'idefix','Trendyol':'trendyol'};
export function healthActionProvider(item){
 return item.active?(item.direct&&/^[a-z0-9_-]+$/.test(item.provider??'')?item.provider:providers[item.channel]||null):null;
}
export function healthActionButtons(item){const provider=healthActionProvider(item);return `<div class="health-card-actions"><button type="button" class="btn" data-health-refresh>Durumu yenile</button>${provider?`<button type="button" class="btn" data-health-manual="${provider}"${item.direct?` data-health-direct-name="${esc(item.channel)}"`:''}>Manuel kontrol</button>`:''}</div>`;}
function connectionControlSummary(name,data,card){
 const sync=data.sync||{},failure=data.job?.error||sync.failure?.message||'';
 const logo=marketplaceLogo(name);
 const status=card?.status??(failure?'error':'inactive');
 const label=card?.label??(failure?'Kontrol gerekli':data.configured?'Aktarım durumu bekleniyor':'Bağlantı bekliyor');
 const message=card?card.message:failure;
 return `<div class="connection-control-heading">
   ${logo?`<div class="connection-control-logo" aria-hidden="true">${logo}</div>`:''}
   <div><h3>Okuma kontrolü</h3><span class="health-badge ${esc(status)}">${esc(label)}</span></div>
  </div>
  ${message?`<p class="connection-control-message${status==='error'?' form-error':''}"${status==='error'?' role="alert"':''}>${esc(message)}</p>`:''}`;
}
export function connectionControlContent(name,data,card){
 const stamp=value=>value?new Date(value).toLocaleString('tr-TR',{timeZone:'Europe/Istanbul'}):'Henüz doğrulanmadı';
 const sync=data.sync||{};
 const checks=[
  ['Son başarılı aktarım',stamp(sync.lastSuccessAt)],
  ['Son kontrol',stamp(sync.checkedAt)],
  ['Sonraki deneme',data.job?.next_run?stamp(data.job.next_run*1000):'Sırada kayıt yok']
 ];
 return `<div class="connection-control">
  <section class="connection-control-summary" aria-label="Bağlantı durumu" data-control-summary>${connectionControlSummary(name,data,card)}</section>
  <dl class="connection-control-timeline" aria-label="Aktarım zamanları">
   ${checks.map(([label,value])=>`<div><dt>${label}</dt><dd>${esc(value)}</dd></div>`).join('')}
  </dl>
  <div class="connection-control-footer">
   <p class="connection-control-help">Durumu yenile son kayıtları gösterir. Yeniden deneme, sipariş ve durum bilgilerini okumak için yeni bir kontrol sıraya alır. Entegra bağlantısını, API anahtarlarını, stok ve fiyatları değiştirmez.</p>
   <p class="connection-control-feedback" role="status" data-control-status></p>
   <div class="connection-control-actions">
    <button type="button" class="btn" data-control-refresh>Durumu yenile</button>
    <button type="button" class="btn primary" data-control-retry ${data.configured?'':'disabled'}>Okuma aktarımını yeniden dene</button>
   </div>
  </div>
 </div>`;
}
export function bindHealthActions(root,state,{current,refresh,refreshCommerce}){
 let opening=false;
 root.addEventListener('click',async event=>{
  if(event.target.closest('[data-fiesta-history]')){
   if(opening||!current()||state.user.role!=='admin'||Number(state.company)!==4)return;
   opening=true;
   try{
    const {openFiestaHistory}=await import('./fiesta-parasut-history.js');
    if(current()&&Number(state.company)===4)await openFiestaHistory(state,current);
   }catch{if(current())toast('Paraşüt geçmişi açılamadı.');}
   finally{opening=false;}
   return;
  }
  const button=event.target.closest('[data-health-refresh],[data-health-manual],[data-commerce-health-refresh],[data-commerce-health-manual]');if(!button||opening||!current()||state.user.role!=='admin')return;
  if(button.hasAttribute('data-health-refresh')){button.disabled=true;try{await refresh(true);}catch(e){if(current())toast(e.message);}finally{if(button.isConnected)button.disabled=false;}return;}
  if(button.matches('[data-commerce-health-refresh],[data-commerce-health-manual]')){
   if(!refreshCommerce)return;
   const manual=button.dataset.commerceHealthManual,provider=manual||button.dataset.commerceHealthRefresh;
   const name=commerceProviderName(provider);if(!name)return;
   opening=true;button.disabled=true;
   try{
    const report=await refreshCommerce();
    if(current()&&report&&manual){
     const setup=provider==='parasut'?'<p><a class="btn" href="/parasut-connect.html?company='+Number(state.company)+'">Paraşüt bağlantısını dene</a></p>':'';
     openDialog(name+' · Manuel kontrol',commerceHealthDetails(report,provider)+setup);
    }
   }catch(error){if(current())toast(error.message);}
   finally{opening=false;if(button.isConnected)button.disabled=false;}
   return;
  }
  const provider=button.dataset.healthManual,company=Number(state.company);
  const directName=button.dataset.healthDirectName;
  if(directName&&/^[a-z0-9_-]+$/.test(provider??'')){
   openDirectConnectionControl({provider,name:directName,company,current:()=>current()&&Number(state.company)===company,refresh});
   return;
  }
  const name=Object.keys(providers).find(k=>providers[k]===provider);
  if(!name)return;
  const url='/integrations/'+provider+'?company='+company;
  opening=true;button.disabled=true;
  let data;try{data=await api(url);}catch(e){if(current())toast(e.message);return;}finally{opening=false;if(button.isConnected)button.disabled=false;}
  if(!current()||Number(state.company)!==company)return;
  const cardStatus=()=>{
   const badge=root.querySelector(`[data-health-order-channel="${name}"]`);
   return badge?{status:badge.dataset.healthOrderStatus,label:badge.textContent,message:badge.closest('.health-card')?.querySelector('[data-health-order-message]')?.textContent??''}:null;
  };
  let card=cardStatus(),summary=connectionControlSummary(name,data,card);
  const dialog=openDialog(name+' · Manuel kontrol',connectionControlContent(name,data,card),{className:'connection-control-dialog'});const host=dialog.querySelector('.dialog-body');let busy=false;
  const active=()=>dialog.open&&host.isConnected&&current()&&Number(state.company)===company;
  const syncSummary=()=>{
   if(!active()){observer.disconnect();return;}
   card=cardStatus();
   const next=connectionControlSummary(name,data,card);
   if(next!==summary){summary=next;host.querySelector('[data-control-summary]').innerHTML=summary;}
  };
  const observer=new MutationObserver(syncSummary);
  observer.observe(root,{childList:true,subtree:true});
  dialog.addEventListener('close',()=>observer.disconnect(),{once:true});
  const load=async()=>{
   const next=await api(url);
   if(!active())return;
   data=next;card=cardStatus();summary=connectionControlSummary(name,data,card);
   host.innerHTML=connectionControlContent(name,data,card);
  };
  host.addEventListener('click',async event=>{
   const action=event.target.closest('[data-control-refresh],[data-control-retry]');if(!action||action.disabled||busy||!active())return;
   busy=true;const controls=[...host.querySelectorAll('button:not(:disabled)')];controls.forEach(button=>button.disabled=true);
   try{
    if(action.hasAttribute('data-control-retry')){await api(url,'POST',{action:'retry'});if(!current())return;if(!active()){toast('Okuma kontrolü sıraya alındı.');await refresh(true);return;}await load();if(active())host.querySelector('[data-control-status]').textContent='Okuma kontrolü sıraya alındı. Başarılı sonuç doğrulandığında kartın durumu güncellenir.';}
    else await load();
    if(active()){await refresh(true);syncSummary();}
   }catch(e){if(active()){const target=host.querySelector('[data-control-status]');if(target)target.textContent=e.message;}}
   finally{busy=false;if(active())controls.forEach(button=>{if(button.isConnected)button.disabled=false;});}
  });
 });
}

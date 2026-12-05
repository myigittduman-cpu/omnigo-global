import {api} from './api.js';
import {esc,openDialog,toast} from './ui.js';
import {commerceHealthDetails,commerceProviderName} from './commerce-health-card.js';
import {marketplaceLogo} from './marketplace-branding.js';
const providers={'Koçtaş':'koctas','Pazarama':'pazarama','n11':'n11','Hepsiburada':'hepsiburada','PTT AVM':'pttavm','idefix':'idefix','Trendyol':'trendyol'};
export function healthActionProvider(item){return item.active&&item.status!=='not_configured'?providers[item.channel]||null:null;}
export function healthActionButtons(item){const provider=healthActionProvider(item);return `<div class="health-card-actions"><button type="button" class="btn" data-health-refresh>Durumu yenile</button>${provider?`<button type="button" class="btn" data-health-manual="${provider}">Manuel kontrol</button>`:''}</div>`;}
export function connectionControlContent(name,data){
 const stamp=value=>value?new Date(value).toLocaleString('tr-TR',{timeZone:'Europe/Istanbul'}):'Henüz doğrulanmadı';
 const sync=data.sync||{},failure=data.job?.error||sync.failure?.message||'';
 const checks=[
  ['Son başarılı aktarım',stamp(sync.lastSuccessAt)],
  ['Son kontrol',stamp(sync.checkedAt)],
  ['Sonraki deneme',data.job?.next_run?stamp(data.job.next_run*1000):'Sırada kayıt yok']
 ];
 const logo=marketplaceLogo(name);
 const status=failure?'Kontrol gerekli':data.configured?'Hata kaydı yok':'Bağlantı bekliyor';
 return `<div class="connection-control">
  <section class="connection-control-summary" aria-label="Bağlantı durumu">
   <div class="connection-control-heading">
    ${logo?`<div class="connection-control-logo" aria-hidden="true">${logo}</div>`:''}
    <div><h3>Okuma kontrolü</h3><span class="health-badge ${failure?'error':'inactive'}">${status}</span></div>
   </div>
   <p class="connection-control-message${failure?' form-error':''}"${failure?' role="alert"':''}>${esc(failure||'Kayıtlı bir hata açıklaması bulunmuyor.')}</p>
  </section>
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
  const button=event.target.closest('[data-health-refresh],[data-health-manual],[data-commerce-health-refresh],[data-commerce-health-manual]');if(!button||opening||!current()||state.user.role!=='admin')return;
  if(button.hasAttribute('data-health-refresh')){button.disabled=true;try{await refresh(true);}catch(e){if(current())toast(e.message);}finally{if(button.isConnected)button.disabled=false;}return;}
  if(button.matches('[data-commerce-health-refresh],[data-commerce-health-manual]')){
   if(!refreshCommerce)return;
   const manual=button.dataset.commerceHealthManual,provider=manual||button.dataset.commerceHealthRefresh;
   const name=commerceProviderName(provider);if(!name)return;
   opening=true;button.disabled=true;
   try{
    const report=await refreshCommerce();
    if(current()&&report&&manual)openDialog(name+' · Manuel kontrol',commerceHealthDetails(report,provider));
   }catch(error){if(current())toast(error.message);}
   finally{opening=false;if(button.isConnected)button.disabled=false;}
   return;
  }
  const provider=button.dataset.healthManual;if(!Object.values(providers).includes(provider))return;
  const name=Object.keys(providers).find(k=>providers[k]===provider),company=Number(state.company),url='/integrations/'+provider+'?company='+company;
  opening=true;button.disabled=true;
  let data;try{data=await api(url);}catch(e){if(current())toast(e.message);return;}finally{opening=false;if(button.isConnected)button.disabled=false;}
  if(!current()||Number(state.company)!==company)return;
  const dialog=openDialog(name+' · Manuel kontrol',connectionControlContent(name,data),{className:'connection-control-dialog'});const host=dialog.querySelector('.dialog-body');let busy=false;
  const active=()=>dialog.open&&host.isConnected&&current()&&Number(state.company)===company;
  const load=async()=>{const data=await api(url);if(active())host.innerHTML=connectionControlContent(name,data);};
  host.addEventListener('click',async event=>{
   const action=event.target.closest('[data-control-refresh],[data-control-retry]');if(!action||action.disabled||busy||!active())return;busy=true;host.querySelectorAll('button').forEach(b=>b.disabled=true);
   try{
    if(action.hasAttribute('data-control-retry')){await api(url,'POST',{action:'retry'});if(!current())return;if(!active()){toast('Okuma kontrolü sıraya alındı.');await refresh(true);return;}await load();if(active())host.querySelector('[data-control-status]').textContent='Okuma kontrolü sıraya alındı. Başarılı sonuç doğrulandığında kartın durumu güncellenir.';}
    else await load();
    if(active())await refresh(true);
   }catch(e){if(active()){const target=host.querySelector('[data-control-status]');if(target)target.textContent=e.message;}}
   finally{busy=false;if(active()){const controls=host.querySelectorAll('button');controls.forEach(b=>{if(b===action)b.disabled=false;else if(b.hasAttribute('data-control-refresh'))b.disabled=false;});}}
  });
 });
}

import {api} from './api.js';
import {confirmAction} from './action-confirmation.js';
import {esc,openDialog,platform} from './ui.js';

const stamp=value=>value?new Date(value).toLocaleString('tr-TR',{timeZone:'Europe/Istanbul'}):'Henüz doğrulanmadı';
const states={idle:'Başlatılmadı',pending:'Sırada',running:'Aktarılıyor',failed:'Kontrol gerekli',blocked:'Kontrol gerekli'};
const scopes={orders:'Sipariş',stock:'Ürün ve stok',productQuestions:'Ürün soruları',orderQuestions:'Sipariş soruları',requests:'İptal ve iade talepleri',reconciliation:'Sipariş mutabakatı'};
function details(transfer){
 return Object.entries(transfer??{}).filter(([scope])=>Object.hasOwn(scopes,scope)).map(([scope,job])=>{
  const comparison=job.comparison;
  const comparisonStatus=comparison&&({healthy:comparison.matchedCount+' sipariş eşleşti',
   issue:comparison.total+' fark bulundu',empty:'Taranan dönemde sipariş yok'})[comparison.state];
  const status=job.error||(job.partial?'Aktarılıyor':comparisonStatus||(job.state==='pending'&&job.lastSuccessAt?'Son okuma tamamlandı':states[job.state]));
  return `<div><dt>${esc(scopes[scope])}</dt><dd>${esc(status)} · ${esc(stamp(job.lastSuccessAt))}</dd></div>`;
 }).join('');
}

export function openDirectConnectionControl({provider,name,company,current,refresh}){
 const path='/management/marketplaces/'+encodeURIComponent(provider)+'?company='+company;
 const dialog=openDialog(name+' · Manuel kontrol',`<div class="connection-control">
  <section class="connection-control-summary"><div class="connection-control-heading">${platform(name)}
  <div><h3>Okuma kontrolü</h3><p class="report-note" data-direct-note>Bağlantı durumu okunuyor…</p></div></div></section>
  <dl class="connection-control-timeline" aria-label="Aktarım durumları"></dl>
  <div class="connection-control-footer"><p role="status" data-direct-result></p><div class="connection-control-actions">
  <button type="button" class="btn" data-direct-refresh>Durumu yenile</button>
  <button type="button" class="btn primary" data-direct-run disabled>Okuma aktarımını başlat</button>
  </div></div></div>`,{className:'connection-control-dialog'});
 const host=dialog.querySelector('.dialog-body'),scope=new AbortController();
 const [check,start]=host.querySelectorAll('.connection-control-actions button');
 const note=host.querySelector('[data-direct-note]'),status=host.querySelector('[data-direct-result]');
 const active=()=>dialog.open&&host.isConnected&&current()&&!scope.signal.aborted;
 let connection,busy=false;
 dialog.addEventListener('close',()=>scope.abort(),{once:true});
 const run=async(action)=>{
  if(!active()||busy)return;
  busy=true;check.disabled=start.disabled=true;status.textContent='';
  try{
   if(action){
    if(!await confirmAction('Bu mağazanın okuma görevleri sıraya alınsın mı?',{scope:name})||!active())return;
    const result=await api(path,'POST',{action:'start',version:connection.version},{confirmed:true,signal:scope.signal});
    if(active())status.textContent=result.message;
   }
   const currentState=await api(path,'GET',undefined,{signal:scope.signal});
   if(!active())return;
   connection=currentState;
   note.textContent=currentState.setupNotice||(currentState.configured?'API bilgileri kayıtlı.':'API bilgileri bekleniyor.');
   host.querySelector('dl').innerHTML=details(currentState.transfer);
   if(action)await refresh(true);
  }catch(error){if(active())status.textContent=error.message;}
  finally{if(active()){busy=false;check.disabled=false;start.disabled=!connection?.configured||Boolean(connection.setupNotice);}}
 };
 check.onclick=()=>run(false);
 start.onclick=()=>run(true);
 void run(false);
}

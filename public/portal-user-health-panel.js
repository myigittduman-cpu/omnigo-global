import {api} from './api.js';
import {contentError} from './content-state.js';
import {paintContent} from './content-paint.js';
import {esc} from './ui.js';
import {currentLocale,t} from './i18n.js';

const services={
 workspace:'Portal bağlantısı',overview:'Genel bakış',orders:'Siparişler',inventory:'Stok Kartları',
 shipments:'Sevkiyatlar',deliveries:'Teslimatlar',returns:'İptal ve iade',questions:'Pazaryeri soruları',payments:'Hakedişler'
};
const dateText=value=>value?new Date(value*1000).toLocaleString(currentLocale(),{timeZone:'Europe/Istanbul'}):'—';
const reasons={0:'Ağ veya yanıt hatası',403:'Erişim reddedildi',429:'İstek sınırına ulaşıldı'};
const markers={healthy:['✓','is-healthy'],failed:['✕','needs-check'],pending:['—','health-neutral']};

export function portalUserHealthShell(){
 return `<section class="report-panel" data-portal-user-health aria-labelledby="portalUserHealthTitle">
  <div class="report-section-title"><h2 id="portalUserHealthTitle">${t('Kullanıcılar arası bağlantı kontrolü')}</h2>
  <button type="button" class="btn secondary" data-portal-health-refresh>${t('Kontrolü aç')}</button></div>
  <p class="report-note">${t('✓ Başarılı okuma · ✕ Okuma hatası · — Güncel ölçüm yok')}</p>
  <div data-portal-health-result></div><p role="status" data-portal-health-status></p>
 </section>`;
}

function readingCell(sample,report,sessionOpen){
 const fresh=sample&&sessionOpen&&report.checkedAt-sample.at<report.freshSeconds;
 const state=fresh?(sample.status===200?'healthy':'failed'):'pending';
 const [symbol,status]=markers[state];
 let label=sample?'Güncel ölçüm yok':'Ölçüm yok';
 if(state==='healthy')label='Veri alındı';
 if(state==='failed')label=reasons[sample.status]||`Sunucu hatası (${sample.status})`;
 const description=esc(t(label));
 return `<td><span class="portal-health-mark health-result ${status}" role="img" aria-label="${description}" title="${description}">${symbol}</span>
  ${sample?`<small>${t('Son deneme')} · ${dateText(sample.at)}<br>${t('Son başarılı')} · ${dateText(sample.lastSuccess)}</small>`:''}</td>`;
}

export function portalUserHealthTable(report){
 const columns=Object.values(services).map(label=>`<th scope="col">${t(label)}</th>`).join('');
 const rows=report.items.map(item=>{
  const activity=!item.active?'Pasif hesap':!item.hasSession?'Açık oturum yok':
   !item.reportedAt?'İlk ölçüm bekleniyor':report.checkedAt-item.reportedAt>=report.freshSeconds?'Güncel ölçüm yok':'Güncel ölçüm var';
  return `<tr><th scope="row">${esc(item.name)}<small>${t(item.role==='admin'?'Yönetici':'Müşteri')}${item.company?' · '+esc(item.company):''}</small></th>
   <td>${t(activity)}<small>${dateText(item.reportedAt)}</small></td>
   ${Object.keys(services).map(key=>readingCell(item.readings[key],report,item.active&&item.hasSession)).join('')}</tr>`;
 }).join('');
 return `<div class="report-table-scroll portal-user-health-table" tabindex="0" aria-label="${t('Kullanıcı aktarım durumu')}">
  <table><thead><tr><th scope="col">${t('Kullanıcı')}</th><th scope="col">${t('Oturum ve son ölçüm')}</th>${columns}</tr></thead>
  <tbody>${rows||`<tr><td colspan="${Object.keys(services).length+2}">${t('Kullanıcı bulunamadı.')}</td></tr>`}</tbody></table></div>
  <div class="report-pagination"><button type="button" class="btn secondary" data-portal-health-page="${report.page-1}" ${report.page<=0?'disabled':''}>${t('Önceki')}</button>
  <span>${t('Sayfa')} ${report.page+1}</span><button type="button" class="btn secondary" data-portal-health-page="${report.page+1}" ${report.hasMore?'':'disabled'}>${t('Sonraki')}</button></div>`;
}

export function bindPortalUserHealth(panel,current){
 if(!panel)return ()=>{};
 const result=panel.querySelector('[data-portal-health-result]'),status=panel.querySelector('[data-portal-health-status]');
 const button=panel.querySelector('[data-portal-health-refresh]');
 let page=0,loaded=false,loading=false,lastCheck=0;
 async function refresh(nextPage=page,manual=false){
  if(loading||!current()||(!manual&&(!loaded||Date.now()-lastCheck<30000)))return;
  loading=true;
  status.textContent=manual?t('Ölçümler okunuyor…'):'';
  try{
   const report=await api('/admin/users/transfer-health?page='+nextPage,'GET',undefined,{accessRetried:!manual});
   if(!current())return;
   page=report.page;loaded=true;
   paintContent(result,portalUserHealthTable(report));
   button.textContent=t('Durumu yenile');
   status.textContent='';
  }catch(error){
   if(!current())return;
   if(error.status===423||error.status===401||error.status===403){
    loaded=false;
    paintContent(result,'');
    button.textContent=t('Kontrolü aç');
   }
   if(!loaded&&manual)paintContent(result,contentError(error.message));
   status.textContent=loaded?t('Son ölçüm güncellenemedi. Önceki sonuçlar gösteriliyor.'):'';
  }finally{loading=false;lastCheck=Date.now();}
 }
 button.addEventListener('click',()=>void refresh(page,true));
 result.addEventListener('click',event=>{
  const pager=event.target.closest('[data-portal-health-page]');
  if(pager&&!pager.disabled)void refresh(Number(pager.dataset.portalHealthPage),true);
 });
 return ()=>void refresh();
}

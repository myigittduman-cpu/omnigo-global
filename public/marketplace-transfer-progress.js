import {showDesktopDialog} from './desktop-dialog.js';
import {esc,platform} from './ui.js';
import {displayMoneyAmount} from './money-value.js';

const errors={
 failed:'İletilemedi',uncertain:'Sonuç doğrulanamadı',approval_required:'Gönderim onayı bekleniyor',
 missing:'Gönderilmedi · Aktif ilan bulunamadı',unverified:'Katalog güncelliği doğrulanamadı',
 ineligible:'İlan güncellemeye uygun değil',unconnected:'Pazaryeri bağlantısı yok',
 unsupported:'Gönderim desteklenmiyor'
};
const labels={waiting:'Sırada',queued:'Sırada',sending:'Gönderiliyor',accepted:'Onay bekleniyor',
 checking:'Doğrulanıyor',succeeded:'Doğrulandı',skipped:'Bu gönderimde değişiklik yok',...errors};
const reasons={
 approval_required:'Stage testi ve eş zamanlı doğrudan bağlantı onayı bekleniyor.',
 missing:'İşlem sırasında güncellenebilir aktif ilan bulunamadığı için istenen değişiklik pazaryerine iletilmedi.',
 unverified:'Pazaryerindeki ilanın güncel durumu doğrulanamadı.',
 ineligible:'İlan satışa kapalı veya bağlantı bu ilan için değişiklik kabul etmiyor.',
 unconnected:'Mağazanın bu pazaryeri bağlantısı etkin değil.',
 unsupported:'Bu bağlantıda stok veya fiyat gönderimi desteklenmiyor.'
};

export function transferProgressRows(job,offers=[]){
 const existing=new Set(offers.filter(line=>line.hasListing||line.state==='waiting').map(line=>line.provider));
 const labelsWithChanges=new Set(Object.keys(job.changes??{}));
 return job.lines.filter(line=>line.provider!=='Shopify'&&(line.hasListing||existing.has(line.provider)||labelsWithChanges.has(line.provider)||
  ['waiting','sending','succeeded','failed','uncertain'].includes(line.state)||line.details?.length));
}

export function blockedTransferRows(job,offers=[]){
 const blocked=new Map(offers.filter(line=>Object.hasOwn(errors,line.state)&&
  (line.state!=='unconnected'||line.hasListing)).map(line=>[line.provider,line]));
 for(const line of job?.lines??[]){
  if(!Object.hasOwn(errors,line.state))continue;
  if(line.state!=='unconnected'||line.hasListing||Object.hasOwn(job.changes??{},line.provider))blocked.set(line.provider,line);
 }
 blocked.delete('Shopify');
 return [...blocked.values()];
}

function changeText(change){
 const values=[];
 if(change?.quantity!=null)values.push(change.quantity+' adet');
 if(change?.priceCents!=null)values.push('₺'+displayMoneyAmount(change.priceCents));
 return values.join(' · ');
}

export function resultStatus(line,expanded){
 const closed=line.state==='missing'&&line.closed===true;
 const label=closed?'Gönderilmedi · İlan satışa kapalı':labels[line.state]??'Kontrol ediliyor';
 if(line.state==='succeeded'){
  const warnings=(line.details??[]).filter(entry=>entry.kind==='price'&&entry.state==='succeeded'&&entry.message);
  if(warnings.length)return '<span class="transfer-progress-status" data-tone="working">Fiyat doğrulandı · Stoğu kontrol edin</span>'+
   warnings.map(entry=>'<div><small>'+esc([entry.sku,entry.message].filter(Boolean).join(' · '))+'</small></div>').join('');
  return '<span class="transfer-progress-status" data-tone="success"><b aria-hidden="true">✓</b> Doğrulandı</span>';
 }
 if(!Object.hasOwn(errors,line.state))return `<span class="transfer-progress-status" data-tone="${line.state==='skipped'?'neutral':'working'}">${esc(label)}</span>`;
 const operations=line.details??[];
 return `<details class="transfer-progress-error" data-provider="${esc(line.provider)}" ${expanded?'open':''}>
  <summary aria-label="${esc(line.provider+' · '+label+' · Hata ayrıntısı')}" class="transfer-progress-status" data-tone="error"><b aria-hidden="true">×</b> ${esc(label)}</summary>
  <div class="transfer-progress-reason">${line.message?`<p>${esc(line.message)}</p>`:''}
   ${operations.length?`<ul>${operations.map(operation=>`<li><strong>${operation.kind==='stock'?'Stok':'Satış fiyatı'}</strong>${operation.sku?' · '+esc(operation.sku):''}
    <small>${esc([labels[operation.state],operation.message].filter(Boolean).join(' · ')||'Servis ayrıntı iletmedi.')}</small></li>`).join('')}</ul>`:
    line.message?'':`<p>${esc(closed?'İşlem sırasında ilan satışa kapalı olduğu için istenen değişiklik pazaryerine iletilmedi.':reasons[line.state]??'Pazaryeri ek ayrıntı iletmedi.')}</p>`}</div>
 </details>`;
}

export function mountListingWindow(dialog,closed,canLeave){
 const dismiss=dialog.querySelector('[data-close-listing-window]');
 let opener=null;
 const back=async()=>{if((!canLeave||await canLeave())&&dialog.open)dialog.close();};
 dismiss.onclick=back;
 if(canLeave)dialog.addEventListener('cancel',event=>{
  if(event.target===dialog){event.preventDefault();event.stopPropagation();void back();}
 });
 dialog.addEventListener('close',()=>{
  if(dialog.open)return;
  const button=opener;
  opener=null;
  closed();
  if(button?.isConnected)button.focus({preventScroll:true});
 });
 return {
  open(trigger){
   if(dialog.open)return;
   opener=trigger;
   showDesktopDialog(dialog);
   dismiss.focus({preventScroll:true});
  },
  close(){if(dialog.open)dialog.close();}
 };
}

export function mountTransferProgress(panel,toggle,issues,{item}){
 const table=panel.querySelector('tbody');
 const overview=panel.querySelector('[data-transfer-overview]');
 const heading=panel.querySelector('h3');
 panel.querySelector('[data-transfer-product]').textContent=item.sku;
 let currentJob=null,offers=[],mode=null,rendered='';
 function render(reset=false){
  if(!mode)return;
  const isIssues=mode==='issues';
  const rows=isIssues?blockedTransferRows(currentJob,offers):currentJob?transferProgressRows(currentJob,offers):[];
  const signature=JSON.stringify([mode,currentJob?.requestId,currentJob?.done,currentJob?.changes,rows]);
  if(signature===rendered&&!reset)return;
  rendered=signature;
  const expanded=new Set(reset&&isIssues?rows.map(line=>line.provider):
   [...table.querySelectorAll('details[open]')].map(node=>node.dataset.provider));
  const focused=table.contains(document.activeElement)?document.activeElement.closest('details')?.dataset.provider:null;
  const successful=rows.filter(line=>line.state==='succeeded').length;
  const failed=rows.filter(line=>Object.hasOwn(errors,line.state)).length;
  const active=rows.filter(line=>line.state!=='skipped'&&line.state!=='succeeded'&&!Object.hasOwn(errors,line.state)).length;
  overview.textContent=isIssues?(failed?failed+' pazaryerinde kontrol gerekiyor':''):
   currentJob?[successful+' doğrulandı',failed+' sorunlu',...(!currentJob.done?[active+' işleniyor']:[])].join(' · '):'';
  const empty=isIssues?'Aktarılamayan pazaryeri yok.':currentJob?'Gönderime dahil pazaryeri bulunamadı.':'Henüz gönderim yapılmadı.';
  table.innerHTML=rows.map(line=>`<tr><th scope="row"><span class="transfer-progress-brand">${platform(line.provider)}<span aria-hidden="true">${esc(line.provider)}</span></span></th>
   <td>${esc(changeText(currentJob?.changes?.[line.provider])||'—')}</td><td>${resultStatus(line,expanded.has(line.provider))}</td></tr>`).join('')||
   `<tr><td colspan="3">${empty}</td></tr>`;
  if(focused)[...table.querySelectorAll('details')].find(node=>node.dataset.provider===focused)?.querySelector('summary').focus({preventScroll:true});
 }
 const dialog=mountListingWindow(panel,()=>{
  mode=null;
  toggle.setAttribute('aria-expanded','false');
  issues.setAttribute('aria-expanded','false');
 });
 function setMode(next){
  const previous=mode;
  mode=next;
  toggle.setAttribute('aria-expanded',String(mode==='all'));
  issues.setAttribute('aria-expanded',String(mode==='issues'));
  heading.textContent=mode==='issues'?'Aktarılamayan pazaryerleri':'Pazaryeri gönderim sonuçları';
  render(previous!==mode);
  dialog.open(mode==='issues'?issues:toggle);
 }
 toggle.onclick=()=>setMode('all');
 issues.onclick=()=>setMode('issues');
 return {
  get requestId(){return currentJob?.requestId;},
  get done(){return Boolean(currentJob?.done);},
  close:dialog.close,
  update(job,snapshot,open=false){
   const switched=job?.requestId&&job.requestId!==currentJob?.requestId;
   offers=snapshot;
   if(job?.requestId)currentJob=job;
   if(open)setMode('all');
   render(switched===true);
  }
 };
}

export const transferProgressPanel=`<dialog class="listing-detail-dialog transfer-progress-panel" id="listing-transfer-progress" aria-labelledby="listing-transfer-progress-title">
 <header><div><h3 id="listing-transfer-progress-title">Pazaryeri gönderim sonuçları</h3><p data-transfer-product></p></div>
 <button type="button" class="btn secondary" data-close-listing-window>Kapat</button></header>
 <div class="listing-detail-body">
 <p class="transfer-progress-overview" data-transfer-overview role="status"></p>
 <div class="transfer-progress-table corporate-table-viewport" tabindex="0" aria-label="Pazaryeri gönderim sonuçları"><table class="corporate-table" data-local-sticky-head>
 <thead><tr><th scope="col">Pazaryeri</th><th scope="col">İstenen değişiklik</th><th scope="col">Durum</th></tr></thead><tbody></tbody></table></div>
 </div></dialog>`;

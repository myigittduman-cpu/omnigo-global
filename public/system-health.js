import {showDesktopDialog} from './desktop-dialog.js';
import {api} from './api.js';
import {esc} from './ui.js';
import {contentError,loadingState} from './content-state.js';
import {systemHealthGuide} from './system-health-guides.js';
import {securityScanPanel,securityScanResult} from './system-health-security.js';

export const systemHealthPanel=()=>`<section data-system-health>${loadingState('Bakım durumu yükleniyor…')}</section>`;
const date=value=>value?new Date(value).toLocaleString('tr-TR',{timeZone:'Europe/Istanbul'}):'Kayıt yok';
const labels={healthy:'Sorun görünmüyor',warning:'İncelenmeli',error:'Müdahale gerekli'};
const stateLabel=state=>Object.hasOwn(labels,state)?labels[state]:labels.warning;
const jobLabels={queued:'Sırada',running:'Çalışıyor',done:'Tamamlandı',failed:'Başarısız'};
const jobActive=job=>['queued','running'].includes(job?.state);
const jobDate=value=>date(value?value*1000:null);
const jobText=job=>jobLabels[job?.state]??'Henüz çalıştırılmadı';
const actionNotes={
 backup:'Sunucuda yeni bir şifreli yedek oluşturur ve bütünlüğünü doğrular.',
 restore:'Son şifreli yedeği ve içindeki dosyaları doğrular. Geri yükleme provası ayrı bir test veritabanında yapılır.',
 transfers:'Hatalı, durdurulmuş ve gecikmiş görevleri yeniden sayar. Ayrıntılarda mağaza, pazaryeri ve hata nedeni gösterilir.',
 commands:'Başarısız stok ve fiyat kayıtlarını yeniden sayar. Pazaryerine gönderim yapılmaz.',
 disk:'Sunucu disk bölümünü yeniden ölçer. Barındırma hesabının kotası ayrı izlenir.',
 monitor:'Bakım kontrollerini çalıştırır ve denetim kaydını günceller.',
};
const actionText=job=>job?[
 jobText(job),jobDate(job.completedAt??job.startedAt??job.requestedAt),job.state==='running'?job.phase:job.message,
].filter(Boolean).join(' · '):jobText();
const duration=seconds=>`${Math.floor(seconds/60)} dk ${seconds%60} sn`;
export function systemHealthActionTime(job,now=Math.floor(Date.now()/1000)){
 if(job?.state==='queued'&&job.scheduledAt){
  const seconds=Math.max(0,job.scheduledAt-now);
  return seconds?`Sıradaki planlı çalışmaya ${duration(seconds)}`:'Bakım işçisinin görevi alması bekleniyor.';
 }
 if(job?.state==='running'&&job.startedAt)return `Geçen süre · ${duration(Math.max(0,now-job.startedAt))}`;
 if(job?.startedAt&&job.completedAt)return `Çalışma süresi · ${duration(Math.max(0,job.completedAt-job.startedAt))}`;
 return '';
}

export function systemHealthContent(data){
 return `<h3>Bakım ve Sistem Sağlığı</h3><p>Son kontrol · ${esc(date(data.checkedAt))} · ${esc(data.alerts)} alan incelenmeli</p>
 <p class="settings-note">Otomatik denetim 15 dakikada bir çalışır. İşlem Yap penceresinden arka plan görevini başlatabilir ve sonucunu izleyebilirsiniz.</p>
 <div class="table-wrap"><table><thead><tr><th>Kontrol</th><th>Durum</th><th>Açıklama</th><th>Son başarılı kayıt</th><th>İşlem</th></tr></thead>
 <tbody>${data.checks.map((c,index)=>`<tr><th scope="row">${esc(c.label)}</th><td><strong class="health-state health-${Object.hasOwn(labels,c.state)?c.state:'warning'}">${esc(stateLabel(c.state))}</strong></td>
 <td><p>${esc(c.message)}</p></td><td>${esc(date(c.lastSuccessAt))}</td><td><button class="btn" type="button" data-health-detail="${index}" aria-label="${esc(c.label)} · İşlem Yap">İşlem Yap</button>
 <div class="settings-note" data-health-job>${esc(jobText(data.actions?.jobs?.[c.id]))}</div></td></tr>`).join('')}</tbody></table></div>
 <p class="settings-note">Kritik sorunlar ve doğrulanmış düzelmeler admin@omnigoglobal.com adresine bildirilir. Güvenlik güncellemesi, sunucu dışı yedek kopyası ve özel alan adı SSL işlemleri teknik yönetim tarafından ayrıca doğrulanır.</p><button class="btn" type="button" data-health-refresh>Şimdi kontrol et</button><div role="status" data-health-error></div>
 ${data.securityScan?securityScanPanel(data.securityScan.latest):''}`;
}

export function systemHealthDetail(check,actions){
 const records=check.details||[];
 const label=actions?.labels?.[check.id],job=actions?.jobs?.[check.id];
 return `<header><h2 id="healthDetailTitle">${esc(check.label)}</h2><button class="btn" type="button" data-health-close>Kapat</button></header>
 <div class="system-health-detail-body"><p><strong>${esc(stateLabel(check.state))}</strong> · ${esc(check.message)}</p>
 <p data-health-last-success ${check.lastSuccessAt?'':'hidden'}>Son başarılı kayıt · ${esc(date(check.lastSuccessAt))}</p>
 ${label?`<section class="system-health-guide"><h3>Arka plan işlemi</h3><p>${esc(actionNotes[check.id])}</p>
 <button type="button" class="btn" data-health-run ${jobActive(job)?'disabled':''}>${esc(label)}</button>
 <p role="status" data-health-action-status>${esc(actionText(job))}</p>
 <progress class="system-health-progress" data-health-progress aria-label="Bakım işlemi sürüyor" ${job?.state==='running'?'':'hidden'}></progress>
 <p role="timer" data-health-action-time>${esc(systemHealthActionTime(job))}</p></section>`:''}
 ${records.length?`<ul class="system-health-records">${records.map(job=>`<li><h3>${esc(job.company)} · ${esc(job.job)}</h3>
 <p><strong>Neden</strong> · ${esc(job.reason)}</p><p><strong>Yapılacak işlem</strong> · ${esc(job.action)}</p>
 <p>${esc(job.attempts)} deneme · Son başarılı kayıt ${esc(date(job.lastSuccessAt))} · Planlanan çalışma ${esc(date(job.nextRunAt))}</p></li>`).join('')}</ul>`:''}
 ${records.length===40?'<p>En fazla 40 görev gösteriliyor.</p>':''}
 ${systemHealthGuide(check.id)}</div>`;
}

export function bindSystemHealth(panel,current,{openConnections}={}){
 const root=panel.querySelector('[data-system-health]');
 let busy=false,stopped=false,report=null,detail=null,clockOffset=0,nextRefresh=0;
 const syncTime=()=>{
  const timer=detail?.querySelector('[data-health-action-time]');
  if(!timer)return;
  const job=report?.actions?.jobs?.[detail.dataset.check];
  const time=systemHealthActionTime(job,Math.floor((Date.now()+clockOffset)/1000));
  if(timer.textContent!==time)timer.textContent=time;
 };
 const syncAction=()=>{
  if(!detail?.open)return;
  const job=report?.actions?.jobs?.[detail.dataset.check];
  const status=detail.querySelector('[data-health-action-status]');
  const button=detail.querySelector('[data-health-run]');
  const lastSuccess=detail.querySelector('[data-health-last-success]');
  const check=report?.checks?.find(check=>check.id===detail.dataset.check);
  if(check&&lastSuccess){
   lastSuccess.hidden=!check.lastSuccessAt;
   lastSuccess.textContent=`Son başarılı kayıt · ${date(check.lastSuccessAt)}`;
  }
  if(status&&button){
   const text=actionText(job);
   if(status.textContent!==text)status.textContent=text;
   button.disabled=jobActive(job);
   detail.querySelector('[data-health-progress]').hidden=job?.state!=='running';
   syncTime();
  }
 };
 const load=async()=>{
  if(busy||stopped||!current())return;busy=true;
  try{
   const data=await api('/system-health');
   if(!stopped&&current()){
    report=data;
    const serverTime=Date.parse(data.checkedAt);
    if(Number.isFinite(serverTime))clockOffset=serverTime-Date.now();
    if(detail?.open)syncAction();else root.innerHTML=systemHealthContent(data);
   }
  }
  catch(error){
   if(!stopped&&current()&&!detail?.open){const status=root.querySelector('[data-health-error]');if(status)status.textContent=error.message;else root.innerHTML=contentError(error.message);}
  }finally{busy=false;}
 };
 const click=event=>{
  const scanButton=event.target.closest('[data-security-scan-run]');
  if(scanButton){void runSecurityScan(scanButton);return;}
  if(event.target.closest('[data-health-refresh]')){void load();return;}
  const button=event.target.closest('[data-health-detail]');
  const check=button&&report?.checks[Number(button.dataset.healthDetail)];
  if(!check||detail?.open||!current())return;
  const dialog=document.createElement('dialog');
  detail=dialog;dialog.className='system-health-detail';
  dialog.dataset.check=check.id;
  dialog.setAttribute('aria-labelledby','healthDetailTitle');
  dialog.innerHTML=systemHealthDetail(check,report.actions);
  dialog.addEventListener('close',()=>{
   dialog.remove();if(detail===dialog)detail=null;
   if(current()&&button.isConnected){
    button.parentElement.querySelector('[data-health-job]').textContent=jobText(report?.actions?.jobs?.[check.id]);
    button.focus({preventScroll:true});
   }
  },{once:true});
  dialog.querySelector('[data-health-close]').onclick=()=>dialog.close();
  const run=dialog.querySelector('[data-health-run]');
  if(run)run.onclick=async()=>{
   if(busy||stopped||!current())return;
   const status=dialog.querySelector('[data-health-action-status]');
   busy=true;run.disabled=true;status.textContent='İşlem sıraya alınıyor…';
   try{
    const job=await api('/system-health','POST',{action:check.id});
    report.actions.jobs[check.id]=job;
    if(jobActive(job))nextRefresh=0;
    if(detail===dialog)syncAction();
    else if(button.isConnected)button.parentElement.querySelector('[data-health-job]').textContent=jobText(job);
   }catch(error){
    if(detail===dialog){status.textContent=error.message;run.disabled=false;}
   }finally{busy=false;}
  };
  const link=dialog.querySelector('[data-health-connections]');
  if(link)link.onclick=()=>{dialog.close();void openConnections?.();};
  root.append(dialog);showDesktopDialog(dialog);
  syncTime();
 };
 const runSecurityScan=async button=>{
  if(busy||stopped||!current())return;
  const status=root.querySelector('[data-security-scan-status]');
  busy=true;button.disabled=true;status.textContent='Güvenlik taraması çalışıyor…';
  try{
   const {scan}=await api('/system-health/security','POST');
   if(stopped||!current())return;
   report.securityScan.latest=scan;
   root.querySelector('[data-security-scan-result]').innerHTML=securityScanResult(scan);
   status.textContent='Güvenlik taraması tamamlandı.';
  }catch(error){
   if(!stopped&&current())status.textContent=error.message;
  }finally{busy=false;button.disabled=false;}
 };
 root.addEventListener('click',click);
 const timer=setInterval(()=>{
  if(document.hidden)return;
  syncTime();
  if(Date.now()<nextRefresh)return;
  const active=Object.values(report?.actions?.jobs??{}).some(jobActive);
  nextRefresh=Date.now()+(active?5000:60000);
  void load();
 },1000);
 void load();
 return()=>{stopped=true;clearInterval(timer);detail?.close();root.removeEventListener('click',click);};
}

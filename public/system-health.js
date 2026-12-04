import {api} from './api.js';
import {esc} from './ui.js';
import {contentError,loadingState} from './content-state.js';
import {systemHealthGuide} from './system-health-guides.js';

export const systemHealthPanel=()=>`<section data-system-health>${loadingState('Bakım durumu yükleniyor…')}</section>`;
const date=value=>value?new Date(value).toLocaleString('tr-TR',{timeZone:'Europe/Istanbul'}):'Kayıt yok';
const labels={healthy:'Sorun görünmüyor',warning:'İncelenmeli',error:'Müdahale gerekli'};
const stateLabel=state=>Object.hasOwn(labels,state)?labels[state]:labels.warning;

export function systemHealthContent(data){
 return `<h3>Bakım ve Sistem Sağlığı</h3><p>Son kontrol: ${esc(date(data.checkedAt))} · ${esc(data.alerts)} alan incelenmeli</p><p class="settings-note">Otomatik denetim 15 dakikada bir çalışır. Bu ekran salt okunurdur; stok, fiyat, bağlantı, mağaza ayarı veya yetki değiştirmez.</p>
 <div class="table-wrap"><table><thead><tr><th>Kontrol</th><th>Durum</th><th>Açıklama</th><th>Son başarılı kayıt</th><th>İşlem</th></tr></thead>
 <tbody>${data.checks.map((c,index)=>`<tr><th scope="row">${esc(c.label)}</th><td><strong class="health-state health-${Object.hasOwn(labels,c.state)?c.state:'warning'}">${esc(stateLabel(c.state))}</strong></td>
 <td><p>${esc(c.message)}</p></td><td>${esc(date(c.lastSuccessAt))}</td><td><button class="btn" type="button" data-health-detail="${index}" aria-label="${esc(c.label)} · İşlem Yap">İşlem Yap</button></td></tr>`).join('')}</tbody></table></div>
 <p class="settings-note">Kritik sorunlar ve doğrulanmış düzelmeler admin@omnigoglobal.com adresine bildirilir. Güvenlik güncellemesi, sunucu dışı yedek kopyası ve özel alan adı SSL işlemleri teknik yönetim tarafından ayrıca doğrulanır.</p><button class="btn" type="button" data-health-refresh>Şimdi kontrol et</button><div role="status" data-health-error></div>`;
}

export function systemHealthDetail(check){
 const records=check.details||[];
 return `<header><h2 id="healthDetailTitle">${esc(check.label)}</h2><button class="btn" type="button" data-health-close>Kapat</button></header>
 <div class="system-health-detail-body"><p><strong>${esc(stateLabel(check.state))}</strong> · ${esc(check.message)}</p>
 ${check.lastSuccessAt?`<p>Son başarılı kayıt · ${esc(date(check.lastSuccessAt))}</p>`:''}
 ${records.length?`<ul class="system-health-records">${records.map(job=>`<li><h3>${esc(job.company)} · ${esc(job.job)}</h3>
 <p><strong>Neden</strong> · ${esc(job.reason)}</p><p><strong>Yapılacak işlem</strong> · ${esc(job.action)}</p>
 <p>${esc(job.attempts)} deneme · Son başarılı kayıt ${esc(date(job.lastSuccessAt))} · Planlanan çalışma ${esc(date(job.nextRunAt))}</p></li>`).join('')}</ul>`:''}
 ${records.length===40?'<p>En fazla 40 görev gösteriliyor.</p>':''}
 ${systemHealthGuide(check.id)}</div>`;
}

export function bindSystemHealth(panel,current,{openConnections}={}){
 const root=panel.querySelector('[data-system-health]');
 let busy=false,stopped=false,report=null,detail=null;
 const load=async()=>{
  if(busy||stopped||detail?.open||!current())return;busy=true;
  try{const data=await api('/system-health');if(!stopped&&current()&&!detail?.open){report=data;root.innerHTML=systemHealthContent(data);}}
  catch(error){
   if(!stopped&&current()&&!detail?.open){const status=root.querySelector('[data-health-error]');if(status)status.textContent=error.message;else root.innerHTML=contentError(error.message);}
  }finally{busy=false;}
 };
 const click=event=>{
  if(event.target.closest('[data-health-refresh]')){void load();return;}
  const button=event.target.closest('[data-health-detail]');
  const check=button&&report?.checks[Number(button.dataset.healthDetail)];
  if(!check||detail?.open||!current())return;
  const dialog=document.createElement('dialog');
  detail=dialog;dialog.className='system-health-detail';
  dialog.setAttribute('aria-labelledby','healthDetailTitle');
  dialog.innerHTML=systemHealthDetail(check);
  dialog.addEventListener('close',()=>{dialog.remove();if(detail===dialog)detail=null;if(current()&&button.isConnected)button.focus({preventScroll:true});},{once:true});
  dialog.querySelector('[data-health-close]').onclick=()=>dialog.close();
  const link=dialog.querySelector('[data-health-connections]');
  if(link)link.onclick=()=>{dialog.close();void openConnections?.();};
  root.append(dialog);dialog.showModal();
 };
 root.addEventListener('click',click);
 const timer=setInterval(()=>{if(!document.hidden)void load();},60000);
 void load();
 return()=>{stopped=true;clearInterval(timer);detail?.close();root.removeEventListener('click',click);};
}

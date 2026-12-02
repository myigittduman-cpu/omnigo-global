import {api} from './api.js';
import {esc} from './ui.js';
import {contentError,loadingState} from './content-state.js';
import {systemHealthGuide} from './system-health-guides.js';
export const systemHealthPanel=()=>`<section data-system-health>${loadingState('Bakım durumu yükleniyor…')}</section>`;
const date=value=>value?new Date(value).toLocaleString('tr-TR'):'Kayıt yok';
const labels={healthy:'Sorun görünmüyor',warning:'İncelenmeli',error:'Müdahale gerekli'};
export function systemHealthContent(data){
 return `<h3>Bakım ve Sistem Sağlığı</h3><p>Son kontrol: ${esc(date(data.checkedAt))} · ${data.alerts} alan incelenmeli</p><p class="settings-note">Otomatik denetim 15 dakikada bir çalışır. Bu ekran salt okunurdur; stok, fiyat, bağlantı, mağaza ayarı veya yetki değiştirmez.</p><div class="table-wrap"><table><thead><tr><th>Kontrol</th><th>Durum</th><th>Açıklama ve müdahale</th><th>Son başarılı kayıt</th></tr></thead><tbody>${data.checks.map(c=>`<tr><th>${esc(c.label)}</th><td><strong class="health-state health-${['healthy','warning','error'].includes(c.state)?c.state:'warning'}">${esc(labels[c.state]||'İncelenmeli')}</strong></td><td><p>${esc(c.message)}</p>${systemHealthGuide(c.id)}</td><td>${esc(date(c.lastSuccessAt))}</td></tr>`).join('')}</tbody></table></div><p class="settings-note">Kritik sorunlar ve doğrulanmış düzelmeler admin@omnigoglobal.com adresine bildirilir. Güvenlik güncellemesi, sunucu dışı yedek kopyası ve özel alan adı SSL işlemleri teknik yönetim tarafından ayrıca doğrulanır.</p><button class="btn" type="button" data-health-refresh>Şimdi kontrol et</button><div role="status" data-health-error></div>`;
}
export function bindSystemHealth(panel,current){
 const root=panel.querySelector('[data-system-health]');let busy=false,stopped=false;
 const load=async()=>{if(busy||stopped||!current())return;busy=true;try{const data=await api('/system-health');if(!stopped&&current())root.innerHTML=systemHealthContent(data);}catch(e){if(!stopped&&current())root.innerHTML=contentError(e.message);}finally{busy=false;}};
 const click=e=>{if(e.target.closest('[data-health-refresh]'))void load();};root.addEventListener('click',click);const timer=setInterval(()=>{if(!document.hidden)void load();},60000);void load();
 return()=>{stopped=true;clearInterval(timer);root.removeEventListener('click',click);};
}

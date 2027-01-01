import {api} from './api.js';
import {confirmAction} from './action-confirmation.js';
import {copyTableText,tableCopyButton} from './table-copy-button.js';
import {loadingState,contentError} from './content-state.js';
import {esc} from './ui.js';
import {t,html} from './i18n.js';

const label=key=>esc(t(key));
const action=(key,title,primary=false,disabled=false)=>`<button type="button" data-tool-action="${key}" class="btn${primary?' primary':''}"${disabled?' disabled':''}>${label(title)}</button>`;
const when=seconds=>esc(new Date(seconds*1000).toLocaleString('tr-TR'));
const count=value=>Number(value).toLocaleString('tr-TR');
const size=bytes=>count(Math.round(Number(bytes)/1048576))+' MB';
const heading=(name,suffix='')=>`<div class="wa-bar"><h4>${label(name)}</h4><div class="wa-actions">${suffix}</div></div>`;
const clipboard=(key,value)=>`<span class="wo-copy"><code>${esc(value)}</code>${tableCopyButton({label:t('Kopyala'),data:{'tool-action':'copy','field':key}})}</span>`;

function backups(data){
 const {archives,workspace,job,sites}=data;
 const running=['queued','running'].includes(job?.state);
 const rows=archives.map((entry,i)=>`<tr data-index="${i}"><td>${when(entry.date)}<small>${esc(entry.name.slice(-17,-9))}</small></td>
  <td>${size(entry.bytes)}</td><td>${label(entry.web?'Dahil':'Eski arşiv')}</td>
  <td>${action('restore','Ayrı alana geri yükle',false,!!workspace||running)}</td></tr>`).join('');
 const versions=sites.flatMap((s,i)=>[
   `<option value="${i}:draft">${esc(s.brand)} · ${label('Taslak')} v${s.version}</option>`,
   s.published===null?'':`<option value="${i}:published">${esc(s.brand)} · ${label('Yayımlanmış')} v${s.published}</option>`
 ]).join('');
 return html`<section class="wa-box">
  ${heading('Sunucu yedekleri',action('refresh','Yenile')+action('backup','Şifreli yedek al',true,running))}
  <p class="wa-note">Arşiv tüm mağazaların portal verilerini ve kayıtlı belgelerini kapsar. Geri yükleme, sunucuda ayrı bir kopya oluşturur. Canlı veriler ve açık siparişler korunur.</p>
  <p class="form-help">İşlemler arka planda çalışır. Pencereyi kapatabilirsiniz. Sunucu işletim sistemi, harici hizmet hesapları ve özel barındırma dosyaları arşiv kapsamı dışındadır.</p>
  ${job?`<div class="wo-job" role="status"><strong>${label(job.kind==='backup'?'Yedek alma':'Geri yükleme')} · ${when(job.requested)}</strong><p>${esc(job.message)}</p></div>`:''}
 </section>
 ${workspace?html`<section class="wa-box">
  ${heading('Geçici kurtarma alanı',action('close','Geçici kopyayı kapat'))}
  <p><strong>${when(Date.parse(workspace.date)/1000)}</strong> · ${count(workspace.tables)} tablo · ${count(workspace.rows)} satır · ${count(workspace.documents)} belge · ${size(workspace.bytes)}</p>
  <p class="form-help">Kopya ${when(workspace.expires)} tarihine kadar kullanılabilir. Kapatınca arşiv saklanır, geçici dosyalar bakım görevinde temizlenir.</p>
  ${versions?html`<label>Seçili mağazanın sitesi ve sürümü<select data-edition>${versions}</select></label>
  <div class="wa-actions">${action('preview','Yedeği incele',true)}</div><div data-inspect></div>`:html`<p class="wa-note">Bu arşivde seçili mağazaya ait bir web sitesi yok. Başka bir mağaza veya yedek seçebilirsiniz.</p>`}
 </section>`:''}
 <section class="wa-box">
  ${heading('Kayıtlı arşivler')}
  ${rows?html`<div class="wa-scroll" tabindex="0" role="region" aria-label="Yedek arşivleri"><table><thead><tr><th>Yedek zamanı</th><th>Boyut</th><th>Web kullanıcı kaydı</th><th>İşlem</th></tr></thead><tbody>${rows}</tbody></table></div>`:html`<p>Henüz arşiv yok.</p>`}
  <p class="form-help">Aynı anda yalnız bir geçici kopya tutulur. Yeni bir arşiv seçmek için önce açık kopyayı kapatın. Eski arşivlerde ek web kullanıcıları bulunmayabilir.</p>
 </section>`;
}

function domain(data){
 const d=data.domain;
 if(data.fixed||d?.active)return html`<section class="wa-box">
  ${heading('Mağazanın alan adı',action('refresh','Yenile'))}
  <p class="wa-url">${esc(data.fixed||d.host)}</p>
  <p class="wa-note">Mevcut mağaza bağlantısı korunuyor. Yeni kurulum bu adresi değiştirmez.</p>
  ${data.entry?`<a class="btn" target="_blank" rel="noopener noreferrer" href="${esc(data.entry)}">${label('Panel girişini aç')}</a>`:''}
  ${d?.active?action('package','Kurulum paketini tekrar indir'):''}
 </section>`;
 if(!data.ready)return html`<section class="wa-box">${heading('Alan adı kurulumu')}<p class="wa-note">Önce Web kullanıcıları bölümünde mağazanın ana hesabını oluşturun veya etkinleştirin.</p></section>`;
 const options=data.projects.filter(s=>!s.domain).map(s=>`<option value="${esc(s.key)}"${d?.project===s.key?' selected':''}>${esc(s.brand||'İsimsiz site')} · ${esc(s.key.slice(-6))}</option>`).join('');
 if(!options&&data.projects.length)return html`<section class="wa-box"><p>Mevcut site başka bir adrese bağlı. Alan adınız değiştirilmedi.</p></section>`;
 return html`<section class="wa-box">
  ${heading('1. Mağaza ve alan adı',d?action('refresh','Yenile'):'')}
  <p class="form-help">Cloudflare Pages’te kullanacağınız proje adını belirleyin. Yeni mağaza için boş bir proje seçin. Var olan bir müşteri sitesinin üzerine paket yüklemeyin.</p>
  <form class="wo-domain">
   <div class="wa-fields">
    <label>Mağaza sitesi<select name="project">${options||html`<option value="new">Yeni boş site taslağı oluştur</option>`}</select></label>
    <label>Alan adı<input required name="hostname" placeholder="www.magazaniz.com" maxlength="244" autocomplete="off" value="${esc(d?.host)}"></label>
    <label>Cloudflare Pages adresi<input required name="target" placeholder="magaza-adi.pages.dev" maxlength="68" value="${esc(d?.target)}" autocomplete="off"></label>
   </div>
   <div class="wa-actions"><button class="btn primary" type="submit">${label(d?'Yeni doğrulama kaydı hazırla':'DNS kayıtlarını hazırla')}</button></div>
  </form>
  ${d?html`<p class="form-help">Alan adını veya proje adresini değiştirirseniz paket ve TXT kaydı yenilenir.</p>`:''}
 </section>
 ${d?html`<section class="wa-box">
  ${heading('2. Kurulum paketini yükleyin',action('package','ZIP paketini indir',true))}
  <p>Cloudflare Pages’te doğrudan yükleme ile ZIP paketini yayımlayın. Proje adresinin <b>${esc(d.target)}</b> olduğunu kontrol edin. Özel alan adları bölümünden <b>${esc(d.host)}</b> adresini ekleyin.</p>
  <div class="wa-actions"><a href="https://dash.cloudflare.com/" target="_blank" rel="noopener noreferrer" class="btn">Cloudflare’ı aç</a></div>
 </section>
 <section class="wa-box">
  ${heading('3. DNS kayıtlarını girin')}
  <p class="form-help">DNS sağlayıcınız alan adını otomatik ekliyorsa yalnız kayıt ön ekini girin. Cloudflare CNAME kaydını kendisi oluşturduysa tekrar eklemeyin.</p>
  <div class="wo-record"><strong>TXT · Sahiplik</strong>${clipboard('txtName',d.txtName)}${clipboard('txtValue',d.txtValue)}</div>
  <div class="wo-record"><strong>CNAME · Yönlendirme</strong>${clipboard('host',d.host)}${clipboard('target',d.target)}</div>
  <p class="wa-note">CNAME değişikliği ziyaretçileri yeni adrese yönlendirebilir. Üzerinde çalışan bir site varsa önce geçişi planlayın.</p>
 </section>
 <section class="wa-box">
  ${heading('4. Kontrol edin ve bağlayın',action('verify','Doğrula ve bağla',true))}
  <p>TXT, yönlendirme ve HTTPS doğrulanınca mağazaya özel /admin/login adresi etkinleşir. Bu işlem site taslağını yayımlamaz.</p>
  <div data-checks aria-live="polite"></div>
 </section>`:''}`;
}

export async function mountOwnerTools({host,company,section,current,drafts,notice}){
 const companyId=Number(company.id);
 const url='/admin/users?webAccess=1&company='+companyId+'&operation='+section;
 const post=(action,fields={})=>api(url,'POST',{...fields,company:companyId,action},{confirmed:true});
 const valid=()=>host.isConnected&&current();
 let data,busy=false,preview=null;
 const confirm=message=>confirmAction(t(message),{scope:company.name});
 const fail=error=>{if(valid()){notice.innerHTML=contentError(error.message);notice.scrollIntoView({block:'nearest'});}};
 async function load(message=''){
  if(!valid())return;
  notice.textContent=message;
  try{
   const result=await api(url);
   if(!valid())return;
   data=result;preview=null;
   if(section==='domain'&&data.company!==companyId)throw new Error(t('Mağaza değişti.'));
   host.innerHTML=section==='domain'?domain(data):backups(data);
   const form=host.querySelector('form');
   if(form)drafts.track(form,{label:t('Alan adı kurulumu'),save:async fields=>{
    try{
     if(!await confirm(data.domain?'Eski doğrulama kaydı ve paket geçersiz olacak. Devam edilsin mi?':'Bu mağaza için kurulum kayıtları hazırlansın mı?')||!valid())return false;
     await post('prepare',{...fields,revision:data.domain?.revision});
     await load(t('Kurulum kayıtları hazır.'));return true;
    }catch(error){fail(error);return false;}
   }});
   const select=host.querySelector('[data-edition]');
   if(select)select.onchange=()=>{preview=null;host.querySelector('[data-inspect]').replaceChildren();};
   if(['queued','running'].includes(data.job?.state)){
    const job=data.job;
    const poll=()=>{if(!valid()||job!==data.job)return;
     if(busy||document.hidden||host.querySelector('[data-inspect] iframe'))setTimeout(poll,20000);
     else void load();};
    setTimeout(poll,20000);
   }
  }catch(error){if(valid()){host.innerHTML=action('refresh','Yeniden dene');fail(error);}}
 }
 async function inspect(){
  const select=host.querySelector('[data-edition]');
  const [index,edition]=select.value.split(':'),site=data.sites[Number(index)],choice=select.value;
  const input={edition,project:site.key,snapshot:data.workspace.id,version:site.current};
  const response=await post('preview',input);
  if(!valid()||choice!==select.value)return;
  preview=input;
  const area=host.querySelector('[data-inspect]');
  area.innerHTML=html`<div class="wo-preview">
   <strong>${esc(response.site.brand)} · ${label(edition==='draft'?'Yedek taslak':'Yedekteki yayın')}</strong>
   <p class="form-help">İçerik kontrolü · ${count(response.site.products?.length||0)} ürün · ${count(Object.keys(response.media).length)} görsel · ${label('Güncel taslak')} ${site.current??'—'}</p>
   <iframe title="Yedek site önizlemesi" referrerpolicy="no-referrer" sandbox="allow-scripts allow-same-origin"></iframe>
   ${site.current===null?html`<p>Bu sitede aynı kimliğe sahip güncel taslak bulunamadı. Başka bir mağazaya aktarım yapılamaz.</p>`:html`<p class="wa-note">Seçili mağazanın güncel taslağının üzerine yazılır. Yayın, siparişler, kullanıcılar ve alan adı değişmez. Gerekirse önce yeni yedek alın.</p>
   <div class="wa-fields"><label>Onay için TASLAĞA AL yazın<input data-approval autocomplete="off"></label></div>
   <div class="wa-actions">${action('apply','Taslağa al',true,true)}</div>`}
  </div>`;
  const frame=area.querySelector('iframe'),approval=area.querySelector('input');
  frame.onload=()=>{if(valid()&&frame.isConnected)frame.contentWindow.postMessage({type:'website-preview',data:response},location.origin);};
  frame.src='/website-frame.html';
  if(approval)approval.oninput=()=>{area.querySelector('button').disabled=approval.value!=='TASLAĞA AL';};
  area.scrollIntoView({block:'nearest'});
 }
 async function perform(button,kind){
  if(kind==='refresh'){if(await drafts.canLeave())await load();return;}
  if(kind==='copy'){await copyTableText(data.domain[button.dataset.field]);if(valid())notice.textContent=t('Kayıt kopyalandı.');return;}
  if(kind==='preview'){await inspect();return;}
  if(kind==='package'||kind==='verify'){
   if(host.querySelector('form [type=submit]:not(:disabled)'))throw new Error(t('Önce değişen kurulum bilgilerini kaydedin.'));
   if(kind==='verify'&&!await confirm('Doğrulama başarılı olursa bu alan adı mağazaya bağlansın mı?'))return;
   if(!valid())return;
   const response=await post(kind,{revision:data.domain.revision});
   if(!valid())return;
   if(kind==='package'){
    const bytes=Uint8Array.from(atob(response.data),ch=>ch.charCodeAt(0));
    const blob=URL.createObjectURL(new Blob([bytes],{type:'application/zip'}));
    const a=document.createElement('a');a.href=blob;a.download=response.file;a.click();setTimeout(()=>URL.revokeObjectURL(blob),60000);
   }else if(response.connected)await load(t('Alan adı bağlandı.'));
   else host.querySelector('[data-checks]').innerHTML=html`<p class="wa-note">TXT · ${label(response.txt?'doğrulandı':'bekliyor')} &nbsp; Yönlendirme · ${label(response.route?'doğrulandı':'bekliyor')} &nbsp; HTTPS ve mağaza paketi · ${label(response.https?'doğrulandı':'bekliyor')}</p><p class="form-help">Bağlantı yapılmadı. DNS yayılımından ve sertifika hazır olduktan sonra tekrar kontrol edin.</p>`;
   return;
  }
  const archive=kind==='restore'?data.archives[Number(button.closest('tr').dataset.index)]:null;
  const prompts={backup:'Tüm mağazaları kapsayan şifreli portal yedeği alınsın mı?',restore:'Seçili arşiv canlı sisteme dokunmadan ayrı alana geri yüklensin mi?',close:'Geçici kurtarma kopyası kapatılsın mı? Asıl arşiv saklanır.',apply:'Yedekteki sürüm seçili mağazanın güncel taslağının yerine kaydedilsin mi?'};
  if(!prompts[kind]||!await confirmAction(t(prompts[kind]),{scope:archive?new Date(archive.date*1000).toLocaleString('tr-TR'):kind==='apply'?company.name:t('Tüm mağazalar')})||!valid())return;
  if(kind==='apply'&&!preview)return;
  const values=kind==='apply'?{...preview,confirm:host.querySelector('[data-approval]').value}:kind==='close'?{snapshot:data.workspace.id}:{name:archive?.name};
  await post(kind,values);
  await load(t(kind==='apply'?'Taslak kaydedildi. Canlı yayın değiştirilmedi.':kind==='close'?'Kurtarma alanı kapatıldı.':'İşlem sıraya alındı.'));
 }
 host.onclick=async event=>{
  const button=event.target.closest('[data-tool-action]');
  if(!valid()||!button||busy||button.disabled)return;
  const kind=button.dataset.toolAction;
  busy=true;button.disabled=true;notice.replaceChildren();
  try{
   if(kind==='refresh')await perform(button,kind);
   else await drafts.runOperation(()=>perform(button,kind));
  }catch(error){fail(error);}
  finally{busy=false;if(button.isConnected)button.disabled=false;}
 };
 host.innerHTML=loadingState('Mağaza araçları yükleniyor…',{compact:true});
 await load();
}

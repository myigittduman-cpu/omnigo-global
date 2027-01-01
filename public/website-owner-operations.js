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

function connection(data,editing){
 const p=data.pages;
 if(!editing)return html`<section class="wa-box">
  ${heading('Cloudflare Pages',action('connection',p.connected?'Bağlantıyı yönet':'Hesabı bağla',!p.connected))}
  ${p.connected?html`<p class="form-help">Omnigo hesabı · ••••${esc(p.suffix)} · Yeni mağazalar için otomatik yükleme açık.</p>`:
   html`<p class="form-help">Omnigo hesabını bir kez bağlayın. Yeni mağazaların projesini ve paketini Omnigo hazırlasın. DNS kayıtlarını siz gireceksiniz.</p>`}
 </section>`;
 return html`<section class="wa-box">
  ${heading('Omnigo’nun Cloudflare hesabı',action('refresh','Geri'))}
  <p class="wa-note">Bu bağlantı tüm yeni mağazalar için ortaktır. Mevcut sitelerin yayını değişmez. Belirteç sunucuda şifrelenir ve tekrar gösterilmez.</p>
  <p>Cloudflare’da Omnigo hesabının kimliğini kopyalayın. Özel bir API belirteci oluşturun. İzin olarak yalnız <b>Account → Cloudflare Pages → Edit</b> seçin ve erişimi Omnigo hesabıyla sınırlayın. DNS izni vermeyin.</p>
  <div class="wa-actions"><a class="btn" href="https://dash.cloudflare.com/" target="_blank" rel="noopener noreferrer">Cloudflare’ı aç</a>
   <a class="btn" href="https://developers.cloudflare.com/pages/how-to/use-direct-upload-with-continuous-integration/#get-credentials-from-cloudflare" target="_blank" rel="noopener noreferrer">Belirteç oluşturma kılavuzu</a></div>
  <form class="wo-pages wa-box" autocomplete="off">
   <div class="wa-fields">
    <label>Hesap kimliği (Account ID)<input name="account" required minlength="32" maxlength="32" pattern="[A-Fa-f0-9]{32}" placeholder="32 karakter" autocomplete="off" spellcheck="false"></label>
    <label>API belirteci (API Token)<input name="token" required type="password" autocomplete="new-password" spellcheck="false" minlength="24" maxlength="256" placeholder="Yalnız Pages düzenleme yetkisi"></label>
   </div>
   <div class="wa-actions"><button type="submit" class="btn primary">Erişimi kontrol et ve kaydet</button></div>
  </form>
  <p class="form-help">Kaydederken hesaptaki Pages projelerine erişim kontrol edilir. Yazma izni ilk mağaza kurulurken doğrulanır.</p>
  ${p.connected?html`<div class="wa-actions">${action('disconnect','Bağlantıyı kaldır')}</div><p class="form-help">Bağlantıyı kaldırmak devam eden kurulumları duraklatır. Belirteci iptal etmek için Cloudflare’ı kullanın.</p>`:''}
 </section>`;
}

function dnsConnection(p,editing){
 if(!p.connected)return '';
 const connected=p.cloudflareDnsConnected??p.dnsConnected;
 if(!editing)return html`<section class="wa-box">
  ${heading('Cloudflare DNS',action('dnsConnection',connected?'DNS bağlantısını yönet':'DNS hesabını bağla',!connected))}
  <p class="form-help">${label(connected?'Otomatik DNS açık. Mevcut www ve e-posta kayıtları korunur.':'Cloudflare’da yönetilen alanlar için ayrı bir DNS belirteci bağlayın.')}</p>
 </section>`;
 return html`<section class="wa-box">
  ${heading('Cloudflare DNS bağlantısı',action('refresh','Geri'))}
  <p>Omnigo Global hesabı · ••••${esc(p.suffix)}. Yalnız bu hesaptaki alanlar için Bölge Okuma (Zone Read) ve DNS Düzenleme (DNS Edit) izinlerini seçin. Pages belirtecini burada kullanmayın.</p>
  <form class="wo-dns wa-box" autocomplete="off">
   <div class="wa-fields"><label>DNS API belirteci<input type="password" name="token" required minlength="24" maxlength="256" autocomplete="new-password" spellcheck="false" placeholder="Cloudflare DNS"></label></div>
   <p class="form-help">Bağlantı doğrulanınca belirteç şifrelenerek yalnız sunucuda saklanır. DNS yazma işlemi ilk boş adres kurulumunda sınanır.</p>
   <div class="wa-actions"><button type="submit" class="btn primary">DNS bağlantısını kaydet</button></div>
  </form>
  ${connected?action('dnsDisconnect','DNS bağlantısını kaldır'):''}
 </section>`;
}

function spaceshipConnection(p,editing){
 if(!p.connected||typeof p.spaceshipConnected!=='boolean')return '';
 const detail=p.spaceshipChecked?'DNS okuma erişimi doğrulandı.':'Anahtarlar kayıtlı. İlk kurulumda alan adı erişimi kontrol edilir.';
 if(!editing)return html`<section class="wa-box">
  ${heading('Spaceship DNS',action('spaceshipConnection',p.spaceshipConnected?'Spaceship bağlantısını yönet':'Spaceship hesabını bağla',!p.spaceshipConnected))}
  <p class="form-help">${label(p.spaceshipConnected?detail:'Spaceship ad sunucularını kullanan yeni mağazalar için tek seferlik bağlantı.')}</p>
  <p class="form-help">Yalnız boş www ve sahiplik kayıtları eklenir. Ad sunucuları, DNSSEC ve e-posta kayıtları korunur.</p>
 </section>`;
 return html`<section class="wa-box">
  ${heading('Spaceship DNS bağlantısı',action('refresh','Geri'))}
  <p>Omnigo Global hesabında yalnız <b>dnsrecords:read</b> ve <b>dnsrecords:write</b> izinlerini seçin. Alan adı yönetimi, transfer ve ödeme izni vermeyin.</p>
  <div class="wa-actions"><a class="btn" href="https://www.spaceship.com/application/api-manager/" target="_blank" rel="noopener noreferrer">Spaceship API ayarlarını aç</a></div>
  <form class="wo-spaceship wa-box" autocomplete="off">
   <div class="wa-fields">
    <label>API anahtarı<input name="key" type="password" required minlength="12" maxlength="512" autocomplete="new-password" spellcheck="false"></label>
    <label>Gizli anahtar<input name="secret" type="password" required minlength="12" maxlength="512" autocomplete="new-password" spellcheck="false"></label>
    <label>Kontrol alanı (isteğe bağlı)<input name="probe" maxlength="244" autocomplete="off" spellcheck="false" placeholder="magazaniz.com"></label>
   </div>
   <p class="form-help">Anahtarlar şifreli saklanır ve tekrar gösterilmez. Alan adı girerseniz yalnız okuma izni sınanır. Yazma işlemi ilk boş mağaza adresinde yapılır.</p>
   <div class="wa-actions"><button type="submit" class="btn primary">Spaceship bağlantısını kaydet</button></div>
  </form>
  ${p.spaceshipConnected?action('spaceshipDisconnect','Spaceship bağlantısını kaldır'):''}
 </section>`;
}

function automatic(data){
 const d=data.domain,j=data.pages.job;
 const dns=j.phase==='dns';
 const check=j.checks||{};
 return html`<section class="wa-box">
  ${heading(d.host,action('refresh','Yenile'))}
  <p class="wa-note" role="status">${esc(j.error||j.text)}</p>
  ${!data.pages.connected?html`<p>Kurulum duraklatıldı. Devam etmek için aynı Cloudflare hesabını bağlayın.</p>`:''}
  ${j.phase==='nameservers'&&check.nameservers?.length?html`<h4>Alan adı sağlayıcınızda kullanılacak ad sunucuları</h4>
   <p class="wa-note">Değişiklikten önce e-posta, mevcut site, diğer DNS kayıtları ve DNSSEC ayarlarını kontrol edin. Eksik kayıtlar varsa önce Cloudflare’a aktarın.</p>
   ${check.nameservers.map((server,i)=>html`<div class="wo-record"><strong>NS ${i+1}</strong>${clipboard('ns'+i,server)}</div>`).join('')}
  `:''}
  ${check.managed&&dns?html`<p class="form-help">DNS kayıtları otomatik oluşturuldu. HTTPS sertifikası ve mağaza bağlantısı kontrol ediliyor.</p><p class="wa-note" data-pages-checks>TXT · ${label(check.txt?'Doğrulandı':'Bekliyor')} &nbsp; Yönlendirme · ${label(check.route?'Doğrulandı':'Bekliyor')} &nbsp; HTTPS · ${label(check.https?'Doğrulandı':'Bekliyor')}</p>`:''}
  ${dns&&!check.managed?html`<h4>DNS kayıtlarını girin</h4>
   <p class="form-help">Alan adı sağlayıcınız kök adresi kendisi ekliyorsa yalnız kayıt ön ekini kullanın. CNAME değişikliği trafiği yeni siteye yönlendirir.</p>
   <div class="wo-record"><strong>TXT · Sahiplik</strong>${clipboard('txtName',d.txtName)}${clipboard('txtValue',d.txtValue)}</div>
   <div class="wo-record"><strong>CNAME · Yönlendirme</strong>${clipboard('host',d.host)}${clipboard('target',d.target)}</div>
   <p class="wa-note" data-pages-checks>TXT · ${label(check.txt?'Doğrulandı':'Bekliyor')} &nbsp; CNAME · ${label(check.route?'Doğrulandı':'Bekliyor')} &nbsp; HTTPS · ${label(check.https?'Doğrulandı':'Bekliyor')}</p>`:''}
  <p class="form-help">Pencereyi kapatabilirsiniz. Omnigo, kayıtlar ve HTTPS sertifikası hazır olduğunda mağazayı bağlar. Site taslağı ayrıca yayımlanır.</p>
  <div class="wa-actions">${data.pages.connected&&(j.error||dns||j.phase==='nameservers')?action('retry',j.error?'Yeniden dene':'Şimdi kontrol et',true):''}${action('stop','Kurulumu durdur')}</div>
 </section>`;
}

function domain(data,mode){
 const p=data.pages;
 if(!p)return manual(data);
 if(mode==='connection')return connection(data,true);
 if(mode==='dnsConnection')return dnsConnection(p,true);
 if(mode==='spaceshipConnection')return spaceshipConnection(p,true);
 const header=connection(data,false)+dnsConnection(p,false)+spaceshipConnection(p,false);
 if(data.domain?.active||data.fixed||!data.ready)return manual(data)+header;
 if(p.job)return automatic(data)+header;
 if(mode==='manual'||data.domain)return header+manual(data);
 if(!p.connected)return header+html`<section class="wa-box">${heading('Alternatif kurulum',action('manual','Elle kurulum'))}<p class="form-help">Paketi kendiniz yüklemek isterseniz elle kurulumu seçebilirsiniz.</p></section>`;
 const options=data.projects.filter(s=>!s.domain).map(s=>`<option value="${esc(s.key)}">${esc(s.brand||'İsimsiz site')} · ${esc(s.key.slice(-6))}</option>`).join('');
 if(!options&&data.projects.length)return header+manual(data);
 return html`<form class="wo-auto wa-box">
  ${heading('Yeni mağaza kurulumu')}
  <div class="wa-fields">
   <label>Mağaza sitesi<select name="project">${options||html`<option value="new">Yeni boş site taslağı oluştur</option>`}</select></label>
   <label>Alan adı<input required name="hostname" maxlength="244" placeholder="www.magazaniz.com" autocomplete="off"></label>
  </div>
  <p class="form-help">${label(p.dnsConnected?'Omnigo boş www adresini ve TXT kaydını otomatik hazırlar. Mevcut yönlendirme varsa durur. Spaceship DNS kullanılırken ad sunucuları ve DNSSEC korunur. Taslak yayımlanmaz.':'Omnigo Pages projesini ve paketi hazırlar. Gösterilen iki DNS kaydını siz girersiniz. Taslak yayımlanmaz.')}</p>
  <div class="wa-actions"><button type="submit" class="btn primary">Otomatik kurulumu başlat</button>${action('manual','Elle kurulum')}</div>
 </form>${header}`;
}

function manual(data){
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
 async function load(message='',mode='',response=null){
  if(!valid())return;
  notice.textContent=message;
  try{
   const result=response||await api(url);
   if(!valid())return;
   data=result;preview=null;
   if(section==='domain'&&data.company!==companyId)throw new Error(t('Mağaza değişti.'));
   host.innerHTML=section==='domain'?domain(data,mode):backups(data);
   if(mode==='spaceshipConnection')host.scrollIntoView({block:'start',behavior:'instant'});
   if(section==='domain'&&!mode&&data.pages?.connected&&data.pages.job&&!data.pages.job.error){
    const currentData=data;
    const poll=async()=>{
     if(!valid()||data!==currentData)return;
     if(document.hidden||busy){setTimeout(poll,3000);return;}
     busy=true;
     try{
      const next=await post('pagesStep',{revision:data.domain.revision});
      if(!valid()||data!==currentData)return;
      if(next.domain?.active)await load(t('Alan adı doğrulandı ve mağazaya bağlandı.'),'',next);
      else if(next.pages?.connected&&next.pages.job&&!next.pages.job.error&&next.pages.job.phase===data.pages.job.phase){
       if(next.pages.job.phase==='dns'){
        const target=host.querySelector('[data-pages-checks]');
        if(target){
         const temp=document.createElement('template');
         temp.innerHTML=automatic(next);
         target.textContent=temp.content.querySelector('[data-pages-checks]').textContent;
        }
       }
       setTimeout(poll,next.pages.job.phase==='dns'||data.pages.job.phase==='nameservers'?30000:5000);
      }else await load('','',next);
     }catch(error){fail(error);if(valid())host.querySelector('[data-tool-action=refresh]')?.focus();}
     finally{busy=false;}
    };
    setTimeout(poll,data.pages.job.phase==='dns'||data.pages.job.phase==='nameservers'?30000:1600);
   }
   const form=host.querySelector('form');
   if(form)drafts.track(form,{label:t(form.matches('.wo-pages')?'Cloudflare Pages':'Alan adı kurulumu'),save:async fields=>{
    try{
     if(form.matches('.wo-spaceship')){
      if(!await confirmAction(t('Spaceship DNS anahtarları yeni mağazalar için şifreli kaydedilsin mi?'),{scope:t('Omnigo Global')})||!valid())return false;
      try{await post('spaceshipConnect',{key:fields.key,secret:fields.secret,probe:fields.probe?.trim(),connection:data.pages.revision});}
      finally{for(const name of ['key','secret']){form.elements.namedItem(name).value='';fields[name]='';}}
      await load(t('Spaceship DNS bağlantısı kaydedildi.'));return true;
     }
     if(form.matches('.wo-dns')){
      if(!await confirmAction(t('DNS belirteci yalnız Omnigo hesabında yeni mağazalar için kaydedilsin mi?'),{scope:t('Omnigo Global')})||!valid())return false;
      try{await post('dnsConnect',{token:fields.token,connection:data.pages.revision});}
      finally{form.elements.token.value='';fields.token='';}
      await load(t('Cloudflare DNS bağlantısı kaydedildi.'));return true;
     }
     if(form.matches('.wo-pages')){
      if(!await confirmAction(t('Bu hesap, tüm yeni mağazaların Pages kurulumu için Omnigo’ya bağlansın mı?'),{scope:t('Omnigo · Tüm mağazalar')})||!valid())return false;
      try{await post('pagesConnect',{...fields,connection:data.pages.revision});}
      finally{form.elements.token.value='';fields.token='';}
      await load(t('Pages bağlantısı kaydedildi.'));return true;
     }
     if(form.matches('.wo-auto')){
      if(!await confirmAction(t('Yeni bir Pages projesi oluşturulsun, paket yüklensin ve DNS ile HTTPS doğrulandığında alan adı otomatik bağlansın mı?'),{scope:company.name+' · '+fields.hostname})||!valid())return false;
      await post('pagesStart',{...fields,managed:Boolean(data.pages.dnsConnected),connection:data.pages.revision});
      await load(t('Otomatik kurulum başladı.'));return true;
     }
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
  if(['refresh','connection','dnsConnection','spaceshipConnection','manual'].includes(kind)){
   if(await drafts.canLeave())await load('',kind==='refresh'?'':kind);
   return;
  }
  if(kind==='spaceshipDisconnect'){
   if(!await drafts.canLeave()||!valid()||!await confirm('Spaceship anahtarları Omnigo’dan kaldırılsın mı? Mevcut DNS kayıtları korunur.'))return;
   await post('spaceshipDisconnect',{connection:data.pages.revision});
   await load(t('Spaceship DNS bağlantısı kaldırıldı.'));return;
  }
  if(kind==='dnsDisconnect'){
   if(!await drafts.canLeave()||!valid()||!await confirm('Kayıtlı DNS belirteci kaldırılsın mı? Devam eden otomatik DNS kurulumları duraklar. Mevcut DNS kayıtları korunur.'))return;
   await post('dnsDisconnect',{connection:data.pages.revision});
   await load(t('DNS bağlantısı kaldırıldı.'));return;
  }
  if(kind==='disconnect'){
   if(!await drafts.canLeave()||!valid())return;
   if(!await confirmAction(t('Omnigo’nun kayıtlı Pages ve varsa DNS belirteçleri kaldırılsın mı? Bekleyen kurulumlar duraklatılır. Yayımlanmış projeler değişmez.'),{scope:t('Tüm mağazalar')})||!valid())return;
   await post('pagesDisconnect',{connection:data.pages.revision});
   await load(t('Pages bağlantısı kaldırıldı.'));return;
  }
  if(kind==='retry'||kind==='stop'){
   if(kind==='stop'&&(!await confirm('Bu mağazanın kurulumu durdurulsun mu? Pages projesi ve varsa özel alan adı Cloudflare’da kalır. DNS kayıtlarını Cloudflare’dan ayırmadan önce kontrol edin.')||!valid()))return;
   const response=await post(kind==='retry'?'pagesRetry':'pagesStop',{revision:data.domain.revision});
   await load(response.domain?.active?t('Alan adı bağlandı.'):kind==='stop'?t('Kurulum durduruldu.'):'','',response);return;
  }
  if(kind==='copy'){
   const field=button.dataset.field;
   const value=/^ns\d+$/.test(field)?data.pages.job.checks.nameservers[Number(field.slice(2))]:data.domain[field];
   await copyTableText(value);if(valid())notice.textContent=t('Kayıt kopyalandı.');return;}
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
  if(!valid()||!button||button.disabled||(busy&&button.dataset.toolAction!=='copy'))return;
  const kind=button.dataset.toolAction;
  if(kind==='copy'){try{await perform(button,kind);}catch(error){fail(error);}return;}
  busy=true;button.disabled=true;notice.replaceChildren();
  try{
   if(['refresh','manual','connection','dnsConnection','dnsDisconnect','spaceshipConnection','spaceshipDisconnect','disconnect'].includes(kind))await perform(button,kind);
   else await drafts.runOperation(()=>perform(button,kind));
  }catch(error){fail(error);}
  finally{busy=false;if(button.isConnected)button.disabled=false;}
 };
 host.innerHTML=loadingState('Mağaza araçları yükleniyor…',{compact:true});
 await load();
}

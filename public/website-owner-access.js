import {api} from './api.js';
import {confirmAction} from './action-confirmation.js';
import {bindAccountPassword} from './account-credential-input.js';
import {loadingState,contentError} from './content-state.js';
import {html,t} from './i18n.js';
import {esc} from './ui.js';
import {copyTableText,tableCopyButton} from './table-copy-button.js';

const text=value=>esc(t(value));
const button=(action,title,primary=false)=>`<button class="btn${primary?' primary':''}" type="button" data-web-action="${action}">${text(title)}</button>`;
function styles(){
 if(document.querySelector('link[data-web-owner]'))return;
 const link=document.createElement('link');
 link.rel='stylesheet';link.href=new URL('./website-owner-access.css',import.meta.url).href;link.dataset.webOwner='';
 document.head.append(link);
}

function list(data){
 const row=(account,main=false)=>`<tr data-id="${esc(account.id)}">
  <td><strong>${esc(account.username)}</strong><small>${text(main?'Ana hesap':'Ek kullanıcı')}</small></td>
  <td>${esc(data.levels[account.level||'manager'])}</td>
  <td><span class="wa-state" data-enabled="${account.active}">${text(account.active?'Aktif':'Pasif')}</span></td>
  <td><div class="wa-actions">${button(main?'editPrimary':'edit','Düzenle')}${!main&&account.active?button('revoke','Oturumları kapat'):''}</div></td></tr>`;
 const events=data.events.map(item=>`<li><time>${esc(new Date(item.created*1000).toLocaleString('tr-TR'))}</time><strong>${esc(item.subject)}</strong> ${esc(item.action)}</li>`).join('');
 return html`<section class="wa-box">
   <div class="wa-bar"><div><small>MAĞAZA PANELİ</small><h4>${esc(data.name)}</h4></div>
    <div class="wa-actions">${button('refresh','Yenile')}${data.loginUrl?`<a class="btn" href="${esc(data.loginUrl)}" target="_blank" rel="noopener noreferrer">${text('Giriş sayfasını aç')}</a>`:''}</div>
   </div>
   ${data.loginUrl?`<p class="wa-url"><span>${esc(data.loginUrl).replace('/admin/','<wbr>/admin/')}</span>${tableCopyButton({label:t('Giriş adresini kopyala'),data:{'web-action':'copy'}})}</p>`:''}
   ${data.issues.length?`<ul class="wa-note">${data.issues.map(issue=>`<li>${esc(issue)}</li>`).join('')}</ul>`:`<p class="wa-note">${text('Ana hesap ve mağaza giriş adresi tanımlı.')}</p>`}
   ${data.primary?`<div class="wa-actions">${button('store',data.enabled?'Panel girişlerini durdur':'Panel girişlerini aç')}${button('signout','Tüm web oturumlarını kapat')}</div>`:''}
   <p class="form-help">Panel erişimi değişse de müşterilerin gördüğü site yayında kalır. Kullanıcı yetkilerini yalnız siz yönetebilirsiniz.</p>
  </section>
  <section class="wa-box">
   <div class="wa-bar"><h4>Web kullanıcıları</h4>${data.primary?button('add','Web kullanıcısı ekle',true):data.canCreate?button('primary','Ana hesap oluştur',true):''}</div>
   ${data.primary?`<div class="wa-scroll" tabindex="0" role="region" aria-label="${text('Web kullanıcıları')}"><table>
    <thead><tr><th>${text('Kullanıcı adı')}</th><th>${text('Yetki')}</th><th>${text('Hesap')}</th><th>${text('İşlemler')}</th></tr></thead>
    <tbody>${row(data.primary,true)}${data.members.map(user=>row(user)).join('')}</tbody></table></div>`:''}
   <p class="form-help">Ana hesap mağazanın tüm web kullanıcılarını kapsar. Ana hesabı kapatırsanız ek kullanıcılar da giriş yapamaz.</p>
  </section>
  <details class="wa-box"><summary>Ek kullanıcı işlem geçmişi ve panel girişleri</summary>
   ${events?`<ol>${events}</ol>`:`<p>${text('Henüz işlem kaydı yok.')}</p>`}
   <p class="form-help">Son 12 işlem gösterilir. Ana hesap değişiklikleri genel kullanıcı geçmişine kaydedilir.</p>
  </details>`;
}

function editor(data,action,account){
 const main=['primary','editPrimary'].includes(action);
 const title={primary:'Ana hesap oluştur',add:'Web kullanıcısı ekle',edit:'Web kullanıcısını düzenle',editPrimary:'Ana hesabı düzenle'}[action];
 return html`<form class="wa-box form-grid" autocomplete="off">
  <div class="wa-bar"><h4>${text(title)}</h4>${button('cancel','Vazgeç')}</div>
  <div class="wa-fields">
   ${action==='primary'?html`<label>Ad soyad<input name="name" required maxlength="100"></label><label>E-posta<input name="email" type="email" required maxlength="200"></label>`:''}
   <label>Kullanıcı adı<input name="username" required minlength="5" maxlength="100" value="${esc(account?.username)}" autocomplete="off"></label>
   ${main?'':html`<label>İşlem yetkisi<select name="level">${Object.entries(data.levels).map(([id,label])=>`<option value="${esc(id)}"${id===account?.level?' selected':''}>${esc(label)}</option>`).join('')}</select></label>`}
   ${action==='primary'?'':html`<label>Hesap durumu<select name="active"><option value="1">Aktif</option><option value="0"${account?.active===false?' selected':''}>Pasif</option></select></label>`}
   <label>${text(account?'Yeni şifre (isteğe bağlı)':'Şifre')}<input name="password" type="password" minlength="12" maxlength="128" autocomplete="new-password" ${account?'':'required'}></label>
  </div>
  <div class="wa-actions" data-password-actions>${button('generate','Şifre oluştur')}</div>
  <p class="form-help">Şifre en az 12 karakter ve bir özel karakter içermeli. Kaydetmeden önce şifreyi güvenli bir yere alın. Sonradan görüntülenemez.</p>
  ${main?html`<p class="wa-note">Ana hesap tam site yönetimi yetkisine sahiptir. Şifre veya erişim değişikliği tüm bağlı web oturumlarını kapatır.</p>`:html`<p class="wa-note">Tüm seviyeler bu mağazanın müşteri, sipariş ve site verilerini okuyabilir. Seçtiğiniz yetki hangi işlemlerin yapılabileceğini belirler.</p><p data-level-note></p>`}
  <div class="wa-actions"><button type="submit" class="btn primary">Kaydet</button></div>
 </form>`;
}

export async function mountWebsiteAccess({host,company,current,drafts,onUpdated}){
 styles();
 const id=Number(company.id),url='/admin/users?webAccess=1&company='+id;
 host.innerHTML=html`<section class="wa-panel">
  <nav class="wo-tabs" aria-label="Mağaza araçları">
   <button type="button" class="btn" data-wo-tab="users" aria-pressed="true">Web kullanıcıları</button>
   <button type="button" class="btn" data-wo-tab="backups" aria-pressed="false">Sunucu yedekleri</button>
   <button type="button" class="btn" data-wo-tab="domain" aria-pressed="false">Alan adı kurulumu</button>
  </nav>
  <div data-web-notice aria-live="polite"></div><div data-web-page></div><div data-web-operations hidden></div></section>`;
 const page=host.querySelector('[data-web-page]'),notice=host.querySelector('[data-web-notice]');
 const tools=host.querySelector('[data-web-operations]');
 const valid=()=>current()&&page.isConnected&&!page.hidden;
 let active='users',switching=false;
 const tabs=[...host.querySelectorAll('[data-wo-tab]')];
 for(const tab of tabs)tab.onclick=async()=>{
  const section=tab.dataset.woTab;
  if(switching||busy||!current()||section===active)return;
  switching=true;
  try{
   if(!await drafts.canLeave()||!current())return;
   const module=section==='users'?null:await import('./website-owner-operations.js');
   if(!current())return;
   active=section;
   tabs.forEach(item=>item.setAttribute('aria-pressed',String(tab===item)));
   notice.replaceChildren();page.replaceChildren();tools.replaceChildren();
   page.hidden=section!=='users';tools.hidden=!page.hidden;
   if(!module){await load();return;}
   const body=document.createElement('section');body.className='wo-pane';tools.append(body);
   await module.mountOwnerTools({host:body,section,company,drafts,notice,current:()=>current()&&active===section&&body.isConnected});
  }catch(error){if(current())notice.innerHTML=contentError(error.message);}
  finally{switching=false;}
 };
 let data,busy=false;
 const report=error=>{if(valid())notice.innerHTML=contentError(error.message);};
 const controls=(disabled)=>{page.querySelectorAll('button').forEach(b=>b.disabled=disabled);};
 async function load(message=''){
  notice.replaceChildren();
  page.innerHTML=loadingState('Web erişimi kontrol ediliyor…',{compact:true});
  try{
   const value=await api(url);
   if(!valid())return;
   if(value.company!==id)throw new Error(t('Mağaza eşleşmedi.'));
   data=value;
   page.innerHTML=list(data);
   notice.textContent=message;
  }catch(error){
   if(!valid())return;
   report(error);page.innerHTML=button('refresh','Yeniden dene');
  }
 }
 async function submit(action,account,fields={}){
  if(busy||!valid())return false;
  busy=true;
  const question={
   primary:'Bu mağaza için bir ana web hesabı oluşturulsun mu?',
   add:'Bu kullanıcıya seçilen mağazanın web verilerine erişim verilsin mi?',
   edit:'Değişiklikler kaydedilip bu kullanıcının açık web oturumları kapatılsın mı?',
   editPrimary:'Ana hesap güncellenip bağlı web oturumları kapatılsın mı?',
   revoke:'Bu kullanıcının tüm web oturumları kapatılsın mı?',
   store:data.enabled?'Tüm web oturumları kapatılıp bu mağazanın panel girişleri durdurulsun mu?':'Aktif kullanıcılar yeniden giriş yapabilsin mi?',
   signout:'Ana hesap ve ek kullanıcıların tüm açık web oturumları kapatılsın mı?'
  }[action];
  try{
   if(!await confirmAction(t(question),{scope:[data.name,account?.username||fields.username].filter(Boolean).join(' · ')})||!valid())return false;
   controls(true);
   const request={...fields,action,company:id,owner:data.primary?.id,id:account?.id,revision:account?.revision,storeVersion:data.revision};
   if(action==='store')request.enabled=!data.enabled;
   const result=await api(url,'POST',request,{confirmed:true});
   if(!result.saved)throw new Error(t('Kayıt doğrulanamadı. Listeyi yenileyin.'));
   if(valid()){
    if(['primary','editPrimary'].includes(action))onUpdated();
    await load(t('Web erişimi güncellendi.'));
   }
   return true;
  }catch(error){report(error);return false;}
  finally{busy=false;if(valid())controls(false);}
 }
 function edit(action,account){
  notice.replaceChildren();
  page.innerHTML=editor(data,action,account);
  const form=page.querySelector('form');
  bindAccountPassword(form.elements.password,form.querySelector('[data-password-actions]'));
  if(form.elements.level){
   const hints={viewer:'Kayıtları inceleyebilir. Değişiklik yapamaz.',orders:'Sipariş oluşturabilir. Durum, belge ve kargo işlemlerini yönetebilir.',editor:'Site taslağını ve taslak ayarlarını düzenleyebilir, medya yükleyebilir. Yayın yapamaz.',manager:'Sipariş, içerik, yayın, dışa aktarma ve hizmet ayarlarını yönetebilir. Alan adı ve yedekleme yetkisi yoktur.'};
   const describe=()=>{form.querySelector('[data-level-note]').textContent=t(hints[form.elements.level.value]);};
   form.elements.level.addEventListener('change',describe);describe();
  }
  drafts.track(form,{label:t('Web erişimi')+' · '+data.name,save:fields=>{
   if('active' in fields)fields.active=fields.active==='1';
   return submit(action,account,fields);
  }});
  form.elements.username.focus();
 }
 page.onclick=async event=>{
  const control=event.target.closest('[data-web-action]');
  if(!control||!valid()||busy||control.disabled)return;
  const action=control.dataset.webAction;
  const member=data?.members.find(m=>m.id===control.closest('tr')?.dataset.id);
  if(action==='copy'){
   try{await copyTableText(data.loginUrl);if(valid())notice.textContent=t('Giriş adresi kopyalandı.');}catch(error){report(error);}
   return;
  }
  if(action==='refresh'){await load();return;}
  if(action==='cancel'){
   if(await drafts.canLeave()&&valid()&&page.querySelector('form')){notice.replaceChildren();page.innerHTML=list(data);}
   return;
  }
  if(action==='generate'){
   const input=page.querySelector('[name=password]');
   input.value=Array.from(crypto.getRandomValues(new Uint8Array(16)),n=>n.toString(16).padStart(2,'0')).join('')+'!';
   input.dispatchEvent(new Event('input',{bubbles:true}));
   input.focus();return;
  }
  if(['primary','editPrimary','edit','add'].includes(action)){edit(action,action==='editPrimary'?data.primary:member);return;}
  if(['revoke','signout','store'].includes(action))await drafts.runOperation(()=>submit(action,member));
 };
 await load();
}

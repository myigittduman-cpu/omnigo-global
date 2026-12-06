import {api,setCsrf} from './api.js';
import {completeAdminMfa} from './admin-mfa.js';
import {websiteSession} from './website-session.js';
import {escapeWebsite as esc,websiteMoney} from './website-format.js';
import {websiteEditorAreas,websiteLoginHref,websiteManagementHref,websiteScope} from './website-management-links.js';

const params=new URL(location.href).searchParams;
const rawCompany=params.get('company'),company=Number(rawCompany),site=params.get('site');
const scope=websiteScope(company,site);
const hub=websiteManagementHref(company,site);
const reports=params.get('view')==='reports';
const root=document.querySelector('[data-management-main]');
const orders='/website-orders.html?'+scope;
const returns='/website-returns.html?'+scope;
const reportsHref=hub+'&view=reports';
const link=(href,label)=>'<a href="'+esc(href)+'">'+esc(label)+'</a>';
let session;

async function loadReport(panel){
 panel.textContent='Sipariş kayıtları okunuyor…';
 try{
  const report=await session.request('/websites/orders?'+scope+'&summary=1');
  const labels={paid:'Tahsil edilen',awaiting_transfer:'Havale bekleyen',due_on_delivery:'Teslimatta ödeme bekleyen',cancelled:'İptal edilen',returned:'İade stoğa alınan'};
  panel.innerHTML='<dl class="management-grid">'+Object.entries(labels).map(([status,label])=>{
   const total=report.statuses[status]??{count:0,totalCents:0};
   return '<div><dt>'+esc(label)+'</dt><dd>'+esc(websiteMoney(total.totalCents))+'</dd><dd>'+total.count+' sipariş</dd></div>';
  }).join('')+'</dl><p>Son okuma '+esc(new Date().toLocaleTimeString('tr-TR'))+'</p>';
 }catch(error){panel.textContent=error.message;}
}

async function showProjectList(){
 const {user}=await api('/me');
 const back=document.querySelector('[data-management-back]');
 if(user.mustChangePassword){location.replace(websiteLoginHref());return;}
 if(user.role!=='client'){
  root.innerHTML='<h1>Web sitesi yönetimi</h1><p>Yönetici portalından çalışacağınız mağazayı seçin.</p>'+link('/','Yönetici portalını aç');
  return;
 }
 const {items}=await api('/websites?'+new URLSearchParams({company:user.companyId}));
 back.href=user.websiteOnly?'/website-management.html':'/?siteEditor='+user.companyId;
 if(items.length===1){location.replace(websiteManagementHref(user.companyId,items[0].key));return;}
 root.innerHTML='<h1>Web sitelerim</h1>'+(items.length
  ?'<ul class="management-grid">'+items.map(item=>'<li>'+link(websiteManagementHref(user.companyId,item.key),item.brand||'İsimsiz site')+'</li>').join('')+'</ul>'
  :'<p>Bu mağazada henüz site oluşturulmadı.</p>'+(user.websiteOnly?'':link(back.href,'Web sitelerim sayfasına git')));
}

try{
 if(rawCompany===null&&site===null)await showProjectList();
 else await showSite();
}catch(error){
 if([401,403].includes(error.status))showManagementLogin(error.status===403);
 else root.textContent=error.message;
}

function showManagementLogin(switchAccount,setupVerification=false){
 if(!setupVerification&&session?.required&&!session.configured){showSiteSetup();return;}
 const separate=session?.required&&!setupVerification;
 const identity=separate?'E-posta':'E-posta veya kullanıcı adı';
 const identityType=separate?'email':'text';
 root.innerHTML='<section class="management-signin"><h1>'+(setupVerification?'Omnigo yönetici hesabını doğrula':'Site yönetimine giriş')+'</h1>'
  +(setupVerification?'<p>Fiesta site şifresini belirlemek için yetkili Omnigo hesabınızı doğrulayın.</p>':switchAccount?'<p>Bu oturumun site yönetimi yetkisi yok. Yetkili hesabınızla devam edin.</p>':'<p>Omnigo hesabınızla devam edin.</p>')
  +'<form method="post"><label>'+identity+'<input name="identifier" type="'+identityType+'" autocomplete="username" required maxlength="1024"></label>'
  +'<label>Şifre<input name="password" type="password" autocomplete="current-password" required maxlength="128"></label>'
  +'<p role="status"></p><button type="submit">Giriş yap</button></form><div data-management-mfa></div></section>';
 const form=root.querySelector('form'),button=form.querySelector('button'),feedback=form.querySelector('[role="status"]');
 form.addEventListener('submit',async event=>{
  event.preventDefault();
  button.disabled=true;
  feedback.textContent='';
  try{
   const identifier=form.elements.identifier.value.trim(),password=form.elements.password.value;
   const credentials={loginType:'auto',identifier,password};
   let result=separate?await session.session('login','POST',credentials):await api('/login','POST',credentials);
   form.elements.password.value='';
   if(result.mfaRequired){
    form.hidden=true;
    const request=separate?(path,method,data)=>session.session(path.replace('/login/',''),method,data):api;
    result=await completeAdminMfa(result,{container:root.querySelector('[data-management-mfa]'),request});
   }
   setCsrf(result.csrf);
   if(result.user.mustChangePassword){location.replace(websiteLoginHref());return;}
   if(setupVerification){showSiteSetup();return;}
   location.reload();
  }catch(failure){
   form.hidden=false;
   feedback.textContent=failure.message;
   form.elements.password.focus();
  }finally{button.disabled=false;}
 });
}

function showSiteSetup(){
 root.innerHTML='<section class="management-signin"><h1>Site şifresini oluştur</h1><p>Uygulama şifrenizden farklı bir şifre belirleyin.</p><form method="post"><label>Yeni site şifresi<input name="password" type="password" autocomplete="new-password" minlength="12" maxlength="128" required></label><p role="status"></p><button type="submit">Site şifresini kaydet</button><button type="button" data-verify-email>E-posta doğrulama kodu gönder</button><button type="button" data-verify-operator>Omnigo yönetici hesabını doğrula</button></form></section>';
 const form=root.querySelector('form'),button=form.querySelector('button'),feedback=form.querySelector('[role="status"]');
 const verify=form.querySelector('[data-verify-operator]');
 verify.addEventListener('click',()=>showManagementLogin(false,true));
 const email=form.querySelector('[data-verify-email]');
 email.addEventListener('click',async()=>{
  email.disabled=true;
  feedback.textContent='';
  try{
   const challenge=await session.session('setup/request','POST',{});
   form.reset();
   showEmailSetup(challenge);
  }catch(error){
   form.hidden=false;
   feedback.textContent=error.message;
  }finally{email.disabled=false;}
 });
 form.addEventListener('submit',async event=>{
  event.preventDefault();
  button.disabled=true;
  verify.disabled=true;
  try{
   const {csrf}=await api('/me');
   setCsrf(csrf);
   await session.session('setup','POST',{password:form.elements.password.value});
   form.reset();
   location.reload();
  }catch(error){
   feedback.textContent=error.message;
  }finally{button.disabled=false;verify.disabled=false;}
 });
}

function showEmailSetup(challenge){
 root.innerHTML='<section class="management-signin"><h1>E-posta koduyla site şifresini belirle</h1><p>Doğrulama kodu '+esc(challenge.email)+' adresine gönderilmek üzere sıraya alındı.</p><form method="post"><label>6 haneli doğrulama kodu<input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required></label><label>Yeni site şifresi<input name="password" type="password" autocomplete="new-password" minlength="12" maxlength="128" required></label><p role="status"></p><button type="submit">Site şifresini kaydet</button><button type="button" data-back>Geri dön</button></form></section>';
 const form=root.querySelector('form'),submit=form.querySelector('[type="submit"]'),back=form.querySelector('[data-back]');
 const feedback=form.querySelector('[role="status"]');
 back.addEventListener('click',showSiteSetup);
 form.addEventListener('submit',async event=>{
  event.preventDefault();
  submit.disabled=true;back.disabled=true;
  try{
   await session.session('setup/verify','POST',{challenge:challenge.challenge,code:form.elements.code.value,password:form.elements.password.value});
   form.reset();
   location.reload();
  }catch(error){feedback.textContent=error.message;}
  finally{submit.disabled=false;back.disabled=false;}
 });
}

async function showSite(){
 if(!Number.isSafeInteger(company)||company<1||!/^[a-f0-9]{32}$/.test(site||''))throw Error('Geçerli bir site yönetim bağlantısı kullanın.');
 session=await websiteSession(company);
 const data=await session.request('/websites?'+scope);
 document.querySelector('[data-management-back]').href=session.required?hub:'/?siteEditor='+company;
 const nav=document.querySelector('[data-management-nav]');
 nav.innerHTML=link(hub,'Site yönetimi')+link(orders,'Siparişler')+link(returns,'İptal ve iadeler')+link(reportsHref,'Satış raporu');
 if(session.required){
  const logout=document.createElement('button');
  logout.type='button';
  logout.textContent='Site oturumunu kapat';
  nav.append(logout);
  logout.addEventListener('click',async()=>{
   logout.disabled=true;
   try{
    setCsrf((await session.me()).csrf);
    await session.session('logout','POST',{});
    location.replace(hub);
   }catch(error){
    if(error.status===401){location.replace(hub);return;}
    logout.textContent=error.message;
    logout.disabled=false;
   }
  });
 }
 const brand=esc(data.site.brand||'İsimsiz site');
 if(reports){
  root.innerHTML='<p>'+brand+'</p><h1>Site satış raporu</h1><p>Bu siteye ait tüm siparişler. Ekran açıkken 30 saniyede bir yenilenir.</p><button type="button">Yenile</button><section data-report aria-live="polite"></section>';
  const refresh=root.querySelector('button'),panel=root.querySelector('[data-report]');
  const reload=async()=>{refresh.disabled=true;try{await loadReport(panel);}finally{refresh.disabled=false;}};
  refresh.addEventListener('click',reload);
  window.setInterval(()=>{if(!document.hidden&&!refresh.disabled)void reload();},30000);
  await reload();
 }else{
  const areas=Object.entries(websiteEditorAreas).map(([id,area])=>link('/website-builder.html?'+scope+'&area='+id,area.title));
  root.innerHTML='<p>Omnigo · E-Ticaret Sitesi</p><h1>'+brand+'</h1><p>Taslak '+esc(data.version)+(data.publishedVersion?' · Yayında '+esc(data.publishedVersion):' · Henüz yayımlanmadı')+'</p><ul class="management-grid">'+[link(orders,'Site siparişleri'),link(returns,'İptal ve iadeler'),link(reportsHref,'Satış raporu'),...areas].map(item=>'<li>'+item+'</li>').join('')+'</ul>';
 }
}

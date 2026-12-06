import {api,setCsrf} from './api.js';
import {completeAdminMfa} from './admin-mfa.js';
import {escapeWebsite as esc,websiteMoney} from './website-format.js';
import {websiteEditorAreas,websiteLoginHref,websiteManagementHref,websiteScope} from './website-management-links.js';

const params=new URL(location.href).searchParams;
const rawCompany=params.get('company'),company=Number(rawCompany),site=params.get('site');
const scope=websiteScope(company,site);
const hub=websiteManagementHref(company,site);
const reports=params.get('view')==='reports';
const root=document.querySelector('[data-management-main]');
const orders='/website-orders.html?'+scope;
const reportsHref=hub+'&view=reports';
const link=(href,label)=>'<a href="'+esc(href)+'">'+esc(label)+'</a>';

async function loadReport(panel){
 panel.textContent='Sipariş kayıtları okunuyor…';
 try{
  const report=await api('/websites/orders?'+scope+'&summary=1');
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

function showManagementLogin(switchAccount){
 root.innerHTML='<section class="management-signin"><h1>Site yönetimine giriş</h1>'
  +(switchAccount?'<p>Bu oturumun site yönetimi yetkisi yok. Yetkili hesabınızla devam edin.</p>':'<p>Omnigo hesabınızla devam edin.</p>')
  +'<form method="post"><label>E-posta veya kullanıcı adı<input name="identifier" autocomplete="username" required maxlength="1024"></label>'
  +'<label>Şifre<input name="password" type="password" autocomplete="current-password" required maxlength="128"></label>'
  +'<p role="status"></p><button type="submit">Giriş yap</button></form><div data-management-mfa></div></section>';
 const form=root.querySelector('form'),button=form.querySelector('button'),feedback=form.querySelector('[role="status"]');
 form.addEventListener('submit',async event=>{
  event.preventDefault();
  button.disabled=true;
  feedback.textContent='';
  try{
   const identifier=form.elements.identifier.value.trim(),password=form.elements.password.value;
   let result=await api('/login','POST',{loginType:'auto',identifier,password});
   form.elements.password.value='';
   if(result.mfaRequired){
    form.hidden=true;
    result=await completeAdminMfa(result,{container:root.querySelector('[data-management-mfa]')});
   }
   setCsrf(result.csrf);
   if(result.user.mustChangePassword){location.replace(websiteLoginHref());return;}
   location.reload();
  }catch(failure){
   form.hidden=false;
   feedback.textContent=failure.message;
   form.elements.password.focus();
  }finally{button.disabled=false;}
 });
}

async function showSite(){
 if(!Number.isSafeInteger(company)||company<1||!/^[a-f0-9]{32}$/.test(site||''))throw Error('Geçerli bir site yönetim bağlantısı kullanın.');
 const data=await api('/websites?'+scope);
 document.querySelector('[data-management-back]').href='/?siteEditor='+company;
 document.querySelector('[data-management-nav]').innerHTML=link(hub,'Site yönetimi')+link(orders,'Siparişler')+link(reportsHref,'Satış raporu');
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
  root.innerHTML='<p>Omnigo · E-Ticaret Sitesi</p><h1>'+brand+'</h1><p>Taslak '+esc(data.version)+(data.publishedVersion?' · Yayında '+esc(data.publishedVersion):' · Henüz yayımlanmadı')+'</p><ul class="management-grid">'+[link(orders,'Site siparişleri'),link(reportsHref,'Satış raporu'),...areas].map(item=>'<li>'+item+'</li>').join('')+'</ul>';
 }
}

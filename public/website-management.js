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
 const identity=separate&&!session.customer?'E-posta':'E-posta veya kullanıcı adı';
 const identityType=separate&&!session.customer?'email':'text';
 const verificationTitle=session?.customer?'Müşteri hesabını doğrula':'Omnigo yönetici hesabını doğrula';
 root.innerHTML='<section class="management-signin"><h1>'+(setupVerification?verificationTitle:session?.customer?'Müşteri site paneline giriş':'Site yönetimine giriş')+'</h1>'
  +(setupVerification?'<p>Site şifresini belirlemek için bu mağazaya bağlı Omnigo hesabınızı doğrulayın.</p>':switchAccount?'<p>Bu oturumun site yönetimi yetkisi yok. Yetkili hesabınızla devam edin.</p>':'<p>Omnigo hesabınızla devam edin.</p>')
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
 if(session.siteOnlyCustomer){
  form.elements.password.closest('label').hidden=true;
  button.hidden=true;
  verify.hidden=true;
 }else if(session.customer){email.hidden=true;verify.textContent='Müşteri hesabını doğrula';}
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
 root.innerHTML='<section class="management-signin"><h1>E-posta koduyla site şifresini belirle</h1><p>Doğrulama kodu '+esc(challenge.email)+' adresine gönderilmek üzere sıraya alındı.</p><form method="post" novalidate><label>6 haneli doğrulama kodu<input name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="32" required></label><label>Yeni site şifresi<input name="password" type="password" autocomplete="new-password" maxlength="128" required></label><p role="status"></p><button type="submit">Site şifresini kaydet</button><button type="button" data-resend>Yeni kod gönder</button><button type="button" data-back>Geri dön</button></form></section>';
 const form=root.querySelector('form'),submit=form.querySelector('[type="submit"]'),back=form.querySelector('[data-back]');
 const feedback=form.querySelector('[role="status"]'),resend=form.querySelector('[data-resend]');
 const busy=value=>{submit.disabled=value;back.disabled=value;resend.disabled=value;};
 back.addEventListener('click',showSiteSetup);
 resend.addEventListener('click',async()=>{
  if(Date.now()<challenge.resendAt*1000){feedback.textContent='Yeni kod isteyebilmek için son gönderimden itibaren bir dakika bekleyin.';return;}
  busy(true);
  try{
   challenge=await session.session('setup/request','POST',{});
   form.elements.code.value='';
   feedback.textContent='Yeni kod gönderim sırasına alındı. Son gelen e-postadaki kodu kullanın.';
   form.elements.code.focus();
  }catch(error){feedback.textContent=error.message;}
  finally{busy(false);}
 });
 form.addEventListener('submit',async event=>{
  event.preventDefault();
  const code=form.elements.code.value.replace(/\s/g,'');
  const password=form.elements.password.value;
  if(Date.now()>=challenge.expiresAt*1000){feedback.textContent='Kodun süresi doldu. Yeni kod gönderin.';return;}
  if(!/^\d{6}$/.test(code)){feedback.textContent='E-postadaki 6 haneli kodu girin.';form.elements.code.focus();return;}
  if([...password.trim()].length<12||!/[\p{P}\p{S}]/u.test(password)||new TextEncoder().encode(password).length>128){
   feedback.textContent='Yeni site şifresi en az 12 karakter ve bir özel karakter içermeli, 128 baytı aşmamalı.';
   form.elements.password.focus();return;
  }
  busy(true);
  try{
   await session.session('setup/verify','POST',{challenge:challenge.challenge,code,password});
   form.reset();
   location.reload();
  }catch(error){feedback.textContent=error.message;}
  finally{busy(false);}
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
  const editor=id=>link('/website-builder.html?'+scope+'&area='+id,websiteEditorAreas[id].title);
  const group=(title,items)=>'<section><h2>'+title+'</h2><ul class="management-grid">'+items.map(item=>'<li>'+item+'</li>').join('')+'</ul></section>';
  root.innerHTML='<p>'+(session.customer?'Site yönetimi':'Omnigo · E-Ticaret Sitesi')+'</p><h1>'+brand+'</h1><p>Taslak '+esc(data.version)+(data.publishedVersion?' · Yayında '+esc(data.publishedVersion):' · Henüz yayımlanmadı')+'</p>'
   +group('Satışlar',[link(orders,'Site siparişleri'),link(returns,'İptal ve iadeler'),link(reportsHref,'Satış raporu')])
   +group('Katalog ve içerik',[editor('catalog'),editor('pages')])
   +group('Tasarım',[editor('home'),editor('appearance'),editor('menu')])
   +(session.customer?'':group('Ayarlar',[editor('settings')]));
  mountMainWarehouse(root,data);
 }
}

function mountMainWarehouse(home,project){
 const valid=result=>result?.company===company&&result.key===site&&Array.isArray(result.mainWarehouse?.rows);
 if(!valid(project))return;
 const box=document.createElement('details');
 box.setAttribute('data-main-warehouse','');
 box.innerHTML='<summary><b>Paraşüt Ana Depo</b><span data-counts></span><small data-time></small></summary>'
  +'<div data-body><div data-tools><input type="search" aria-label="Ana depoda ara" placeholder="Ürün adı veya kodu">'
  +'<select aria-label="Kart durumu"><option value="active">Aktif kartlar</option><option value="">Tüm kartlar</option><option value="archived">Arşivde</option><option value="review">İnceleme gerekenler</option></select>'
  +'<button type="button" data-reload>Yenile</button></div>'
  +'<div role="status"></div><div class="shop-scroll" tabindex="0" role="region" aria-label="Paraşüt ana depo kartları">'
  +'<table aria-label="Paraşüt ana depo kartları"><thead><tr><th scope="col">Ürün kodu</th><th scope="col">Ürün adı</th><th scope="col">Ana Depo adedi</th><th scope="col">Kart durumu</th></tr></thead><tbody></tbody></table></div>'
  +'<nav aria-label="Ana depo sayfaları"><button type="button" data-prev>Önceki</button><span></span><button type="button" data-next>Sonraki</button></nav></div>';
 const find=selector=>box.querySelector(selector);
 const search=find('input'),filter=find('select'),reload=find('[data-reload]'),prev=find('[data-prev]'),next=find('[data-next]');
 const table=find('tbody'),scroll=find('.shop-scroll'),status=find('[role=status]');
 const size=20;
 const amount=new Intl.NumberFormat('tr-TR',{maximumFractionDigits:20});
 const stamp=new Intl.DateTimeFormat('tr-TR',{timeZone:'Europe/Istanbul',day:'2-digit',month:'2-digit',year:'numeric',hour:'2-digit',minute:'2-digit'});
 const normalize=value=>String(value).trim().toLocaleLowerCase('tr-TR').normalize('NFD').replace(/\p{M}/gu,'').replaceAll('ı','i');
 let page=1,warehouse,filtered=[],disposed=false,revision=0;
 function paint(keepPosition=false){
  const top=keepPosition?scroll.scrollTop:0;
  const pages=Math.max(1,Math.ceil(filtered.length/size));
  page=Math.max(1,Math.min(page,pages));
  const start=(page-1)*size;
  table.innerHTML=filtered.slice(start,start+size).map(row=>{
   const raw=warehouse.current===true&&Number.isFinite(row.quantity)?amount.format(row.quantity):'Doğrulanamadı';
   const state=(row.archived?'Arşivde':'Aktif')+(row.review?' · İnceleme gerekli':'');
   return '<tr><td>'+esc(row.sku||'—')+'</td><td>'+esc(row.name||'—')+'</td><td>'+raw+'</td><td>'+state+'</td></tr>';
  }).join('')||'<tr><td colspan="4">Gösterilecek kart yok.</td></tr>';
  scroll.scrollTop=top;
  prev.disabled=page===1;
  next.disabled=page===pages;
  find('nav span').textContent=page+' / '+pages;
  status.textContent=amount.format(filtered.length)+' kart'+(warehouse.current===true?'':' · Stok miktarları doğrulanamadı.');
 }
 function apply(reset){
  if(reset)page=1;
  if(!warehouse)return;
  const term=normalize(search.value);
  filtered=warehouse.rows.filter(row=>{
   const matches=!filter.value||(filter.value==='active'?!row.archived:row[filter.value]===true);
   return matches&&(!term||normalize([row.sku,row.name].join(' ')).includes(term));
  });
  paint(!reset);
 }
 function update(value){
  warehouse=value;
  const total=value.rows.length,archive=value.rows.filter(row=>row.archived).length;
  find('[data-counts]').textContent=amount.format(total)+' kart · '+amount.format(total-archive)+' aktif · '+amount.format(archive)+' arşivde';
  const time=Date.parse(value.checkedAt);
  find('[data-time]').textContent='Son okuma '+(Number.isFinite(time)?stamp.format(time):'doğrulanamadı');
  if(box.open)apply(false);
 }
 function clearRows(){
  warehouse=null;
  filtered=[];
  table.replaceChildren();
  prev.disabled=next.disabled=true;
  find('nav span').textContent='';
 }
 function remove(){
  disposed=true;
  clearRows();
  box.remove();
  clearInterval(timer);
  document.removeEventListener('visibilitychange',visibility);
  window.removeEventListener('pageshow',restore);
  window.removeEventListener('web-signed-out',remove);
 }
 async function refresh(fresh=false){
  if(disposed||(!fresh&&reload.disabled))return;
  const cycle=++revision;
  if(fresh){
   clearRows();
   find('[data-counts]').textContent='Güncelleniyor…';
   find('[data-time]').textContent='';
   status.textContent='Ana Depo kartları okunuyor…';
  }
  reload.disabled=true;
  box.setAttribute('aria-busy','true');
  try{
   const result=await session.request('/websites?'+scope);
   if(disposed||cycle!==revision)return;
   if(!valid(result)){remove();return;}
   update(result.mainWarehouse);
  }catch(error){
   if(disposed||cycle!==revision)return;
   if([401,403,404].includes(error?.status)){remove();return;}
   if(warehouse)update({...warehouse,current:false});
   else{
    find('[data-counts]').textContent='Okuma tamamlanamadı';
    status.textContent='Ana Depo kartları alınamadı. Yeniden deneyin.';
   }
  }finally{
   if(cycle===revision){
    reload.disabled=false;
    box.removeAttribute('aria-busy');
   }
  }
 }
 function visible(){return box.isConnected&&box.open&&!document.hidden;}
 function restore(event){if(event.persisted&&box.isConnected)void refresh(true);}
 function visibility(){if(visible())void refresh(true);}
 if('adoptedStyleSheets' in document&&typeof CSSStyleSheet.prototype.replaceSync==='function'){
  const sheet=new CSSStyleSheet();
  sheet.replaceSync([
   '[data-main-warehouse]{min-width:0;margin:1rem 0;border:1px solid var(--og-border,#d7b87355);border-radius:14px;background:#1a283a;box-shadow:var(--og-shadow);color:#e7edf4}',
   '.og-console [data-main-warehouse]{background:#fff;color:var(--og-ink)}',
   'main [data-main-warehouse] summary{display:flex;align-items:center;flex-wrap:wrap;gap:5px 18px;cursor:pointer;list-style:none;padding:14px 18px;border-radius:13px;font-size:13px;color:inherit;font-weight:500}',
   'main [data-main-warehouse] summary::-webkit-details-marker{display:none}',
   'main [data-main-warehouse] summary b{font-size:16px;line-height:1.3;border-left:3px solid #c9a56a;padding-left:10px}',
   'main [data-main-warehouse] summary small{font-size:11px;margin-left:auto}',
   'main [data-main-warehouse] summary:after{content:"";display:block;width:7px;height:7px;border-right:2px solid #ba914f;border-bottom:2px solid #ba914f;transform:rotate(45deg);margin-left:0}',
   'main [data-main-warehouse][open] summary:after{transform:rotate(225deg)}',
   'main [data-main-warehouse] summary:is(:hover,:focus-visible){outline:1px solid #c9a56a;outline-offset:-1px}',
   '[data-main-warehouse] [data-body]{padding:0 14px 14px}',
   '[data-main-warehouse] [data-tools],[data-main-warehouse] nav{display:flex;gap:10px;align-items:center;flex-wrap:wrap}',
   '[data-main-warehouse] [data-tools]{padding-top:12px}',
   '[data-main-warehouse] [data-tools] :is(input,select){font:inherit;font-size:16px;min-width:0;max-width:100%;padding:9px 12px;border-radius:9px;color:inherit;background:inherit;border:1px solid #365879}',
   '[data-main-warehouse] input{flex:1 1 240px}',
   '[data-main-warehouse] select{flex:0 1 auto}',
   '[data-main-warehouse] [role=status]{padding:8px 0;font-size:13px}',
   '[data-main-warehouse] .shop-scroll{overflow:auto;max-height:min(52vh,26rem);border-radius:10px;margin-bottom:12px}',
   '[data-main-warehouse] table{border-collapse:collapse;table-layout:fixed;width:100%;text-align:left;min-width:54rem}',
   'main [data-main-warehouse] .shop-scroll :is(th,td){font-size:13px;padding:10px 12px;border-bottom:1px solid var(--og-border,#365879);overflow-wrap:anywhere}',
   'main [data-main-warehouse] .shop-scroll th{position:sticky;top:0;background:#102f55;font-size:12px}',
   '[data-main-warehouse] th:is(:first-child,:nth-child(3)){width:19%}[data-main-warehouse] th:nth-child(4){width:27%}',
   '[data-main-warehouse] :is(th,td):nth-child(3){text-align:right;font-variant-numeric:tabular-nums}',
   '[data-main-warehouse] nav{justify-content:center;font-variant-numeric:tabular-nums}',
   '[data-main-warehouse] button:disabled{cursor:default;opacity:.6}',
   '@media(max-width:1024px),(hover:none) and (pointer:coarse){main [data-main-warehouse] summary small{font-size:12px}main [data-main-warehouse] .shop-scroll td{font-size:14px}main [data-main-warehouse] .shop-scroll th{font-size:13px}}',
   '@media(max-width:1100px){main details[data-main-warehouse] summary{display:grid;grid-template-columns:minmax(0,1fr) auto}main [data-main-warehouse] summary small,main [data-main-warehouse] summary span{grid-column:1;margin:0}main [data-main-warehouse] summary:after{grid-area:1/2}main [data-main-warehouse] input{flex-basis:100%}main [data-main-warehouse] select{flex:1 1 0}}'
  ].join('\n'));
  document.adoptedStyleSheets=[...document.adoptedStyleSheets,sheet];
 }
 update(project.mainWarehouse);
 home.insertBefore(box,home.querySelector('#catalog-audit')||home.querySelector('section+section'));
 search.addEventListener('input',()=>apply(true));
 filter.addEventListener('change',()=>apply(true));
 prev.addEventListener('click',()=>{page--;paint();});
 next.addEventListener('click',()=>{page++;paint();});
 reload.addEventListener('click',()=>void refresh());
 box.addEventListener('toggle',()=>{
  if(box.open)void refresh(true);
  else clearRows();
 });
 const timer=window.setInterval(()=>{if(visible())void refresh();},55000);
 document.addEventListener('visibilitychange',visibility);
 window.addEventListener('pageshow',restore);
 window.addEventListener('web-signed-out',remove);
 return ()=>refresh(true);
}

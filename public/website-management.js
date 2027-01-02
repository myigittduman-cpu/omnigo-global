const loadingState=message=>'<p role="status">'+esc(message)+'</p>';
const contentError=message=>'<p role="alert">'+esc(message)+'</p>';
import {websiteSession,panelRequest,storeEntry,storeLabel,fiestaPanelTarget} from './website-session.js';
import {escapeWebsite as esc,websiteMoney} from './website-format.js';
import {catalogAudit,websiteLoginHref,websiteManagementHref,websiteScope} from './website-management-links.js';
import {siteDirectory} from './website-directory.js?v=og-ops4';

const params=new URL(location.href).searchParams;
const rawCompany=params.get('company'),company=Number(rawCompany),site=params.get('site');
const scope=websiteScope(company,site);
const hub=websiteManagementHref(company,site);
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
  const labels={paid:'Tahsil edilen',awaiting_card:'PayTR bekliyor',awaiting_transfer:'Havale bekleyen',due_on_delivery:'Teslimatta ödeme bekleyen',cancelled:'İptal edilen',returned:'İade stoğa alınan'};
  panel.innerHTML='<dl class="management-grid">'+Object.entries(labels).map(([status,label])=>{
   const total=report.statuses[status]??{count:0,totalCents:0};
   return '<div><dt>'+esc(label)+'</dt><dd>'+esc(websiteMoney(total.totalCents))+'</dd><dd>'+total.count+' sipariş</dd></div>';
  }).join('')+'</dl><p>Son okuma '+esc(new Date().toLocaleTimeString('tr-TR'))+'</p>';
 }catch(error){panel.textContent=error.message;}
}

const store=params.get('store');
const storeQuery=storeLabel(store)?'?store='+store:'';
let entry=storeEntry(store);
const next=store==='fiesta'?fiestaPanelTarget(params.get('next'),location.origin):null;
const common=rawCompany===null&&site===null;
function shopLogin(){
 const shop=storeLabel(store);
 const icon=path=>'<svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="'+path+'"/></svg>';
 const eye=icon('M2 12Q12 -3 22 12Q12 27 2 12Z M15 12a3 3 0 1 0-6 0 3 3 0 0 0 6 0');
 const hiddenEye=icon('M3 3l18 18M9 5.5Q16 3 22 12l-3 3.5M5 8l-3 4q6 9 14 6M10 10a3 3 0 0 0 4 4');
 const waves=Array.from({length:26},(_,i)=>'<path d="M-20 '+(476+i*6)+' C250 '+(868+i*1.8)+' 460 '+(376+i*8)+' 780 '+(573+i*5)+' C1050 '+(740+i*2)+' 1180 '+(891+i*1.5)+' 1460 '+(470+i*7)+'"/>').join('');
 document.title=(shop?shop+' · ':'')+'Site yönetimine giriş · Omnigo Global';
 root.innerHTML=`<div class="og-entry">
 <svg class="og-waves" aria-hidden="true" viewBox="0 0 1440 850" preserveAspectRatio="none" fill="none" stroke="url(#thread)" stroke-width="1.12"><defs><linearGradient id="thread"><stop stop-color="#6c9dda" stop-opacity=".36"/><stop offset=".38" stop-color="#edc47a" stop-opacity=".55"/><stop offset=".69" stop-color="#c5a25f" stop-opacity=".12"/><stop offset="1" stop-color="#7cbaf9" stop-opacity=".54"/></linearGradient></defs>${waves}</svg>
 <div class="og-entry-inner">
 <div class="og-emblem"><img src="/assets/omnigo-logo.png" alt="Omnigo Global E-Ticaret Danışmanlığı" width="300" height="169" fetchpriority="high"></div>
 <section class="management-signin shop-login" aria-labelledby="entry-title">
 <div class="og-eyebrow">Site yönetimi</div>
 <h1 id="entry-title">${esc(shop||'Mağaza girişi')}</h1>
 <p>Yönetim paneline giriş yapın.</p>
 <form method="post">
 <div><label for="og-identity">E-posta veya kullanıcı adı</label>
 <div class="og-input">${icon('M16 8a4 4 0 1 1-8 0 4 4 0 0 1 8 0M4 21v-2a6 6 0 0 1 6-6h4a6 6 0 0 1 6 6v2')}<input id="og-identity" name="identifier" placeholder="E-posta veya kullanıcı adı" maxlength="200" required autocomplete="username" autocapitalize="none" spellcheck="false"></div></div>
 <div><label for="og-password">Şifre</label>
 <div class="og-input">${icon('M7 10V7a5 5 0 0 1 10 0v3M6 10h12a2 2 0 0 1 2 2v7a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2v-7a2 2 0 0 1 2-2M12 14v3')}<input id="og-password" type="password" name="password" required maxlength="128" autocomplete="current-password" placeholder="Şifreniz">
 <button type="button" data-show-secret aria-label="Şifreyi göster" title="Şifreyi göster" aria-controls="og-password">${eye}</button></div></div>
 <p role="alert"></p>
 <button class="og-submit" type="submit"><span>Giriş yap</span>${icon('M4 12h16m-6-6 6 6-6 6')}</button>
 </form></section></div>
 <button type="button" class="og-motion" aria-label="Arka plan hareketini duraklat" title="Arka plan hareketini duraklat">${icon('M9 6v12M15 6v12')}</button><footer>© ${new Date().getFullYear()} Omnigo Global</footer></div>`;
 const motion=root.querySelector('.og-motion');
 motion.onclick=()=>{
  const paused=motion.closest('.og-entry').classList.toggle('og-paused');
  motion.title=paused?'Arka plan hareketini başlat':'Arka plan hareketini duraklat';
  motion.setAttribute('aria-label',motion.title);
  motion.innerHTML=icon(paused?'M7 5l11 7-11 7Z':'M9 6v12M15 6v12');
 };
 const form=root.querySelector('form'),secret=form.elements.password,toggle=form.querySelector('[data-show-secret]');
 function reveal(show){
  secret.type=show?'text':'password';
  toggle.title=show?'Şifreyi gizle':'Şifreyi göster';
  toggle.setAttribute('aria-label',toggle.title);
  toggle.innerHTML=show?hiddenEye:eye;
 }
 toggle.onclick=()=>reveal(secret.type==='password');
 form.addEventListener('submit',async event=>{
  event.preventDefault();
  const button=form.querySelector('[type=submit]'),feedback=form.querySelector('[role=alert]');
  if(button.disabled)return;
  button.disabled=true;toggle.disabled=true;feedback.textContent='';
  button.querySelector('span').textContent='Giriş yapılıyor…';
  try{
   await panelRequest('login'+storeQuery,'POST',{identifier:form.elements.identifier.value.trim(),password:secret.value});
   form.reset();location.replace(next||entry);
  }catch(error){
   feedback.textContent=error.message;secret.value='';reveal(false);
   button.disabled=false;toggle.disabled=false;button.querySelector('span').textContent='Giriş yap';secret.focus();
  }
 });
}


async function showProjectList(){
 const me=await panelRequest('me'+storeQuery);
 entry=storeEntry(me.store);
 const {items}=await panelRequest('manage?company='+me.company);
 const nextKey=next?new URL(next,location.origin).searchParams.get('site'):null;
 if(next&&me.store==='fiesta'&&me.company===4&&items.some(item=>item.key===nextKey)){
  location.replace(next);return;
 }
 const url=key=>'/website-management.html?company='+me.company+'&site='+key+'&panel=1';
 if(items.length===1)document.querySelector('[data-management-back]').href=url(items[0].key);
  if(items.length===1&&!params.has('list')){location.replace(url(items[0].key));return;}
 root.innerHTML='<h1>Web sitelerim</h1><ul class="management-grid">'+items.map(item=>'<li>'+link(url(item.key),item.brand||'İsimsiz site')+'</li>').join('')+'</ul>'
  +'<button type="button" data-new>Yeni site taslağı oluştur</button> <button type="button" data-end>Çıkış yap</button><p role="alert"></p>';
 root.addEventListener('click',async event=>{
  const button=event.target.closest('button');if(!button||button.disabled)return;
  button.disabled=true;
  try{
   if(button.hasAttribute('data-new')){
    const item=await panelRequest('manage?company='+me.company,'POST',{});
    location.assign(url(item.key));
   }else if(button.hasAttribute('data-end')){await panelRequest('logout','POST',{});location.replace(entry);}
  }catch(error){root.querySelector('[role=alert]').textContent=error.message;button.disabled=false;}
 });
}

try{
 if(common&&store!==null&&!storeQuery)throw Error('Mağaza bağlantısını kontrol edin.');
 if(common)await showProjectList();
 else await showSite();
}catch(error){
 if(error.panelLogin)location.replace(error.panelLogin);
 else if(common&&error.status===401)shopLogin();
 else if(common&&error.status===403)root.textContent='Site yönetimi için yetkili olduğunuz mağazanın bağlantısını açın.';
 else if(params.get('panel')==='1'&&[401,403].includes(error.status))location.replace(entry);
 else if(!common&&[401,403].includes(error.status))showManagementLogin(error.status===403);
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
   const {api,setCsrf}=await import('./api.js');
   let result=separate?await session.session('login','POST',credentials):await api('/login','POST',credentials);
   form.elements.password.value='';
   if(result.mfaRequired){
    form.hidden=true;
    const request=separate?(path,method,data)=>session.session(path.replace('/login/',''),method,data):api;
    const {completeAdminMfa}=await import('./admin-mfa.js');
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
 root.innerHTML='<section class="management-signin"><h1>Site şifresini oluştur</h1><p>Web siteniz için ayrı bir şifre belirleyin.</p><form method="post"><label>Yeni site şifresi<input name="password" type="password" autocomplete="new-password" minlength="12" maxlength="128" required></label><p role="status"></p><button type="submit">Site şifresini kaydet</button><button type="button" data-verify-email>E-posta doğrulama kodu gönder</button><button type="button" data-verify-operator>Omnigo yönetici hesabını doğrula</button></form></section>';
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
   const {api,setCsrf}=await import('./api.js');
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
 const homeLink=document.querySelector('[data-management-back]');
 homeLink.href=hub;
 homeLink.setAttribute('aria-label','Omnigo Global · Ana menü');
 homeLink.title='Ana menü';
 session=await websiteSession(company);
 if(session.panel)entry=session.entry;
 if(!session.panel&&params.has('desk'))(await import('./api.js')).setCsrf((await session.me()).csrf);
 const data=await session.request('/websites?'+scope);

 const nav=document.querySelector('[data-management-nav]');
 nav.innerHTML=link(hub,'Site yönetimi')+link(orders,'Siparişler')+link(returns,'İptal ve iadeler')+link(reportsHref,'Satış raporu');
 if(session.required){
  const logout=document.createElement('button');
  logout.type='button';
  logout.textContent=session.panel?'Çıkış yap':'Site oturumunu kapat';
  nav.append(logout);
  logout.addEventListener('click',async()=>{
   if(document.querySelector('[data-desk-dirty]')&&!confirm('Kaydedilmemiş değişiklikler silinecek. Çıkış yapılsın mı?'))return;
   logout.disabled=true;
   try{
    if(!session.panel)(await import('./api.js')).setCsrf((await session.me()).csrf);
    await session.session('logout','POST',{});window.dispatchEvent(new Event('web-signed-out'));
    location.replace(session.panel?entry:hub);
   }catch(error){
    if(error.status===401){location.replace(session.panel?entry:hub);return;}
    logout.textContent=error.message;
    logout.disabled=false;
   }
  });
 }
 const brand=esc(data.site.brand||'İsimsiz site');
 renderWorkspace(data,brand);
}

function renderWorkspace(data,brand){
 const rows=catalogAudit(data.site,data.media||{});
 const menu=siteDirectory(company,site,session.customer&&!session.panel);
 let section=menu.flatMap(group=>group.sections).find(item=>item.key===params.get('section'));
 const links=menu.map(({label,sections})=>
  '<details><summary>'+esc(label)+'</summary>'+sections.map(item=>'<a href="'+esc(item.url)+'" data-terms="'+esc(item.items.map(action=>action.title).join(' '))+'" '+(item===section?'aria-current="page"':'')+'>'+esc(item.name)+'</a>').join('')+'</details>'
 ).join('');
 const status=data.publishedVersion?'Yayında · '+esc(data.publishedVersion):'Henüz yayımlanmadı';
 root.innerHTML=`<div class="shop-workspace"><aside aria-label="Mağaza işlemleri"><input type="search" aria-label="Menüde ara" placeholder="Menüde ara · Ctrl K">${links}</aside>
 <section class="shop-body"><h1>${brand}</h1><p>Taslak ${esc(data.version)} · ${status}</p>
 <div data-sales-overview>${loadingState('Site siparişleri okunuyor…')}</div>
 <ul class="management-grid">${[['Ürün',rows.length],['Kategori',data.site.shop.categories.length],['Kontrol gereken ürün',rows.filter(row=>row.issues.length).length]].map(([title,count])=>'<li>'+title+'<strong>'+count+'</strong></li>').join('')}</ul>
 <h2 id="catalog-audit">Katalog kontrolü</h2>
 <div class="shop-filters"><input type="search" aria-label="Katalogda ara" placeholder="Ürün adı, kod veya kategori"><label><input type="checkbox"> Yalnız eksikler</label></div>
 <p role="status"></p><div class="shop-scroll" tabindex="0" aria-label="Taslak ürünler"><table><thead><tr><th>Ürün</th><th>Kod</th><th>Kategori</th><th>Fiyat</th><th>Kontrol</th></tr></thead><tbody></tbody></table></div>
 <nav aria-label="Ürün sayfaları"></nav></section></div>`;
 const menuSearch=root.querySelector('aside input');
 const search=root.querySelector('.shop-filters [type=search]'),missing=root.querySelector('[type=checkbox]');
 const pager=root.querySelector('nav'),body=root.querySelector('tbody');
 const normalize=value=>String(value).toLocaleLowerCase('tr-TR').replaceAll('ı','i');
 const groups=[...root.querySelectorAll('aside details')];
 const openDefault=group=>!!group.querySelector('[aria-current]')||(!section&&group===groups[0]&&!matchMedia('(max-width:800px)').matches);
 for(const group of groups)group.open=openDefault(group);
 menuSearch.addEventListener('input',()=>{
  const term=normalize(menuSearch.value.trim());
  for(const group of groups){
   const match=normalize(group.querySelector('summary').textContent).includes(term);
   for(const row of group.querySelectorAll('a'))row.hidden=!match&&!normalize(row.textContent+' '+row.dataset.terms).includes(term);
   group.hidden=!group.querySelector('a:not([hidden])');
   group.open=!!term||openDefault(group);
  }
 });
 document.addEventListener('keydown',event=>{
  if((event.ctrlKey||event.metaKey)&&event.key.toLowerCase()==='k'){event.preventDefault();menuSearch.focus();}
 });
 const choose=attachNavigation({root,menu,menuSearch,hub,brand,site,company,section,scope,data});
 const main=root.querySelector('.shop-body');
 function openSection(main,section,tool=null){
  document.title=section.name+' · '+data.site.brand;
  const action=section.items.find(item=>item.href&&item.id==='desk-'+tool);
  if(action){
   document.title=action.title+' · '+data.site.brand;
   main.innerHTML='<p>'+link(hub,data.site.brand)+' / '+link(section.url,section.name)+'</p><h1>'+esc(action.title)+'</h1><section class="desk">'+loadingState('Kayıtlar okunuyor…')+'</section>';
   const box=main.querySelector('.desk');
   import('./website-desk.js?v=og-count1').then(({mountDesk})=>mountDesk({box,tool,data,scope,session,hub,section})).catch(error=>{box.innerHTML=contentError(error.message);});
   return;
  }
  const unavailable=title=>{
   if(title==='Toplu SMS Gönderimi')return 'SMS gönderimi kapalı';
   if(title.startsWith('Kredi Kartı'))return 'Sanal POS bağlı değil';
   if(title==='Yöneticiler'||title==='Kullanıcı Yetki Grupları')return 'Tek mağaza hesabı';
   if(title.startsWith('AI ')||title.startsWith('Yapay Zeka'))return 'Yapay zekâ servisi bağlı değil';
   return 'Servis bağlantısı kurulmadı';
  };
  const cards=section.items.map(item=>item.href?'<a href="'+esc(item.href)+'">'+actionIcon(item)+'<b>'+esc(item.title)+'</b>'+(item.id?.startsWith('desk-service')?'<small>Kurulum taslağı</small>':'')+'<span aria-hidden="true">→</span></a>':'<div aria-disabled="true">'+esc(item.title)+'<small>'+esc(unavailable(item.title))+'</small></div>');
  main.innerHTML='<p>'+link(hub,data.site.brand||'Ana sayfa')+' / '+esc(menu.find(g=>g.sections.includes(section)).label)+'</p><h1>'+esc(section.name)+'</h1>'+groupActions(section,cards);
  return;
 }
 const selectSection=selected=>{section=selected;choose(selected);};
 if(keepWorkspace({data,menu,home:main,openSection,selectSection,initHome}))return;
 if(section)return openSection(main,section,params.get('desk'));
 if(params.has('report'))return void shopReport(main,params.get('report'));
 initHome();
 void showOverview(main.querySelector('[data-sales-overview]'));
 function initHome(){
 function paint(page=1){
  const term=normalize(search.value.trim());
  const filtered=rows.filter(({item,category,issues})=>(!missing.checked||issues.length)&&normalize([item.title,item.sku,category].join(' ')).includes(term));
  root.querySelector('.shop-filters + [role=status]').textContent=filtered.length+' ürün bulundu';
  body.innerHTML=filtered.slice((page-1)*20,page*20).map(({item,category,issues})=>
   '<tr><td>'+link('/website-builder.html?'+scope+'&area=products#item-'+item.key,item.title||'Ürünü düzenle')+'</td><td>'+esc(item.sku||'—')+'</td><td>'+esc(category)+'</td><td>'+esc(websiteMoney(item.priceCents))+'</td><td>'+esc(issues.join(', ')||'Tam')+'</td></tr>'
  ).join('');
  pager.innerHTML=Array.from({length:Math.ceil(filtered.length/20)},(_,i)=>'<button type="button" '+(page===i+1?'aria-current="page"':'')+'>'+(i+1)+'</button>').join('');
 }
 search.addEventListener('input',()=>paint());
 missing.addEventListener('change',()=>paint());
 pager.addEventListener('click',event=>{
  if(event.target.tagName!=='BUTTON')return;
  paint(Number(event.target.textContent));
  pager.querySelector('[aria-current]')?.focus({preventScroll:true});
  root.querySelector('#catalog-audit').scrollIntoView();
 });
 paint();
 return mountMainWarehouse(main,data);
 }
}

async function shopReport(panel,type,page=0){
 const titles={finance:'Finansal satış raporu',returnChart:'İptal ve iadeler',pending:'Sonuçlanmamış siparişler',customers:'Sipariş veren müşteriler',items:'Ürün bazlı satışlar',cities:'Şehir bazlı siparişler',allOrders:'Detaylı sipariş raporu',chart:'Satış ve iade dağılımı'};
 if(!Object.hasOwn(titles,type)){panel.innerHTML=link(hub,'Site yönetimine dön');return;}
 panel.innerHTML='<h1>'+esc(titles[type])+'</h1><div data-table>'+loadingState('Rapor hazırlanıyor…')+'</div>';
 const box=panel.querySelector('[data-table]');
 const labels={awaiting_card:'PayTR bekliyor',awaiting_transfer:'Havale bekliyor',due_on_delivery:'Kapıda ödeme',paid:'Ödendi',cancelled:'İptal',returned:'İade'};
 try{
  const path='/websites/orders?'+scope;
  if(['chart','returnChart','finance'].includes(type)){
   const {statuses}=await session.request(path+'&summary=1');
   if(type==='finance'){
    const {reportTable}=await import('./website-desk.js?v=og-count1');
    reportTable(box,{head:['Durum','Sipariş sayısı','Tutar (TL)'],rows:Object.entries(labels).map(([key,label])=>[label,statuses[key]?.count||0,((statuses[key]?.totalCents||0)/100).toFixed(2)]),note:'Tüm dönemler · Ödendi satırı tahsil edildi olarak kaydedilen aktif siparişleri gösterir. İade kaydı banka geri ödemesini doğrulamaz.'});
    return;
   }
   if(type==='returnChart')for(const key of ['paid','awaiting_transfer','awaiting_card','due_on_delivery'])delete labels[key];
   const max=Math.max(1,...Object.keys(labels).map(key=>statuses[key]?.count||0));
   box.innerHTML=Object.entries(labels).map(([key,label])=>{
    const row=statuses[key]||{count:0,totalCents:0};
    return '<p>'+esc(label)+' · '+esc(row.count)+' sipariş · '+esc(websiteMoney(row.totalCents))+'</p><meter aria-label="'+esc(label)+'" value="'+esc(row.count)+'" max="'+esc(max)+'"></meter>';
   }).join('');
   return;
  }
  const {rows,more,truncated}=await session.request(path+'&breakdown='+type+'&page='+page);
  const detail=['pending','allOrders'].includes(type);
  const headings=detail?['Sipariş','Tarih','Durum','Tutar']:[type==='items'?'Ürün':type==='customers'?'Müşteri':'Şehir',type==='customers'?'E-posta':type==='items'?'Ürün kodu':'',type==='items'?'Adet':'Sipariş','Tutar'];
  const render=offset=>{
   const visible=rows.slice(offset,offset+20);
   const lines=visible.map(row=>{
    const values=detail?[link(orders+'&order='+row.key,row.reference),esc(new Date(row.created).toLocaleString('tr-TR',{timeZone:'Europe/Istanbul'})),esc(labels[row.status]||row.status)]:[esc(row.label),esc(row.code),esc(row.count)];
    values.push(esc(websiteMoney(row.totalCents)));
    return '<tr>'+values.map((v,i)=>headings[i]?'<td>'+v+'</td>':'').join('')+'</tr>';
   }).join('');
   box.innerHTML=(detail?'':'<p>'+(truncated?'Son 500 sipariş gösteriliyor. ':'')+'İptal ve iadeler hariç.</p>')+(lines?'<div class="shop-scroll" tabindex="0"><table><thead><tr>'+headings.filter(Boolean).map(v=>'<th>'+v+'</th>').join('')+'</tr></thead><tbody>'+lines+'</tbody></table></div>':'<p>Kayıt bulunamadı.</p>')+
    '<nav><button type="button" '+(!(page||offset)?'disabled':'')+'>Önceki</button><span>'+(page+offset/20+1)+'</span><button type="button" '+(!(more||offset+20<rows.length)?'disabled':'')+'>Sonraki</button></nav>';
   box.querySelectorAll('button').forEach((button,i)=>button.addEventListener('click',()=>detail?shopReport(panel,type,page+(i?1:-1)):render(offset+(i?20:-20))));
  };
  render(0);
 }catch(error){box.innerHTML=contentError(error.message);}
}

async function showOverview(panel){
 try{
  const {totals,recent}=await session.request('/websites/orders?'+scope+'&summary=dashboard');
  if(!totals||!Array.isArray(recent)){panel.innerHTML=link(reportsHref,'Satış raporuna git');return;}
  totals.paid={count:totals.total.count-totals.pending.count,totalCents:totals.total.totalCents-totals.pending.totalCents};
  const titles={paid:'Tahsil edildi',pending:'Ödeme bekleyen',today:'Bugünkü siparişler',month:'Bu ayki siparişler',total:'Toplam sipariş tutarı'};
  const labels={paid:'Tahsil edildi',awaiting_card:'PayTR bekliyor',awaiting_transfer:'Havale bekliyor',due_on_delivery:'Kapıda ödeme',returned:'İade',cancelled:'İptal'};
  const cards=Object.entries(titles).map(([key,label])=>
   '<li>'+label+'<strong>'+esc(websiteMoney(totals[key].totalCents))+'</strong>'+esc(totals[key].count)+' sipariş</li>'
  ).join('');
  const lines=recent.map(row=>'<tr><td>'+link(orders+'&order='+row.key,row.reference)+'</td><td>'+esc(new Date(row.created).toLocaleDateString('tr-TR',{timeZone:'Europe/Istanbul'}))+'</td><td>'+esc(labels[row.status]||row.status)+'</td><td>'+esc(websiteMoney(row.totalCents))+'</td></tr>').join('');
  panel.innerHTML='<ul class="management-grid">'+cards+'</ul><p>Sipariş tutarları ödeme bekleyenleri içerir. İptal ve iadeler hariçtir.</p><h2>Son siparişler</h2>'+
   (lines?'<div class="shop-scroll" tabindex="0" aria-label="Son siparişler"><table><thead><tr><th>Sipariş</th><th>Tarih</th><th>Durum</th><th>Tutar</th></tr></thead><tbody>'+lines+'</tbody></table></div>':'<p>Henüz sipariş yok.</p>')+link(orders,'Tüm siparişler');
 }catch(error){panel.innerHTML=contentError(error.message);}
}

function attachNavigation({root,menu,menuSearch,hub,brand,site,company,section,scope,data}){
 const bar=document.querySelector('body>header');
 const workspace=root.querySelector('.shop-workspace');
 const side=workspace.querySelector('aside');
 const main=workspace.querySelector('.shop-body');
 const labels=['M4 4h2l2 12h12l2-9H7M10 20h1m7 0h1','M3 6l9-4 9 4-9 5zM3 11l9 5 9-5M3 16l9 5 9-5','M3 3h18v16H3zM3 8h18M9 8v11','M3 4h18v14H8l-5 4zM7 9h10M7 13h6','M4 19V9m7 10V4m7 15v-7M2 21h20','M12 3l8 3v6q0 5-8 9-8-4-8-9V6zM9 12l2 2 4-4'];
 const svg=d=>`<svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linejoin="round" stroke-linecap="round"><path d="${d}"/></svg>`;
 const brandLink=bar.querySelector('[data-management-back]');
 brandLink.innerHTML='<img class="og-brand-logo" src="/assets/omnigo-logo.png" width="96" height="54" alt="Omnigo Global"><span>Site yönetimi</span>';
 bar.classList.add('og-head');
 document.body.classList.add('og-console');
 const box=document.createElement('div');
 box.className='og-search';
 box.innerHTML=svg('M17 10a7 7 0 1 1-14 0 7 7 0 0 1 14 0M15 15l6 6')+'<kbd>Ctrl K</kbd><div class="og-results" hidden></div>';
 box.prepend(menuSearch);
 menuSearch.placeholder='Ürün, menü veya ayar ara';
 menuSearch.setAttribute('aria-label','Ürün, menü veya ayar ara');
 brandLink.after(box);
 const nav=bar.querySelector('nav');
 nav.querySelector('a')?.remove();
 const menuButton=document.createElement('button');
 menuButton.type='button';menuButton.className='og-toggle';menuButton.innerHTML=svg('M3 5h18M3 12h18M3 19h18');
 menuButton.setAttribute('aria-label','Panel menüsü');
 bar.prepend(menuButton);
 function setMenuOpen(expanded){
  workspace.classList.toggle('og-visible',expanded);
  menuButton.setAttribute('aria-expanded',String(expanded));
 }
 setMenuOpen(false);
 menuButton.onclick=()=>setMenuOpen(!workspace.classList.contains('og-visible'));
 matchMedia('(max-width:880px)').addEventListener('change',()=>setMenuOpen(false));
 side.insertAdjacentHTML('afterbegin',`<a class="og-home" href="${esc(hub)}">${svg('M3 10l9-8 9 8v11h-6v-7H9v7H3z')}Ana sayfa</a>`);
 const rail=document.createElement('div');rail.className='og-pins';
 main.before(rail);
 const cacheKey='og.website.pins.v1.'+company+'.'+site;
 const allowed=new Map(menu.flatMap(group=>group.sections.map(row=>[row.key,row])));
 let pins=[];
 try{pins=JSON.parse(localStorage.getItem(cacheKey)||'[]').filter(k=>allowed.has(k)).slice(0,8);}catch{pins=[];}
 const draw=()=>{
  rail.innerHTML='<b>Hızlı erişim</b>'+(pins.length?pins.map(k=>link(allowed.get(k).url,allowed.get(k).name)).join(''):'<span>Menüdeki yıldızla sık kullandığınız sayfaları buraya ekleyin.</span>')+'<strong>'+brand+'</strong>';
  for(const b of side.querySelectorAll('[data-pin]')){
   const on=pins.includes(b.dataset.pin);
   b.textContent=on?'★':'☆';b.setAttribute('aria-pressed',String(on));
  }
 };
 for(const [i,group] of side.querySelectorAll('details').entries()){
  group.querySelector('summary').insertAdjacentHTML('afterbegin',svg(labels[i%labels.length]));
  for(const [j,a] of group.querySelectorAll('a').entries()){
   const item=menu[i].sections[j];
   const row=document.createElement('div');row.className='og-row';
   a.before(row);row.append(a);
   const star=document.createElement('button');
   star.type='button';star.dataset.pin=item.key;
   star.title=star.ariaLabel=item.name+' · Hızlı erişim';
   star.onclick=()=>{
    if(pins.includes(item.key))pins=pins.filter(key=>key!==item.key);
    else if(pins.length<8)pins.push(item.key);
    else{rail.querySelector('b').textContent='En fazla 8 kısayol';return;}
    try{localStorage.setItem(cacheKey,JSON.stringify(pins));}catch{star.title='Yalnızca bu sayfa açıkken saklanır.';}
    draw();
   };
   row.append(star);
  }
 }
 draw();
 const normalize=v=>v.toLocaleLowerCase('tr-TR').normalize('NFD').replace(/\p{M}/gu,'').replaceAll('ı','i');
 const index=[...allowed.values()].flatMap(r=>[{title:r.name,href:r.url},...r.items.filter(item=>item.href)]);
 if(index.some(row=>row.id==='products'))for(const p of data.site.catalog||[]){
  index.push({title:p.title+' · '+p.sku,href:'/website-builder.html?'+scope+'&area=products#item-'+encodeURIComponent(p.key)});
 }
 const list=box.querySelector('.og-results');
 const entries=index.map(row=>({...row,term:normalize(row.title)}));
 function clearSearch(){
  list.hidden=true;
  if(!menuSearch.value)return;
  menuSearch.value='';
  menuSearch.dispatchEvent(new Event('input',{bubbles:true}));
 }
 function search(){
  const q=normalize(menuSearch.value.trim());
  if(!q){list.hidden=true;return;}
  const hits=entries.filter(row=>row.term.includes(q)).slice(0,9);
  list.innerHTML=hits.map(row=>link(row.href,row.title)).join('')||'<p>Sonuç bulunamadı.</p>';
  list.hidden=false;
 }
 menuSearch.addEventListener('input',search);
 menuSearch.addEventListener('focus',search);
 box.addEventListener('keydown',event=>{
  if(list.hidden||event.isComposing)return;
  if(event.key==='Enter'&&event.target===menuSearch){event.preventDefault();list.querySelector('a')?.click();}
  if(event.key!=='ArrowDown'&&event.key!=='ArrowUp')return;
  const links=[...list.querySelectorAll('a')];
  if(!links.length)return;
  event.preventDefault();
  const pos=links.indexOf(event.target);
  const next=event.key==='ArrowDown'?pos+1:pos===-1?links.length-1:pos-1;
  (links[next]||menuSearch).focus();
 });
 box.addEventListener('focusout',event=>{if(!box.contains(event.relatedTarget))clearSearch();});
 document.addEventListener('keydown',event=>{
  if(event.key==='Escape'&&!event.isComposing){
   if(box.contains(event.target)){clearSearch();menuSearch.focus();}
   if(workspace.classList.contains('og-visible')){setMenuOpen(false);menuButton.focus();}
  }
 });
 document.addEventListener('click',event=>{
  if(!box.contains(event.target))clearSearch();
  if(!side.contains(event.target)&&!menuButton.contains(event.target))setMenuOpen(false);
 });
 const highlight=selected=>{
  setMenuOpen(false);
  clearSearch();
  const groups=side.querySelectorAll('details');
  let active;
  for(const a of side.querySelectorAll('.og-row a')){
   if(selected&&a.getAttribute('href')===selected.url){
    a.setAttribute('aria-current','page');active=a;
    a.closest('details').open=true;
   }else a.removeAttribute('aria-current');
  }
  if(!active&&!Array.from(groups).some(g=>g.open)&&groups[0]&&!matchMedia('(max-width:880px)').matches)groups[0].open=true;
  if(active&&side.clientHeight){
   const bounds=side.getBoundingClientRect(),row=active.getBoundingClientRect();
   if(row.top<bounds.top||row.bottom>bounds.bottom)side.scrollTop+=row.top-bounds.top-40;
  }
 };
 highlight(section);
 return highlight;
}

function actionIcon(item){
 const paths={
  orders:'M5 3h14v18l-3-2-4 2-4-2-3 2z M9 8h6M9 12h4',
  box:'M12 2 2 7v10l10 5 10-5V7z M2 7l10 5 10-5M12 12v10M7 4.5l10 5',
  grid:'M3 3h7v7H3zM14 3h7v7h-7zM3 14h7v7H3zM14 14h7v7h-7z',
  chart:'M4 4v16h16M8 16v-4M13 16V7M18 16v-6',
  card:'M2 5h20v14H2zM2 10h20M6 15h4',
  user:'M16 8a4 4 0 1 1-8 0 4 4 0 0 1 8 0M4 21a8 7 0 0 1 16 0',
  tag:'M3 3h9l9 9-9 9-9-9zM8 8h.1',
  globe:'M22 12a10 10 0 1 1-20 0 10 10 0 0 1 20 0M2 12h20M12 2q-9 10 0 20 9-10 0-20',
  image:'M3 4h18v16H3zM3 17l6-6 5 5 3-3 4 4M14 9h.1',
  tool:'M3 6h3m4 0h11M3 12h11m4 0h3M3 18h5m4 0h9M6 4h4v4H6zM14 10h4v4h-4zM8 16h4v4H8z',
  mail:'M2 5h20v14H2zM2 6l10 8L22 6',
  file:'M5 2h10l4 4v16H5zM14 2v5h5M9 12h6M9 16h6',
  swap:'M3 7h17l-4-4M21 17H4l4 4',
  star:'M12 2l2.8 6.5 7 .9-5.1 4.9L18 21l-6-3.4L6 21l1.3-6.7-5.1-4.9 7-.9z',
  chat:'M3 4h18v13H9l-6 4zM7 9h10M7 13h6',
  clock:'M22 12a10 10 0 1 1-20 0 10 10 0 0 1 20 0M12 6v6l4 2',
  search:'M17 10a7 7 0 1 1-14 0 7 7 0 0 1 14 0M15 15l6 6',
  cart:'M2 4h3l3 12h11l3-9H6M9 20h1m7 0h1',
  lock:'M5 10h14v11H5zM8 10V7a4 4 0 1 1 8 0v3M12 14v3'
 };
 const title=item.title.toLocaleLowerCase('tr-TR');
 const kind=[['swap',/sıralama|iade|yönlendirme|kurla/],['search',/arama|tespiti|kontrol/],['clock',/geçmiş|bekleyen|sonuçlanma/],['chart',/rapor|analiz|ölçüm|dönüşüm|ziyaretçi/],['star',/favori|yorum|puan/],['cart',/sepet|satış/],['card',/ödeme|kredi|banka|pos/],['orders',/sipariş|fatura/],['chat',/talep|bildirim|whatsapp|telegram|sms/],['mail',/mail|posta/],['lock',/yetki|giriş|çerez|kara liste/],['user',/müşteri|üye|bayi|yönetici/],['tag',/indirim|promosyon|kupon|fiyat|marka/],['image',/görsel|video|banner|slider|fotoğraf|logo|story/],['file',/sayfa|excel|xml|blog|dosya|yazı|kayıt/],['globe',/google|site|sosyal|reklam|bölge|alan adı/],['tool',/özellik|ayar|özel|şablon|tasarım|tema|filtre/],['box',/ürün|stok|kargo/]].find(([,pattern])=>pattern.test(title))?.[0]||'grid';
 return '<i aria-hidden="true"><svg viewBox="0 0 24 24" width="21" height="21" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round"><path d="'+paths[kind]+'"/></svg></i>';
}

function groupActions(section,cards){
 const groups={
  '0-0':[['Sipariş takibi',3],['Sipariş oluşturma',2],['Ödemeler',2]],
  '0-1':[['İadeler',2],['Talepler ve sepetler',3]],
  '0-2':[['Müşteri kayıtları',4],['Bayi yönetimi',4],['Aboneler ve iletişim',2]],
  '0-3':[['Promosyonlar ve reklamlar',3],['Sepet ve ürün koşulları',5],['Ödeme yöntemine göre indirim',3]],
  '0-4':[['Tahsilat ve banka ayarları',3]],
  '1-0':[['Ürün listesi ve kontrol',3],['Varyantlar ve özellikler',3],['Satış seçenekleri',2],['Yorum ve video',2]],
  '1-1':[['Kategori ve marka',2],['Koleksiyonlar ve dosyalar',3]],
  '1-2':[['Veri aktarımı',3],['Toplu güncelleme',4]],
  '1-3':[['Sayfalar ve yönlendirmeler',3],['Blog',2]],
  '2-0':[['Sayfa düzeni',2],['Görsel ve video',4],['İçerik bileşenleri',4],['Karşılaştırma ve filtreler',2]],
  '2-1':[['Üst ve alt alanlar',3],['Duyuru pencereleri',2],['Arama ve hata sayfaları',2]],
  '2-2':[['Mağaza navigasyonu',3]],'2-3':[['Tema ve marka',2],['Özel kodlar',1]],
  '3-0':[['Reklam yönetimi',3],['Mağaza ve değerlendirmeler',2],['Dönüşüm ve ziyaretçi ölçümü',6]],
  '3-1':[['Site içi otomasyon',1],['Yapay zekâ',2],['Veri akışı',1]],
  '3-2':[['Sipariş ve üyelik',3],['E-posta ve bildirimler',3],['İzin yönetimi',2]],
  '3-3':[['Arama ve içerik',4],['Dizin ve bağlantılar',3],['Site performansı ve sunucu',3]],
  '3-4':[['Teslimat',2],['İl ve bölge',2],['Para birimi ve kur',2]],
  '4-0':[['Satış ve ciro',4],['Dağılım ve iadeler',3]],
  '4-1':[['Ürünler ve stok',3],['Müşteri ilgisi',5]],
  '4-2':[['Kampanya performansı',2],['Trafik ve reklam',4]],
  '4-3':[['Müşteri ve ziyaretçi',2],['Arama ve içerik',3]],
  '5-0':[['Yönetici ve yetkiler',2],['Geçmiş kayıtlar',2]],
  '5-1':[['Site ayarları',3],['Mağaza ve firma bilgileri',3]]
 };
 const layout=groups[section.key];
 if(!layout||layout.reduce((n,row)=>n+row[1],0)!==cards.length)return '<div class="web-actions">'+cards.join('')+'</div>';
 let offset=0;
 return layout.map(([title,count])=>{
  const list=cards.slice(offset,offset+count);offset+=count;
  return '<h2 class="og-group">'+esc(title)+'</h2><div class="web-actions">'+list.join('')+'</div>';
 }).join('');
}

// Only handle links from this authorized directory. Editing tools keep their own document lifecycle.
function keepWorkspace({data,menu,home,openSection,selectSection,initHome}){
 const key=value=>{
  const url=new URL(value,location.href);
  url.searchParams.sort();
  return url.href;
 };
 const destinations=new Map([[key(hub),{}],[key(hub+'#catalog-audit'),{audit:true}],[key(reportsHref),{sales:true}]]);
 for(const group of menu)for(const section of group.sections){
  destinations.set(key(section.url),{section});
  for(const item of section.items){
   if(!item.href)continue;
   const url=new URL(item.href,location.href);
   if(url.pathname==='/website-management.html'&&url.searchParams.has('report')){
    destinations.set(key(url),{report:url.searchParams.get('report')});
   }
  }
 }
 const initial=destinations.get(key(location.href));
 if(!initial)return false;
 let current=home,timer=0,initialized=false,activePath='';
 let homeRefresh=null,refreshWarehouse;
 const openSales=panel=>{
  panel.innerHTML='<p>'+esc(data.site.brand)+'</p><h1>Site satış raporu</h1><p>Bu siteye ait tüm siparişler. Ekran açıkken 30 saniyede bir yenilenir.</p><button type="button">Yenile</button><section data-report aria-live="polite"></section>';
  const refresh=panel.querySelector('button'),report=panel.querySelector('[data-report]');
  const reload=async()=>{refresh.disabled=true;try{await loadReport(report);}finally{refresh.disabled=false;}};
  refresh.addEventListener('click',reload);
  timer=window.setInterval(()=>{if(!document.hidden&&!refresh.disabled)void reload();},30000);
  void reload();
 };
 function present(target,first=false,historyChange=false){
  if(timer){clearInterval(timer);timer=0;}
  activePath=key(location.href);
  const next=target.section||target.sales||target.report?home.cloneNode(false):home;
  next.className='shop-body';
  if(target.section)openSection(next,target.section);
  else if(target.sales)openSales(next);
  else if(target.report)void shopReport(next,target.report);
  if(next!==current)current.replaceWith(next);
  current=next;
  if(next===home){
   if(!initialized){refreshWarehouse=initHome();initialized=true;}
   if(!first)void refreshWarehouse?.();
   if(!homeRefresh)homeRefresh=showOverview(home.querySelector('[data-sales-overview]')).finally(()=>{homeRefresh=null;});
  }
  selectSection(target.section);
  const heading=next.querySelector('h1');
  document.title=(next===home?'Site yönetimi':heading?.textContent||'Site yönetimi')+' · '+data.site.brand;
  if(!first){
   if(!historyChange)window.scrollTo({top:0,behavior:'instant'});
   if(!matchMedia('(prefers-reduced-motion: reduce)').matches){
    next.animate?.([{opacity:.72},{opacity:1}],{duration:160,easing:'cubic-bezier(.22,.7,.25,1)'});
   }
   if(heading){heading.tabIndex=-1;heading.focus({preventScroll:true});}
  }
  if(target.audit)home.querySelector('#catalog-audit')?.scrollIntoView({block:'start'});
 }
 document.addEventListener('click',event=>{
  if(event.defaultPrevented||event.button!==0||event.ctrlKey||event.metaKey||event.shiftKey||event.altKey)return;
  const anchor=event.target.closest('a[href]');
  if(!anchor||anchor.hasAttribute('download')||anchor.target&&anchor.target!=='_self')return;
  const address=key(anchor.href),target=destinations.get(address);
  if(!target||document.querySelector('[data-desk-dirty],dialog[open]'))return;
  event.preventDefault();
  if(activePath===address){
   selectSection(target.section);
   if(target.audit)home.querySelector('#catalog-audit')?.scrollIntoView();
   else window.scrollTo({top:0,behavior:'instant'});
   return;
  }
  try{
   history.pushState(null,'',anchor.href);
   present(target);
  }catch{location.assign(anchor.href);}
 });
 window.addEventListener('popstate',()=>{
  const next=destinations.get(key(location.href));
  if(!next){location.reload();return;}
  present(next,false,true);
 });
 present(initial,true);
 return true;
}

function mountMainWarehouse(home,project){
 if(company!==4||site!=='911adc486e89d8de30d32593c3d41066')return;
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
 const columns=[['name','Ürün/hizmet ismi'],['sku','Ürün/hizmet kodu'],['barcode','Barkod'],['vat','KDV oranı'],['purchase','Alış fiyatı'],['purchaseUnit','Alış döviz'],['sale','Satış fiyatı'],['saleUnit','Satış döviz'],['group','Ürün/hizmet grubu'],['depot','Depo'],['unit','Birim'],['quantity','Stok miktarı']];
 const titles=find('thead tr'),defaultTitles=titles.innerHTML;
 const priceFormat=new Intl.NumberFormat('tr-TR',{minimumFractionDigits:2,maximumFractionDigits:8});
 const priceTitles=['Alış','Satış','Fiesta Web'];
 const fullTitles=['Ürün','Grup','Depo','Stok',...priceTitles];
 let compact=false;
 const editor=document.createElement('dialog');
 editor.setAttribute('aria-label','Paraşüt kartını güncelle');
 editor.innerHTML='<form><h3>Kartı düzenle</h3><p></p><label>Alan <select required></select></label><label>Yeni değer <input required maxlength="180"></label><div role="status"></div><button type="button">Vazgeç</button> <button type="submit">Paraşüt’e kaydet</button></form>';
 box.append(editor);
 const form=editor.querySelector('form'),field=editor.querySelector('select'),value=editor.querySelector('input'),message=editor.querySelector('[role=status]');
 let editing=null;
 form.querySelector('button').onclick=()=>editor.close();
 field.onchange=()=>{value.value=editing?.[field.value]??'';message.textContent='';};
 table.addEventListener('click',e=>{
  const btn=e.target.closest('button[data-row]');if(!btn||editor.open)return;
  editing=filtered[Number(btn.dataset.row)];if(!editing?.editable)return;
  field.replaceChildren(...columns.filter(([k])=>k!=='depot'&&(k!=='quantity'||(editing.depotId&&editing.quantity!==null))).map(([k,v])=>new Option(v,k)));
  form.querySelector('p').textContent=editing.name+' · ANA DEPO';
  field.onchange();editor.showModal();
 });
 form.onsubmit=async e=>{
  e.preventDefault();
  if(!editing||form.hasAttribute('aria-busy'))return;
  let v=value.value.trim(),f=field.value;
  if(['quantity','vat','purchase','sale'].includes(f)){
   v=v.replace(',','.');if(!/^\d{1,7}(?:\.\d{1,8})?$/.test(v)||(['quantity','vat'].includes(f)&&!Number.isInteger(Number(v)))){message.textContent='Geçerli bir değer girin.';return;}
   v=Number(v);
  }
  if(f==='group'){
   const options=new Set(warehouse.rows.filter(r=>r.groupId&&normalize(r.group)===normalize(v)).map(r=>r.groupId));
   if(options.size!==1){message.textContent='Listede bulunan bir grup adı girin.';return;}
   v=[...options][0];f='groupId';
  }
  if(String(v)===String(editing[f]??'')){message.textContent='Değer değişmedi.';return;}
  form.setAttribute('aria-busy','true');for(const control of form.elements)control.disabled=true;
  try{
   const result=await session.request('/websites?'+scope+'&catalogEdit=1','PATCH',{ref:editing.ref,depot:editing.depotId,field:f,value:v,revision:editing.revision});
   if(result?.verified!==true)throw Error('Kayıt doğrulanamadı.');
   editor.close();await refresh(true);status.textContent='Paraşüt kaydı doğrulandı. Kartlar eşitlemede yenilenecek.';
  }catch(error){message.textContent=error.message||'Değeri kontrol edin.';}
  finally{form.removeAttribute('aria-busy');for(const control of form.elements)control.disabled=false;}
 };
 editor.oncancel=e=>{if(form.hasAttribute('aria-busy'))e.preventDefault();};
 function configure(data){
  box.classList.toggle('depot-list',!!data?.multi);
  if(!data?.multi){titles.innerHTML=defaultTitles;return;}
  search.placeholder='Ürün, kod, barkod veya grup';search.setAttribute('aria-label',search.placeholder);
  compact=scroll.getBoundingClientRect().width<780;
  box.classList.toggle('compact-depot',compact);
  titles.innerHTML=(compact?priceTitles:fullTitles).map(label=>'<th scope="col">'+esc(label)+'</th>').join('');
 }
 function priceCell(raw,currency,override=false){
  if(raw==null||String(raw).trim()===''||!Number.isFinite(Number(raw)))return '<td class="depot-price">—</td>';
  const unit=['TRY','TRL'].includes(currency)?'TL':currency;
  return '<td class="depot-price">'+esc(priceFormat.format(Number(raw)))+'<small>'+esc(unit||'')+
   (override?' · <strong>Özel</strong>':'')+'</small></td>';
 }
 function depotRow(row,index){
  const name=esc(row.name||'—');
  const title=row.editable?'<button type="button" data-row="'+index+'">'+name+'</button>':name;
  const codes=[row.sku,row.barcode].filter(Boolean).map(esc).join(' · ');
  const product=title+(codes?'<small>'+codes+'</small>':'');
  const group=esc(row.group||'—'),tax=row.vat==null?'':'KDV %'+esc(row.vat);
  const stock=warehouse.current===true&&Number.isFinite(row.quantity)?amount.format(row.quantity):'—';
  const unit=esc(row.unit||'');
  const web=Number.isSafeInteger(row.webPriceCents)&&row.webPriceCents>=0?row.webPriceCents/100:null;
  const prices=priceCell(row.purchase,row.purchaseUnit)+priceCell(row.sale,row.saleUnit)+priceCell(web,'TL',row.webOverride===true);
  if(compact){
   const info=[group,tax,'ANA DEPO',stock+' '+unit].filter(Boolean).join(' · ');
   return '<tr class="depot-meta"><td colspan="3">'+product+'<small>'+info+'</small></td></tr><tr>'+prices+'</tr>';
  }
  return '<tr><td>'+product+'</td><td>'+group+'<small>'+tax+'</small></td><td>ANA DEPO</td><td>'+stock+
   '<small>'+unit+'</small></td>'+prices+'</tr>';
 }
 const layout=typeof ResizeObserver==='function'?new ResizeObserver(()=>{
  if(!disposed&&box.open&&warehouse?.multi&&scroll.clientWidth>0&&compact!==(scroll.getBoundingClientRect().width<780)){
   configure(warehouse);paint(true);
  }
 }):null;
 layout?.observe(scroll);
 function paint(keepPosition=false){
  const top=keepPosition?scroll.scrollTop:0;
  const pages=Math.max(1,Math.ceil(filtered.length/size));
  page=Math.max(1,Math.min(page,pages));
  const start=(page-1)*size;
  table.innerHTML=filtered.slice(start,start+size).map((row,idx)=>{
   if(warehouse.multi)return depotRow(row,start+idx);
   const raw=warehouse.current===true&&Number.isFinite(row.quantity)?amount.format(row.quantity):'Doğrulanamadı';
   const state=(row.archived?'Arşivde':'Aktif')+(row.review?' · İnceleme gerekli':'');
   return '<tr><td>'+esc(row.sku||'—')+'</td><td>'+esc(row.name||'—')+'</td><td>'+raw+'</td><td>'+state+'</td></tr>';
  }).join('')||'<tr><td colspan="'+titles.cells.length+'">Gösterilecek kart yok.</td></tr>';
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
   return matches&&(!term||normalize([row.sku,row.name,row.barcode,row.group].join(' ')).includes(term));
  });
  paint(!reset);
 }
 function update(value){
  warehouse=value;configure(value);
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
  layout?.disconnect();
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
   'main [data-main-warehouse].depot-list .shop-scroll table :is(th,td){width:auto;white-space:normal;text-align:left;vertical-align:middle;line-height:1.4;padding:9px 7px}',
   'main [data-main-warehouse].depot-list th{color:#fff;z-index:1}',
   'main [data-main-warehouse].depot-list:not(.compact-depot) th:first-child{width:26%}',
   'main [data-main-warehouse].depot-list:not(.compact-depot) th:nth-child(2){width:14%}',
   'main [data-main-warehouse].depot-list:not(.compact-depot) th:nth-child(3){width:11%}',
   'main [data-main-warehouse].depot-list:not(.compact-depot) th:nth-child(4){width:8%}',
   'main [data-main-warehouse].depot-list table :is(th:nth-last-child(-n+3),td.depot-price){text-align:right;font-variant-numeric:tabular-nums}',
   'main [data-main-warehouse].depot-list td small{display:block;font-size:11px;font-weight:400;margin-top:2px;opacity:.85}',
   'main [data-main-warehouse].depot-list .shop-scroll .depot-meta td{border-bottom:none;padding-bottom:2px}',
   'main [data-main-warehouse].depot-list td.depot-price strong{color:var(--og-gold,#f2d89c)}',
   '.og-console main [data-main-warehouse].depot-list td.depot-price strong{color:#78561b}',
   'main [data-main-warehouse].depot-list [data-row]{max-width:100%;white-space:normal;overflow-wrap:anywhere;color:inherit;font:inherit;text-align:left;background:none;border:none;padding:0;text-decoration:underline;text-underline-offset:3px}',
   'main [data-main-warehouse] dialog{width:min(92vw,30rem);background:#102f55;color:white;border:1px solid #d7b873;border-radius:14px;padding:22px;overflow-wrap:anywhere}main [data-main-warehouse] dialog label{display:grid;gap:6px;margin-block:14px}main [data-main-warehouse] dialog :is(input,select){color:#06172e;background:white;font-size:16px;padding:8px;border-radius:6px;min-width:0;max-width:100%}',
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
   'main [data-main-warehouse] .shop-scroll table{border-collapse:collapse;table-layout:fixed;width:100%;text-align:left;min-width:0}',
   'main [data-main-warehouse] .shop-scroll :is(th,td){font-size:13px;padding:10px 12px;border-bottom:1px solid var(--og-border,#365879);overflow-wrap:anywhere}',
   'main [data-main-warehouse] .shop-scroll th{position:sticky;top:0;background:#102f55;font-size:12px}',
   '[data-main-warehouse] th:is(:first-child,:nth-child(3)){width:19%}[data-main-warehouse] th:nth-child(4){width:27%}',
   '[data-main-warehouse] :is(th,td):nth-child(3){text-align:right;font-variant-numeric:tabular-nums}',
   '[data-main-warehouse] nav{justify-content:center;font-variant-numeric:tabular-nums}',
   '[data-main-warehouse] button:disabled{cursor:default;opacity:.6}',
   '@media(max-width:1024px),(hover:none) and (pointer:coarse){main [data-main-warehouse] summary small,main [data-main-warehouse].depot-list table td small{font-size:12px}main [data-main-warehouse] .shop-scroll td{font-size:14px}main [data-main-warehouse] .shop-scroll th{font-size:13px}}',
   '@media(max-width:480px){main [data-main-warehouse] [data-body]{padding:0 7px 10px}main [data-main-warehouse].depot-list .shop-scroll table :is(th,td){padding:8px 4px}main [data-main-warehouse] [data-tools] select{min-width:0}main [data-main-warehouse] nav button{padding-inline:10px}main [data-main-warehouse] summary{padding:12px}}',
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

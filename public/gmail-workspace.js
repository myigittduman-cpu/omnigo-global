import {api} from './api.js';
import {confirmAction} from './action-confirmation.js';
import {loadingState} from './content-state.js';
import {copyTableText} from './table-copy-button.js';
import {esc,openDialog} from './ui.js';
import {sameWorkspace,workspaceToken} from './workspace-context.js';

const folders=[['inbox','Gelen kutusu'],['sent','Gönderilenler'],['starred','Yıldızlı'],['all','Tüm postalar'],['trash','Çöp kutusu']];
const envelope='<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></svg>';
export const gmailButton='<button type="button" class="workspace-gmail-button" data-open-gmail aria-label="E-posta" title="E-posta">'+envelope+'</button>';

export const gmailVisible=state=>!state.demo&&!globalThis.document?.getElementById('storeReviewNotice')&&!state.user?.websiteOnly&&['admin','client'].includes(state.user?.role);

export async function openGmail(state){
 if(!gmailVisible(state))return;
 const admin=state.user.role==='admin';
 if(!document.querySelector('link[href="/gmail-workspace.css"]')){
  const link=document.createElement('link');
  link.rel='stylesheet';link.href='/gmail-workspace.css';document.head.append(link);
 }
 const scope=workspaceToken(state),controller=new AbortController();
 const dialog=openDialog('E-posta','<div class="gmail-workspace" data-gmail>'+loadingState('E-posta hazırlanıyor…')+'</div>',{className:'gmail-workspace-dialog'});
 const root=dialog.querySelector('[data-gmail]');
 const active=()=>dialog.open&&root.isConnected&&sameWorkspace(state,scope)&&!controller.signal.aborted;
 dialog.addEventListener('close',()=>controller.abort(),{once:true});
 let mailbox=admin?'shared':'personal',personalAvailable=false;
 const call=(path,method='GET',body,query={})=>api('/gmail/'+path+'?'+new URLSearchParams({mailbox,...query}),method,body,{signal:controller.signal});
 const switcher=()=>admin&&personalAvailable?'<nav class="gmail-folders" aria-label="Posta kutuları">'+[['shared','Omnigo ortak posta kutusu'],['personal','Kişisel posta kutusu']].map(([id,label])=>'<button type="button" class="btn" data-mailbox="'+id+'" aria-pressed="'+(mailbox===id)+'">'+label+'</button>').join('')+'</nav>':'';
 let account=null,folder='inbox',search='',pages=[''],pageIndex=0,nextPage='',selected=null,replyId=null,busy=false,authUrl='';
 const formDirty=()=>[...root.querySelectorAll('[data-gmail-compose] :is(input,textarea)')].some(input=>input.value!==input.defaultValue);
 const allowLeave=()=>!formDirty()||confirmAction('Yazdığınız e-postadan çıkılsın mı?',{approveLabel:'Vazgeç'});
 const message=(value,error=false)=>{
  if(!active())return;
  const notice=root.querySelector('[data-mail-note]');
  if(notice){notice.textContent=value;notice.toggleAttribute('data-error',error);}
  else root.innerHTML='<p role="alert">'+esc(value)+'</p><button type="button" class="btn" data-mail="status">Tekrar dene</button>';
 };
 let setupStatus={};
 const setup=status=>{
  setupStatus=status;
  const {available,configuredEmail}=status;
  const actions=authUrl
   ?'<a class="btn primary" href="'+esc(authUrl)+'" target="_blank" rel="noopener noreferrer">Google’da yetkilendir</a>'+
    '<button class="btn" type="button" data-mail="status">Bağlantıyı kontrol et</button>'
   :available?'<button class="btn primary" type="button" data-mail="authorize">Gmail hesabını bağla</button>':'';
  root.innerHTML=switcher()+'<section class="gmail-setup" aria-label="Gmail bağlantısı">'+
   '<div class="gmail-setup-identity"><span class="gmail-setup-icon">'+envelope+'</span><div>'+
   '<h3>'+esc(configuredEmail||'Posta kutusu')+'</h3>'+
   '<p>'+(available?'Posta kutunuzu Google üzerinden Omnigo’ya bağlayın.':'Posta kutunuzu Omnigo yöneticisi Ayarlar üzerinden tanımlayabilir.')+'</p></div></div>'+
   (actions?'<div class="gmail-setup-actions">'+actions+'</div>':'')+
   (authUrl?'<button class="gmail-copy-link" type="button" data-mail="copy-link">Yetkilendirme bağlantısını kopyala</button>':'')+
   '<p class="gmail-note" data-mail-note role="status"></p></section>';
 };
 const chrome=()=>{
  root.innerHTML=switcher()+'<div class="gmail-account-bar"><strong>'+esc(account)+'</strong><div class="gmail-actions">'+
   '<button type="button" class="btn primary" data-mail="compose">Yeni e-posta</button><button type="button" class="btn" data-mail="reload">Yenile</button>'+(mailbox==='personal'?'<button type="button" class="btn" data-mail="disconnect">Bağlantıyı kes</button>':'')+'</div></div>'+
   '<form class="gmail-search" data-gmail-search><label>E-postalarda ara<input type="search" name="q" maxlength="160" value="'+esc(search)+'"></label>'+
   '<button type="submit" class="btn">Ara</button></form><nav class="gmail-folders" aria-label="Posta klasörleri">'+
   folders.map(([id,label])=>'<button type="button" class="btn" data-folder="'+id+'" aria-pressed="'+(folder===id)+'">'+label+'</button>').join('')+
   '</nav><p class="gmail-note" data-mail-note role="status"></p><div class="gmail-message-area" data-messages></div>';
 };
 const area=()=>root.querySelector('[data-messages]');
 const loadList=async()=>{
  selected=null;
  chrome();
  area().innerHTML=loadingState('Postalar yükleniyor…');
  const data=await call('list','GET',undefined,{folder,q:search,page:pages[pageIndex]});
  if(!active())return;
  nextPage=data.nextPage||'';
  area().innerHTML=(data.items.length?'<ul class="gmail-list">'+data.items.map(item=>
   '<li><button type="button" data-thread="'+esc(item.id)+'"><strong>'+esc(item.subject||item.snippet||'(Konu yok)')+'</strong>'+
   '<span>'+esc(item.from||item.snippet)+'</span><small>'+esc(item.date)+'</small></button></li>').join('')+'</ul>':
   '<p class="gmail-empty">Bu klasörde e-posta bulunamadı.</p>')+
   '<nav class="gmail-pages" aria-label="Posta sayfaları"><button type="button" class="btn" data-mail="previous" '+(pageIndex===0?'disabled':'')+'>Önceki</button>'+
   '<button type="button" class="btn" data-mail="next" '+(!nextPage?'disabled':'')+'>Sonraki</button></nav>';
 };
 const loadStatus=async()=>{
  const status=await call('status');
  if(!active())return;
  account=status.email;
  personalAvailable=Boolean(status.personalAvailable);
  if(account){authUrl='';await loadList();}
  else setup(status);
 };
 const compose=reply=>{
  replyId=reply?.messageId??null;
  area().innerHTML='<form class="gmail-compose form-grid" data-gmail-compose>'+
   (reply?'<p>'+esc('Yanıt · '+(reply.from||''))+'</p>':'<label>Kime<input name="to" type="email" required maxlength="254"></label><label>Konu<input name="subject" maxlength="250"></label>')+
   '<label>Mesaj<textarea name="body" required rows="8" maxlength="14000"></textarea></label><div class="gmail-actions">'+
   '<button class="btn primary" type="submit">Gönder</button><button class="btn" type="button" data-mail="back">Vazgeç</button></div></form>';
  area().querySelector('input,textarea')?.focus();
 };
 const thread=async id=>{
  const data=await call('thread','GET',undefined,{id});
  if(!active())return;
  selected=data;const labels=new Set(data.messages.flatMap(item=>item.labels));
  const controls=labels.has('TRASH')?[['restore','Geri yükle']]:[
   ['reply','Yanıtla'],[labels.has('UNREAD')?'read':'unread',labels.has('UNREAD')?'Okundu':'Okunmadı'],
   [labels.has('STARRED')?'unstar':'star',labels.has('STARRED')?'Yıldızı kaldır':'Yıldızla'],['archive','Arşivle'],['trash','Çöpe taşı']
  ];
  area().innerHTML='<div class="gmail-actions"><button class="btn" type="button" data-mail="back">Listeye dön</button>'+
   controls.map(([action,label])=>'<button class="btn" type="button" data-mail="'+action+'">'+label+'</button>').join('')+'</div>'+
   '<div class="gmail-thread">'+data.messages.map(item=>'<article><header><h3>'+esc(item.subject||'(Konu yok)')+'</h3>'+
   '<p>'+esc(item.from)+'</p><small>'+esc(item.date)+'</small></header><p class="gmail-message-body">'+esc(item.body||'')+'</p></article>').join('')+'</div>';
 };
 async function run(action){
  if(busy||!active())return;
  busy=true;
  try{await action();}
  catch(error){if(active()&&error.name!=='AbortError'){
   if(error.status===409&&account&&!root.querySelector('[data-gmail-compose]')&&/yetkilendirin/.test(error.message))setup({available:true,configuredEmail:account});
   message(error.message,true);
  }}
  finally{busy=false;}
 }
 root.addEventListener('click',event=>{
  const button=event.target.closest('button');
  if(!button||button.disabled)return;
  const action=button.dataset.mail;
  if(!action&&!button.dataset.folder&&!button.dataset.thread&&!button.dataset.mailbox)return;
  void run(async()=>{
   if(!await allowLeave()||!active())return;
   if(button.dataset.mailbox&&button.dataset.mailbox!==mailbox){
    mailbox=button.dataset.mailbox;folder='inbox';search='';pages=[''];pageIndex=0;selected=null;authUrl='';await loadStatus();return;
   }
   if(button.dataset.folder){folder=button.dataset.folder;pages=[''];pageIndex=0;await loadList();return;}
   if(button.dataset.thread){await thread(button.dataset.thread);return;}
   if(action==='status'){await loadStatus();return;}
   if(action==='authorize'){
    authUrl=(await call('authorize','POST',{})).url;
    const url=new URL(authUrl);
    if(url.origin!=='https://accounts.google.com'||url.pathname!=='/o/oauth2/v2/auth')throw new Error('Google bağlantı adresi doğrulanamadı.');
    setup(setupStatus);
    message('Google onayından sonra bağlantıyı kontrol edin.');
    if(window.__OMNIGO_DESKTOP__){
     try{await window.__OMNIGO_OPEN_WORKSPACE_LOGIN__(url.href);}catch{}
    }
    return;
   }
   if(action==='copy-link'){await copyTableText(authUrl);message('Bağlantı kopyalandı. Tarayıcıda açabilirsiniz.');return;}
   if(action==='compose'){selected=null;compose(null);return;}
   if(action==='reply'&&selected){
    const latest=[...selected.messages].reverse().find(item=>{
     const sender=item.from.match(/<([^<>]+)>/)?.[1]||item.from;
     return sender.trim().toLowerCase()!==account.toLowerCase();
    });
    if(latest)compose(latest);
    else message('Yanıtlanabilecek bir gelen ileti bulunamadı.',true);
    return;
   }
   if(action==='back'||action==='reload'){await loadList();return;}
   if(action==='previous'&&pageIndex>0){pageIndex--;await loadList();return;}
   if(action==='next'&&nextPage){pages[++pageIndex]=nextPage;await loadList();return;}
   if(action==='disconnect'){
    if(await confirmAction('Gmail hesabının Omnigo bağlantısı kesilsin mi?',{approveLabel:'Bağlantıyı kes'})&&active()){
     await call('disconnect','POST',{});await loadStatus();
    }
    return;
   }
   if(selected&&['archive','read','unread','star','unstar','trash','restore'].includes(action)){
    if(action==='trash'&&!await confirmAction('Bu konuşma Gmail çöp kutusuna taşınsın mı?',{approveLabel:'Çöpe taşı'}))return;
    if(!active())return;
    await call('update','POST',{id:selected.id,action});
    if(['archive','trash','restore'].includes(action))await loadList();
    else await thread(selected.id);
   }
  });
 },{signal:controller.signal});
 root.addEventListener('submit',event=>{
  const form=event.target;
  event.preventDefault();
  if(!form.reportValidity())return;
  void run(async()=>{
   if(form.hasAttribute('data-gmail-search')){
    if(!await allowLeave()||!active())return;
    search=form.elements.q.value.trim();pageIndex=0;pages=[''];await loadList();return;
   }
   if(!form.hasAttribute('data-gmail-compose'))return;
   const body=Object.fromEntries(new FormData(form));
   if(replyId)body.replyToMessage=replyId;
   const button=form.querySelector('[type=submit]');button.disabled=true;
   try{
    const result=await call('send','POST',body);
    if(!active())return;
    if(result.threadId)await thread(result.threadId);
    else await loadList();
    message('E-posta gönderildi.');
   }finally{button.disabled=false;}
  });
 },{signal:controller.signal});
 await run(loadStatus);
}

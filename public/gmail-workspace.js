import {api} from './api.js';
import {confirmAction} from './action-confirmation.js';
import {confirmPendingChanges} from './pending-changes.js';
import {loadingState} from './content-state.js';
import {esc,icon,openDialog} from './ui.js';
import {mailSourceLanguages,translateMailToTurkish} from './gmail-translation.js';
import {sameWorkspace,workspaceToken} from './workspace-context.js';

const folders=[['inbox','Gelen kutusu'],['sent','Gönderilenler'],['starred','Yıldızlı'],['all','Tüm postalar'],['trash','Çöp kutusu']];
const folderIcons={inbox:'inbox',sent:'arrow',starred:'notifications',all:'reports',trash:'tasks'};
const shortDate=value=>{
 const date=new Date(value);
 return value&&!Number.isNaN(date.valueOf())?new Intl.DateTimeFormat('tr-TR',{day:'numeric',month:'short',year:'numeric'}).format(date):value;
};
const envelope='<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></svg>';
export const gmailButton='<button type="button" class="workspace-gmail-button" data-open-gmail aria-label="E-posta" title="E-posta">'+envelope+'</button>';

export function googleAuthorizationUrl(value){
 const url=new URL(value);
 if(url.origin!=='https://accounts.google.com'||url.pathname!=='/o/oauth2/v2/auth')throw new Error('Google bağlantı adresi doğrulanamadı.');
 return url.href;
}

export const gmailVisible=state=>!state.demo&&!globalThis.document?.getElementById('storeReviewNotice')&&!state.user?.websiteOnly&&state.user?.role==='admin';
const mailboxPreference=new Map();
const mailSessions=new WeakMap();

// Never store mail in browser storage or submit the compose form during navigation.
export function createMailDraftGuard(state,current,confirm=confirmPendingChanges){
 let session=mailSessions.get(state);
 if(!session||!sameWorkspace(state,session.scope)){
  session={scope:workspaceToken(state),entries:new Map()};
  mailSessions.set(state,session);
 }
 let form,key,pending,sending=false;
 const live=()=>current()&&sameWorkspace(state,session.scope);
 const controls=()=>[...form.querySelectorAll('input[name],textarea[name]')];
 const baseline=field=>session.entries.get(key)?.[field.name]??'';
 const dirty=()=>form?.isConnected&&controls().some(field=>field.value!==baseline(field));
 const reset=()=>{for(const field of controls())field.value=baseline(field);};
 const unload=event=>{if(live()&&(sending||dirty())){event.preventDefault();event.returnValue='';}};
 return {
  attach(){window.addEventListener('beforeunload',unload);},
  dispose(){window.removeEventListener('beforeunload',unload);},
  restore(target,account,mailbox,replyId){
   form=target;key=JSON.stringify([account,mailbox,replyId]);
   if(!session.entries.has(key)||!live())return false;
   reset();
   return true;
  },
  async canLeave({source,target}={}){
   if(sending||!live())return false;
   if(!dirty())return true;
   pending??=confirm({source,target,current:()=>live()&&form.isConnected&&!sending,
    changes:['E-posta yalnızca bu mağaza oturumunda taslak olarak saklanır. Gönderilmez.'],
    save:()=>{
     const values=Object.fromEntries(controls().map(field=>[field.name,field.value]));
     if(Object.values(values).some(Boolean))session.entries.set(key,values);else session.entries.delete(key);
     return true;
    },
    discard:()=>{reset();return true;}
   }).finally(()=>{pending=null;});
   return pending;
  },
  beginSend(target,account,mailbox,replyId){
   if(!live()||pending||sending||target!==form||!form.isConnected||key!==JSON.stringify([account,mailbox,replyId]))return false;
   sending=true;return true;
  },
  finishSend(sent){if(sent){session.entries.delete(key);form=null;}sending=false;}
 };
}

export async function openGmail(state){
 if(!gmailVisible(state))return;
 if(!document.querySelector('link[data-gmail-style]')){
  const link=document.createElement('link');
  link.rel='stylesheet';link.dataset.gmailStyle='';link.href='/gmail-workspace.css?v=mailboxes';document.head.append(link);
 }
 const scope=workspaceToken(state),controller=new AbortController();
 const draftGuard=createMailDraftGuard(state,()=>active());
 const dialog=openDialog('E-posta','<div class="gmail-workspace" data-gmail>'+loadingState('E-posta hazırlanıyor…')+'</div>',{className:'gmail-workspace-dialog',draftGuard});
 const root=dialog.querySelector('[data-gmail]');
 const active=()=>dialog.open&&root.isConnected&&sameWorkspace(state,scope)&&!controller.signal.aborted;
 dialog.addEventListener('close',()=>controller.abort(),{once:true});
 const storeQuery=Number(scope.company)>0?{company:Number(scope.company)}:{};
 const preferenceKey=state.user.id+':'+(storeQuery.company??0);
 let mailbox=mailboxPreference.get(preferenceKey)||'shared',mailboxes=[];
 const call=(path,method='GET',body,query={})=>api('/gmail/'+path+'?'+new URLSearchParams({mailbox,...storeQuery,...query}),method,body,{signal:controller.signal});
 const switcher=()=>'<section class="gmail-account-picker" aria-labelledby="gmail-accounts-title"><h3 id="gmail-accounts-title">Mail Hesapları</h3><nav aria-label="Mail hesapları">'+mailboxes.map(entry=>{
  const address=entry.id==='shared'?'Omnigo Global':entry.configuredEmail||entry.name;
  return '<button type="button" class="btn" data-mailbox="'+esc(entry.id)+'" aria-pressed="'+(mailbox===entry.id)+'">'+esc(address)+'</button>';
 }).join('')+'</nav></section>';
 let shellKey='',listKey='';
 const translatedMessages=new Map(),sourceLanguages=new Map();
 const selectedThreads=new Set();
 let canEmptyTrash=false,trashConsentUrl='';
 let account=null,folder='inbox',search='',pages=[''],pageIndex=0,nextPage='',selected=null,replyId=null,busy=false;
 const allowLeave=()=>draftGuard.canLeave();
 const message=(value,error=false)=>{
  if(!active())return;
  const notice=root.querySelector('[data-mail-note]');
  if(notice){notice.textContent=value;notice.toggleAttribute('data-error',error);}
  else root.innerHTML='<p role="alert">'+esc(value)+'</p><button type="button" class="btn" data-mail="status">Tekrar dene</button>';
 };
 const setup=status=>{
  const {configuredEmail}=status;
  root.innerHTML='<div class="gmail-layout"><aside class="gmail-side-column">'+switcher()+'</aside><section class="gmail-setup" aria-label="Gmail bağlantısı">'+
   '<div class="gmail-setup-identity"><span class="gmail-setup-icon">'+envelope+'</span><div>'+
   '<h3>'+esc(configuredEmail||'Posta kutusu')+'</h3>'+
   '<p>Bağlantıyı Ayarlar → Mail Hesapları bölümünden yönetebilirsiniz.</p></div></div>'+
   '<button class="btn" type="button" data-mail="status">Bağlantıyı kontrol et</button>'+
   '<p class="gmail-note" data-mail-note role="status"></p></section></div>';
 };
 const chrome=()=>{
  const key=JSON.stringify([account,mailbox,mailboxes]);
  if(key!==shellKey||!root.querySelector('[data-mail-shell]')){
   shellKey=key;listKey='';
   root.innerHTML='<div class="gmail-layout" data-mail-shell>'+
    '<aside class="gmail-side-column">'+switcher()+'<section class="gmail-sidebar" aria-label="Posta işlemleri"><button type="button" class="btn primary gmail-compose-button" data-mail="compose">'+icon('plus')+'Yeni e-posta</button>'+
    '<nav class="gmail-folders" aria-label="Posta klasörleri">'+folders.map(([id,label])=>
     '<button type="button" class="btn" data-folder="'+id+'" aria-pressed="false">'+icon(folderIcons[id])+'<span>'+label+'</span></button>').join('')+'</nav></section></aside>'+
    '<section class="gmail-mailbox" aria-label="Postalar"><div class="gmail-mailbox-toolbar">'+
    '<form class="gmail-search" data-gmail-search><label class="gmail-search-field">'+icon('search')+
    '<input type="search" name="q" maxlength="160" aria-label="E-postalarda ara" placeholder="E-postalarda ara"></label><button type="submit" class="btn">Ara</button></form>'+
    '<div class="gmail-account-bar">'+(mailbox==='shared'?'<span class="btn gmail-account-name">Omnigo Global</span>':'<strong title="'+esc(account)+'">'+esc(account)+'</strong>')+
    '<button type="button" class="btn" data-mail="reload">Yenile</button></div></div>'+
    '<p class="gmail-note" data-mail-note role="status"></p><div class="gmail-message-area" data-messages></div></section></div>';
  }
  root.querySelector('[data-gmail-search] input').value=search;
  for(const button of root.querySelectorAll('[data-folder]'))button.setAttribute('aria-pressed',String(button.dataset.folder===folder));
 };
 const area=()=>root.querySelector('[data-messages]');
 const syncSelection=()=>{
  const target=area(),selectAll=target.querySelector('[data-select-mail-page]');
  if(!selectAll)return;
  const rows=[...target.querySelectorAll('[data-select-mail]')];
  for(const input of rows)input.checked=selectedThreads.has(input.value);
  selectAll.checked=rows.length>0&&rows.every(input=>input.checked);
  selectAll.indeterminate=!selectAll.checked&&rows.some(input=>input.checked);
  target.querySelector('[data-mail=trash-selected]').disabled=!selectedThreads.size;
  target.querySelector('[data-mail-selection-count]').textContent=selectedThreads.size?selectedThreads.size+' konuşma seçildi':'';
 };
 const loadList=async()=>{
  selected=null;
  chrome();
  const target=area(),key=JSON.stringify([folder,search,pageIndex]);
  const keep=target.dataset.gmailPane==='list'&&key===listKey;
  if(!keep)selectedThreads.clear();
  target.dataset.gmailPane='list';
  if(!keep)target.innerHTML=loadingState('Postalar yükleniyor…');
  target.setAttribute('aria-busy','true');
  let data;
  try{data=await call('list','GET',undefined,{folder,q:search,page:pages[pageIndex]});}
  finally{target.removeAttribute('aria-busy');}
  if(!active())return;
  listKey=key;
  nextPage=data.nextPage||'';
  const title=search?'Arama sonuçları':folders.find(([id])=>id===folder)[1];
  const inTrash=folder==='trash';
  const visibleIds=new Set(data.items.map(item=>item.id));
  for(const id of selectedThreads)if(!visibleIds.has(id))selectedThreads.delete(id);
  const listTools=inTrash?'<button type="button" class="btn" data-mail="empty-trash">Çöp kutusunu boşalt</button>'+
   (trashConsentUrl?'<a class="btn" href="'+esc(trashConsentUrl)+'" target="_blank" rel="noopener noreferrer">Google’da yetkilendir</a>':''):
   data.items.length?'<label class="gmail-select-page"><input type="checkbox" data-select-mail-page>Bu sayfayı seç</label>'+
   '<button type="button" class="btn" data-mail="trash-selected" disabled>Çöpe taşı</button><span data-mail-selection-count role="status"></span>':'';
  target.innerHTML='<div class="gmail-list-heading"><h3 class="gmail-pane-title">'+title+'</h3>'+ (listTools?'<div class="gmail-actions">'+listTools+'</div>':'')+'</div>'+
   (data.items.length?'<ul class="gmail-list">'+data.items.map(item=>{
    const sender=item.from||'Gönderen belirtilmedi';
    const subject=item.subject||'(Konu yok)';
    const labels=item.labels||[];
    return '<li '+(labels.includes('UNREAD')?'data-unread':'')+'>'+(!inTrash?'<label class="gmail-row-select"><input type="checkbox" data-select-mail value="'+esc(item.id)+'" aria-label="'+esc(subject+' konuşmasını seç')+'"></label>':'')+
     '<button type="button" data-thread="'+esc(item.id)+'"'+(labels.includes('UNREAD')?' aria-label="'+esc('Okunmamış e-posta · '+subject)+'"':'')+'>'+
     '<span class="gmail-row-sender" title="'+esc(sender)+'">'+esc(sender)+'</span>'+
     '<span class="gmail-row-summary"><strong>'+esc(subject)+'</strong>'+
     (item.snippet?'<small>'+esc(item.snippet)+'</small>':'')+'</span>'+
     '<time title="'+esc(item.date)+'">'+esc(shortDate(item.date))+'</time></button></li>';
   }).join('')+'</ul>':'<p class="gmail-empty">Bu klasörde e-posta bulunamadı.</p>')+
   '<nav class="gmail-pages" aria-label="Posta sayfaları"><button type="button" class="btn" data-mail="previous" '+(pageIndex===0?'disabled':'')+'>Önceki</button>'+
   '<button type="button" class="btn" data-mail="next" '+(!nextPage?'disabled':'')+'>Sonraki</button></nav>';
  syncSelection();
 };
 const loadStatus=async()=>{
  const status=await call('status');
  if(!active())return;
  account=status.email;
  canEmptyTrash=status.canEmptyTrash===true;
  if(canEmptyTrash)trashConsentUrl='';
  if(account)await loadList();
  else setup(status);
 };
 const loadMailboxes=async()=>{
  const data=await call('mailboxes');
  if(!active())return;
  mailboxes=data.accounts.filter(entry=>entry.id==='shared'||entry.available||entry.configuredEmail);
  if(!mailboxes.some(entry=>entry.id===mailbox))mailbox='shared';
  await loadStatus();
 };
 const emptyTrash=async()=>{
  if(!canEmptyTrash&&trashConsentUrl){
   const status=await call('status');
   if(!active())return;
   canEmptyTrash=status.canEmptyTrash===true;
  }
  if(!canEmptyTrash){
   if(!await confirmAction('Google, çöp kutusunu boşaltmak için kalıcı silme izni istiyor.',{approveLabel:'Yetkilendirmeyi hazırla'})||!active())return;
   const result=await call('authorize','POST',{},{purpose:'empty-trash'});
   if(!active())return;
   trashConsentUrl=googleAuthorizationUrl(result.url);
   await loadList();
   message('Google’da yetkilendirdikten sonra Çöp kutusunu boşalt düğmesine yeniden basın.');
   if(window.__OMNIGO_DESKTOP__){
    try{await window.__OMNIGO_OPEN_WORKSPACE_LOGIN__(trashConsentUrl);}catch{}
   }
   return;
  }
  trashConsentUrl='';
  if(!await confirmAction('Gmail çöp kutusundaki tüm e-postalar kalıcı olarak silinecek. Bu işlem geri alınamaz.',
   {heading:'Çöp kutusunu boşalt',approveLabel:'Kalıcı olarak sil',scope:mailbox==='shared'?'Omnigo Global':account})||!active())return;
  let total=0,previousBatch='';
  try{
   let result;
   do{
    result=await call('empty-trash','POST',{confirmed:true,previousBatch});
    total+=result.processed;
    previousBatch=result.batch;
    if(active())message('Çöp kutusu boşaltılıyor · '+total+' e-posta');
   }while(result.hasMore&&active());
  }catch(error){
   if(error.status===403)canEmptyTrash=false;
   if(!active())return;
   if(total){pageIndex=0;pages=[''];await loadList();}
   message((total?total+' e-posta silindi. ':'')+error.message,true);
   return;
  }
  if(!active())return;
  pageIndex=0;pages=[''];
  await loadList();
  message(total?'Çöp kutusu boşaltıldı. '+total+' e-posta silindi.':'Çöp kutusu zaten boş.');
 };
 const trashSelected=async()=>{
  const ids=[...selectedThreads];
  if(!ids.length||!await confirmAction(ids.length+' konuşma Gmail çöp kutusuna taşınsın mı?',{approveLabel:'Çöpe taşı'})||!active())return;
  const result=await call('trash-selected','POST',{ids});
  if(!active())return;
  selectedThreads.clear();
  for(const id of result.remaining)selectedThreads.add(id);
  if(!result.remaining.length&&ids.length===area().querySelectorAll('[data-select-mail]').length){pageIndex=0;pages=[''];}
  await loadList();
  const done=result.trashed.length?result.trashed.length+' konuşma çöp kutusuna taşındı.':'';
  const remaining=result.remaining.length?' '+result.remaining.length+' konuşma taşınamadı.': '';
  message((done+remaining+(result.limited?' Google işlem sınırına ulaştı.':'')).trim(),result.remaining.length>0);
 };
 const compose=reply=>{
  if(reply&&!reply.messageId){message('Yanıtlanacak ileti doğrulanamadı.',true);return;}
  replyId=reply?.messageId??null;
  area().dataset.gmailPane='compose';
  area().innerHTML='<form class="gmail-compose form-grid" data-gmail-compose><h3>'+(reply?'Yanıtla':'Yeni e-posta')+'</h3>'+
   (reply?'<p>'+esc('Yanıt · '+(reply.from||''))+'</p>':'<label>Kime<input name="to" type="email" required maxlength="254"></label><label>Konu<input name="subject" maxlength="250"></label>')+
   '<label>Mesaj<textarea name="body" required rows="8" maxlength="14000"></textarea></label><small class="gmail-note" data-draft-note></small><div class="gmail-actions">'+
   '<button class="btn primary" type="submit">Gönder</button><button class="btn" type="button" data-mail="cancel-compose">Vazgeç</button></div></form>';
  const form=area().querySelector('[data-gmail-compose]');
  const restored=draftGuard.restore(form,account,mailbox,replyId);
  form.querySelector('[data-draft-note]').textContent=(restored?'Oturum taslağı açıldı. ':'')+'Taslaklar yalnızca bu oturumda saklanır. Mağaza değiştiğinde veya sayfa yenilendiğinde silinir.';
  form.querySelector('input,textarea')?.focus();
 };
 const thread=async(id,{markRead=false}={})=>{
  const data=await call('thread','GET',undefined,{id});
  if(!active())return;
  let readError='';
  if(markRead&&data.messages.some(item=>item.labels.includes('UNREAD'))){
   try{
    await call('update','POST',{id,action:'read'});
    for(const item of data.messages)item.labels=item.labels.filter(label=>label!=='UNREAD');
   }catch(error){readError=error.message;}
   if(!active())return;
  }
  selected=data;
  area().dataset.gmailPane='thread';
  const labels=new Set(data.messages.flatMap(item=>item.labels));
  const controls=labels.has('TRASH')?[['restore','Geri yükle']]:[
   ['reply','Yanıtla'],[labels.has('UNREAD')?'read':'unread',labels.has('UNREAD')?'Okundu':'Okunmadı'],
   [labels.has('STARRED')?'unstar':'star',labels.has('STARRED')?'Yıldızı kaldır':'Yıldızla'],['archive','Arşivle'],['trash','Çöpe taşı']
  ];
  area().innerHTML='<div class="gmail-actions gmail-thread-tools"><button class="btn" type="button" data-mail="back">Listeye dön</button>'+
   controls.map(([action,label])=>'<button class="btn" type="button" data-mail="'+action+'">'+label+'</button>').join('')+'</div>'+
   '<div class="gmail-thread">'+data.messages.map(item=>'<article><header><div><h3 data-message-subject>'+esc(item.subject||'(Konu yok)')+'</h3>'+
   '<p>'+esc(item.from)+'</p><small>'+esc(item.date)+'</small></div>'+
   (item.body?.trim()?'<button class="btn" type="button" data-translate-message="'+esc(item.messageId)+'">Türkçeye çevir</button>':'')+
   '</header><p class="gmail-message-body" data-message-text>'+esc(item.body||'')+'</p><p data-translate-status role="status" class="gmail-note"></p></article>').join('')+'</div>';
  message(readError,Boolean(readError));
 };
 async function translateMessage(button){
  const item=selected?.messages.find(message=>message.messageId===button.dataset.translateMessage);
  if(!item)return;
  const article=button.closest('article'),notice=article.querySelector('[data-translate-status]');
  const subject=article.querySelector('[data-message-subject]'),body=article.querySelector('[data-message-text]');
  const cached=translatedMessages.get(item.messageId);
  const sourceField=article.querySelector('[data-mail-source]');
  if(sourceField&&!sourceField.value){notice.textContent='Çevirmek için iletinin dilini seçin.';sourceField.focus();return;}
  if(button.hasAttribute('data-showing-translation')){
   subject.textContent=item.subject||'(Konu yok)';body.textContent=item.body;
   button.removeAttribute('data-showing-translation');button.textContent='Türkçeye çevir';notice.textContent='';return;
  }
  button.disabled=true;notice.textContent='Çeviri hazırlanıyor…';
  try{
   const translated=cached||await translateMailToTurkish(item,{
    signal:controller.signal,source:sourceField?.value||sourceLanguages.get(item.messageId),
    onLanguage:language=>sourceLanguages.set(item.messageId,language),
    onDownload:progress=>{if(active()&&article.isConnected)notice.textContent='Dil modeli indiriliyor · %'+Math.round(progress*100);}
   });
   if(!active()||!article.isConnected)return;
   if(translated.sourceRequired){
    const label=document.createElement('label');
    label.className='gmail-translation-language';
    label.textContent='İletinin dili';
    const select=document.createElement('select');
    select.dataset.mailSource='';
    select.setAttribute('aria-label','İletinin dili');
    select.append(new Option('Dil seçin',''),...mailSourceLanguages.map(([value,caption])=>new Option(caption,value)));
    label.append(select);article.querySelector('header').after(label);
    notice.textContent='Çevirmek için iletinin dilini seçin.';
    select.focus();
    return;
   }
   if(translated.alreadyTurkish){notice.textContent='Bu ileti zaten Türkçe.';return;}
   sourceField?.closest('label')?.remove();
   translatedMessages.set(item.messageId,translated);
   subject.textContent=translated.subject||item.subject||'(Konu yok)';
   body.textContent=translated.body;
   button.dataset.showingTranslation='';button.textContent='Özgün metni göster';
   notice.textContent='Türkçe çeviri';
  }catch(error){
   if(active()&&article.isConnected&&error.name!=='AbortError')notice.textContent=error.message;
  }finally{button.disabled=false;}
 }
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
 root.addEventListener('change',event=>{
  const input=event.target;
  if(!input.matches('[data-select-mail],[data-select-mail-page]'))return;
  if(!busy){
   if(input.hasAttribute('data-select-mail-page')){
    selectedThreads.clear();
    if(input.checked)for(const row of area().querySelectorAll('[data-select-mail]'))selectedThreads.add(row.value);
   }else if(input.checked)selectedThreads.add(input.value);
   else selectedThreads.delete(input.value);
  }
  syncSelection();
 },{signal:controller.signal});
 root.addEventListener('click',event=>{
  const button=event.target.closest('button');
  if(!button||button.disabled)return;
  const action=button.dataset.mail;
  if(button.dataset.translateMessage){void translateMessage(button);return;}
  if(!action&&!button.dataset.folder&&!button.dataset.thread&&!button.dataset.mailbox)return;
  void run(async()=>{
   if(!await allowLeave()||!active())return;
   if(button.dataset.mailbox&&button.dataset.mailbox!==mailbox){
    mailbox=button.dataset.mailbox;mailboxPreference.set(preferenceKey,mailbox);folder='inbox';search='';pages=[''];pageIndex=0;selected=null;trashConsentUrl='';selectedThreads.clear();translatedMessages.clear();sourceLanguages.clear();await loadStatus();return;
   }
   if(button.dataset.folder){folder=button.dataset.folder;search='';pages=[''];pageIndex=0;await loadList();return;}
   if(button.dataset.thread){await thread(button.dataset.thread,{markRead:true});return;}
   if(action==='status'){await loadMailboxes();return;}
   if(action==='trash-selected'){await trashSelected();return;}
   if(action==='empty-trash'){await emptyTrash();return;}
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
   if(action==='cancel-compose'&&selected){await thread(selected.id);return;}
   if(['cancel-compose','back','reload'].includes(action)){await loadList();return;}
   if(action==='previous'&&pageIndex>0){pageIndex--;await loadList();return;}
   if(action==='next'&&nextPage){pages[++pageIndex]=nextPage;await loadList();return;}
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
   if(!draftGuard.beginSend(form,account,mailbox,replyId))return;
   let sent=false;
   for(const field of form.elements)field.disabled=true;
   try{
    const result=await call('send','POST',body);
    sent=true;
    if(!active())return;
    area().innerHTML='<p role="status">E-posta gönderildi.</p>';
    if(result.threadId)await thread(result.threadId);
    else await loadList();
    message('E-posta gönderildi.');
   }finally{
    draftGuard.finishSend(sent);
    if(form.isConnected)for(const field of form.elements)field.disabled=false;
   }
  });
 },{signal:controller.signal});
 await run(loadMailboxes);
}

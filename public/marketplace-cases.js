import {storeMarketplaces,marketplaceVisible} from './marketplace-visibility.js';
import {confirmAction} from './action-confirmation.js';
import {api} from './api.js';
import {html,t} from './i18n.js';
import {esc,toast} from './ui.js';
import {workspaceToken} from './workspace-context.js';
import {notificationDetailShell} from './notification-detail.js';

const states={open:'Açık',waiting:'Yanıt bekliyor',closed:'Kapalı'};
const kinds={support:'Destek',return:'İade',cancellation:'İptal'};
const details={damage:'Hasar durumu',report:'Tutanak ve belge no',claim:'Tazmin başvurusu',outcome:'Sonuç'};
const stamp=value=>value?new Date(value).toLocaleDateString('tr-TR',{timeZone:'Europe/Istanbul'}):'—';
const option=(labels,selected='')=>Object.entries(labels).map(([key,label])=>html`<option value="${esc(key)}" ${key===selected?'selected':''}>${esc(t(label))}</option>`).join('');
const lower=value=>value.toLocaleLowerCase('tr-TR');
const fields=item=>Object.entries(details).map(([name,label])=>html`<label>${t(label)}<input name="${name}" maxlength="500" value="${esc(item[name]||'')}"></label>`).join('');

const domains={hepsiburada:'hepsiburada.com',n11:'n11.com',idefix:'idefix.com',pazarama:'pazarama.com',koctas:'koctas.com.tr',pttavm:'pttavm.com',trendyol:'trendyol.com',ciceksepeti:'ciceksepeti.com',mediamarkt:'mediamarkt.com.tr',amazontr:'amazon.com.tr',teknosa:'teknosa.com'};
const searchable=item=>item?.kind==='support'&&Object.hasOwn(domains,item.provider)&&/^[a-z0-9][a-z0-9_-]{3,99}$/i.test(item.ticket);
export function matchingCaseMail(item,message){
 if(!searchable(item)||message.labels?.some(label=>['SENT','DRAFT','TRASH','SPAM'].includes(label)))return false;
 const address=String(message.from||'').trim();
 const sender=(address.match(/^[^<>]*<([^<>]+)>$/)?.[1]||address).toLowerCase();
 if(!/^[^@\s<>]+@[a-z0-9.-]+$/.test(sender)||!('.'+sender.split('@')[1]).endsWith('.'+domains[item.provider]))return false;
 return String(message.subject||'').toLowerCase().split(/[^\p{L}\p{N}_-]+/u).includes(item.ticket.toLowerCase());
}

// Mail stays private to the administrator. Never persist messages into shared case history.
async function previewCaseMail(shell,company,item,panel){
 const active=()=>shell.active()&&shell.body.contains(panel);
 const get=async(path,params)=>api('/gmail/'+path+'?'+new URLSearchParams({company,...params}),'GET',undefined,{signal:shell.signal});
 const status=panel.querySelector('p');
 try{
  const {accounts}=await get('mailboxes',{});
  if(!active())return;
  const boxes=accounts.filter(box=>box.email&&/^customer:[1-9]\d*$/.test(box.id));
  if(!boxes.length){status.textContent=t('Bu mağazaya bağlı posta kutusu yok.');return;}
  let partial=false,count=0;
  for(const {id:mailbox} of boxes){
   if(!active())return;
   try{
    const q='subject:"'+item.ticket+'" from:'+domains[item.provider];
    const list=await get('list',{mailbox,folder:'all',q});
    if(list.nextPage)partial=true;
    for(const thread of list.items){
     if(!active())return;
     if(!/^[a-z0-9_-]{1,80}$/i.test(thread.id))continue;
     const {messages}=await get('thread',{mailbox,id:thread.id});
     if(!active())return;
     for(const message of messages.filter(msg=>matchingCaseMail(item,msg))){
      const entry=document.createElement('details'),header=document.createElement('summary'),body=document.createElement('p');
      header.textContent=stamp(message.date)+' · '+message.subject;
      body.textContent=message.body||t('Metin içeriği bulunamadı.');
      entry.style.overflowWrap='anywhere';
      body.style.whiteSpace='pre-wrap';
      entry.append(header,body);panel.append(entry);count++;
     }
    }
   }catch{partial=true;}
  }
  if(active())status.textContent=(count?count+' '+t('olası eşleşme.'):t('Eşleşen ileti bulunamadı.'))+' '+(partial?t('Tarama kısmi.'):'');
 }catch{if(active())status.textContent=t('Posta kutuları kontrol edilemedi.');}
}

const fileSize=bytes=>bytes>=1048576?(bytes/1048576).toLocaleString('tr-TR',{maximumFractionDigits:2})+' MB':Math.ceil(bytes/1024)+' KB';
const fileInfo=file=>html`<span class="case-file-info"><strong>${esc(file.name)}</strong><small>${fileSize(file.size)}</small></span>`;
function caseFiles(item,canEdit,company){
 const files=item?.attachments||[];
 if(!canEdit&&!files.length)return '';
 const saved=files.map((file,index)=>{
  const url='/api/support/market-cases/file?'+new URLSearchParams({company,kind:item.kind,ref:item.ref,id:file.id});
  const view=file.type==='application/pdf'
   ?html`<a class="btn" href="${esc(url)}" target="_blank" rel="noopener noreferrer" title="PDF dosyasını yeni sekmede aç">Görüntüle</a>`
   :html`<button class="btn" type="button" data-preview="${index}" data-url="${esc(url)}">Görüntüle</button>`;
  const remove=canEdit?html`<button type="button" class="btn danger" data-delete-file="${esc(file.id)}">Sil</button>`:'';
  return html`<div class="case-file">${fileInfo(file)}<div class="case-file-actions">${view}<a class="btn" href="${esc(url)}&amp;download=1" download>İndir</a>${remove}</div></div>`;
 }).join('');
 return html`<section class="case-files full-width" aria-label="Talep ekleri">
  <div class="case-files-heading"><strong>Talep ekleri</strong>${canEdit?html`<input hidden type="file" multiple accept=".pdf,.png,.jpg,.jpeg,.webp" data-picker><button class="btn" data-choose type="button">PDF veya görsel ekle</button>`:''}</div>
  ${canEdit?html`<p class="form-help">PDF, JPG, PNG veya WebP · Her kayıtta en fazla 5 dosya ve toplam 4 MB. Dosyalar Kaydet ile yüklenir.</p>`:''}
  <div class="case-file-list" data-saved>${saved}</div>
  <div class="case-file-list" data-pending aria-live="polite"></div>
  <div class="case-preview" hidden><div class="case-files-heading"><strong></strong><button type="button" class="btn" data-hide>Kapat</button></div><img alt=""></div>
 </section>`;
}

function bindCaseFiles(root,item,pending,onChange){
 const section=root.querySelector('.case-files');
 if(!section)return;
 const files=item?.attachments||[];
 const preview=section.querySelector('.case-preview'),image=preview.querySelector('img'),title=preview.querySelector('strong');
 section.querySelector('[data-hide]').onclick=()=>{preview.hidden=true;image.removeAttribute('src');};
 for(const button of section.querySelectorAll('[data-preview]'))button.onclick=()=>{
  const file=files[button.dataset.preview];
  preview.dataset.file=file.id;
  title.textContent=image.alt=file.name;
  image.onerror=()=>{title.textContent=t('Görsel yüklenemedi. Lütfen tekrar deneyin.');};
  image.src=button.dataset.url;
  preview.hidden=false;
  preview.scrollIntoView({block:'nearest'});
 };
 const picker=section.querySelector('[data-picker]');
 if(!picker)return;
 const error=root.querySelector('.form-error'),list=section.querySelector('[data-pending]');
 function paint(){
  error.textContent='';
  list.innerHTML=pending.map((file,i)=>html`<div class="case-file">${fileInfo(file)}<div class="case-file-actions"><button type="button" class="btn" data-remove="${i}">Kaldır</button></div></div>`).join('');
  for(const button of list.querySelectorAll('[data-remove]'))button.onclick=()=>{pending.splice(Number(button.dataset.remove),1);paint();};
  onChange();
 }
 section.querySelector('[data-choose]').onclick=()=>picker.click();
 picker.onchange=()=>{
  const added=Array.from(picker.files);picker.value='';
  const all=[...pending,...added];
  if(all.some(f=>!f.size||!/[.](pdf|jpe?g|png|webp)$/i.test(f.name)))error.textContent=t('Dolu bir PDF, JPG, PNG veya WebP dosyası seçin.');
  else if(all.length>5||all.reduce((n,f)=>n+f.size,0)>4194304)error.textContent=t('Bir defada en fazla 5 dosya ve toplam 4 MB ekleyebilirsiniz.');
  else if(all.length+(item?.attachments?.length||0)>30)error.textContent=t('Bir talebe en fazla 30 dosya eklenebilir.');
  else{pending.push(...added);paint();}
 };
}

async function encodeCaseFile(file){
 const data=await new Promise((resolve,reject)=>{
  const reader=new FileReader();
  reader.onload=()=>resolve(reader.result.split(',')[1]);
  reader.onerror=reader.onabort=()=>reject(new Error(t('Dosya okunamadı. Lütfen yeniden seçin.')));
  reader.readAsDataURL(file);
 });
 return {name:file.name,data};
}


const historyEntry=row=>html`<article class="support-message"><header><strong>${esc(row.author)} · ${row.event==='response'?t('Pazaryeri yanıtı'):t('Not')}</strong><time>${stamp(row.date)} · ${t(states[row.status])}</time></header><p>${esc(row.note)}</p></article>`;

export function caseDetail(data,item,company){
 const fresh=!item,canEdit=item?.version?data.reply:data.create;
 const history=(item?.history||[]).slice().reverse().map(historyEntry).join('');
 const summary=fresh?'':html`<article class="support-message"><strong>${esc(data.providers[item.provider])} · ${esc(item.ticket)} · ${stamp(item.date)}</strong><p>${esc(item.subject)}</p><p>Sipariş no ${esc(item.orderNumber||'—')} · ${t(states[item.status])}</p>${item.sourceStatus?html`<p>Pazaryeri durumu · ${esc(item.sourceStatus)} ${esc(item.reason)}</p>`:''}</article>`;
 const setup=html`<label>Pazaryeri<select name="provider" required><option value="">Seçin</option>${option(data.providers)}</select></label><label>Talep tarihi<input type="date" name="date" required></label><label>Talep no<input name="ticket" maxlength="100" required></label><label>Sipariş no<input name="orderNumber" maxlength="100"></label><label class="full-width">Konu<input name="subject" required maxlength="200"></label>`;
 const content=fresh?setup:item.kind==='support'?'':fields(item);
 const choices=data.allowWaiting===false&&item?.status!=='waiting'?{open:states.open,closed:states.closed}:states;
 const form=canEdit?html`<form class="form-grid case-editor">${content}
 <label>Takip durumu<select name="status" ${data.status?'':'disabled'}>${option(choices,item?.status||'open')}</select></label>
 <label>İşlem<select name="event"><option value="note">Not ekle</option><option value="response">Pazaryeri yanıtını kaydet</option></select></label>
 <label class="full-width">Açıklama<textarea rows="3" required name="note" maxlength="2400"></textarea></label>
 ${caseFiles(item,true,company)}
 <p class="form-help full-width">Yetkili mağaza kullanıcıları ve Omnigo ekibi bu kaydı görebilir. Pazaryerine mesaj gönderilmez.</p>
 <p class="form-error full-width" role="alert"></p><div class="case-save full-width"><button class="btn primary" type="submit">Kaydet</button></div></form>`:
 Object.entries(details).filter(([key])=>item?.[key]).map(([key,label])=>html`<p>${t(label)} · ${esc(item[key])}</p>`).join('');
 return html`<div class="support-toolbar"><button type="button" class="btn" data-back-list>← Listeye dön</button></div>${summary}${form}${canEdit?'':caseFiles(item,false,company)}${history}`;
}

export function caseAttachmentBadge(item,index=0){
 const count=item.attachments?.length;
 if(!count)return '';
 const label=count+' '+t('ekli dosya');
 return html`<button type="button" data-files-row="${index}" class="case-attachment-count" aria-haspopup="dialog" aria-label="${esc(label)}" title="${esc(label)}"><svg aria-hidden="true" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M21 11 12 20a6 6 0 0 1-8.5-8.5L13 2a4 4 0 0 1 5.7 5.7L9.2 17.2a2 2 0 0 1-2.8-2.8L15 5.8"/></svg>${count}</button>`;
}

function openCaseAttachments(shell,item,company){
 if(!shell.active()||!item?.attachments?.length)return;
 const dialog=document.createElement('dialog');
 dialog.className='case-files-popup';
 dialog.setAttribute('aria-label',t('Talep ekleri'));
 dialog.innerHTML=caseFiles(item,false,company);
 const heading=dialog.querySelector('.case-files-heading');
 heading.querySelector('strong').textContent=t('Talep ekleri')+' · '+item.ticket;
 const close=document.createElement('button');
 close.type='button';
 close.className='btn';
 close.textContent=t('Kapat');
 close.onclick=()=>dialog.close();
 heading.append(close);
 bindCaseFiles(dialog,item);
 const dismiss=()=>dialog.close();
 shell.signal?.addEventListener('abort',dismiss,{once:true});
 dialog.addEventListener('close',()=>{
  shell.signal?.removeEventListener('abort',dismiss);
  dialog.remove();
 },{once:true});
 document.body.append(dialog);
 dialog.showModal();
}

export async function openMarketplaceCases(state,source){
 const token=workspaceToken(state),title=t('Pazaryeri talepleri ve iade takibi');
 const shell=notificationDetailShell(state,token,title,'support-detail-dialog');
 const url=(reply=false)=>`/support/market-cases${reply?'/reply':''}?company=${encodeURIComponent(token.company)}`;
 let data;
 try{data=await api(url(),'GET',undefined,{signal:shell.signal});}catch(error){shell.fail(error);return;}
 if(!shell.active())return;
 const activeNames=new Set(storeMarketplaces(state));
 const providerOptions=Object.fromEntries(Object.entries(data.providers).filter(([,name])=>marketplaceVisible(name)&&activeNames.has(name)));
 const filters={active:'Açık ve yanıt bekleyenler',...states};
 const query={provider:'',status:'active',kind:'',text:'',page:0};
 function showList(){
  if(!shell.active())return;
  shell.title(title);
  shell.show(html`<div class="support-toolbar">${data.create&&Object.keys(providerOptions).length?html`<button class="btn primary" type="button" data-new-case>Pazaryeri talebi kaydet</button>`:''}</div>
   <p class="form-help">İptal ve iadeler bağlı pazaryerlerinden gelir. Destek taleplerini ve gelen yanıtları buraya kaydedebilirsiniz.</p>
   <div class="form-grid"><label>Arama<input type="search" name="text" value="${esc(query.text)}" placeholder="Sipariş, talep no veya konu"></label>
   <label>Pazaryeri<select name="provider"><option value="">Tümü</option>${option(providerOptions,query.provider)}</select></label>
   <label>Tür<select name="kind"><option value="">Tümü</option>${option(kinds,query.kind)}</select></label>
   <label>Durum<select name="status">${option(filters,query.status)}</select></label></div>
   <div data-results></div>`);
  const results=shell.body.querySelector('[data-results]');
  function paint(){
   const search=lower(query.text.trim());
   const items=data.items.filter(item=>
    (query.status==='active'?['open','waiting'].includes(item.status):item.status===query.status)&&
    (!query.provider||item.provider===query.provider)&&(!query.kind||item.kind===query.kind)&&
    lower([item.ticket,item.orderNumber,item.subject].join(' ')).includes(search));
   query.page=Math.min(query.page,Math.max(0,Math.ceil(items.length/20)-1));
   const start=query.page*20;
   const rows=items.slice(start,start+20).map((item,i)=>html`<article class="panel support-card"><div class="support-card-meta"><span>${esc(data.providers[item.provider])} · ${t(kinds[item.kind])} · ${esc(item.ticket)}</span><strong>${t(states[item.status])}</strong></div>
   <div class="case-list-entry"><button type="button" class="support-open" data-row="${i}"><strong>${esc(item.subject)}</strong><span>${esc(item.orderNumber||'—')} · ${stamp(item.date)}</span></button>${caseAttachmentBadge(item,i)}</div>
   ${item.sourceStatus?html`<span>Pazaryeri · ${esc(item.sourceStatus)}</span>`:''}
   ${item.history.length?html`<span>${item.history.at(-1).event==='response'?t('Pazaryeri yanıtı'):t('Son not')} · ${esc(item.history.at(-1).note.slice(0,100))}</span>`:''}</article>`).join('');
   results.innerHTML=html`<div class="support-toolbar"><button class="btn" data-prev ${start?'':'disabled'}>Önceki</button><span>${items.length} kayıt</span><button class="btn" data-next ${start+20>=items.length?'disabled':''}>Sonraki</button></div><div class="support-grid">${rows}</div>`;
   results.querySelector('[data-prev]').onclick=()=>{query.page--;paint();};
   results.querySelector('[data-next]').onclick=()=>{query.page++;paint();};
   for(const button of results.querySelectorAll('[data-files-row]'))button.onclick=()=>openCaseAttachments(shell,items[start+Number(button.dataset.filesRow)],token.company);
   for(const button of results.querySelectorAll('[data-row]'))button.onclick=()=>detail(items[start+Number(button.dataset.row)]);
  }
  for(const control of shell.body.querySelectorAll('[name]'))control.oninput=()=>{query[control.name]=control.value;query.page=0;paint();};
  shell.body.querySelector('[data-new-case]')?.addEventListener('click',()=>detail(null));
  paint();
 }
 function detail(item){
  if(!shell.active())return;
  shell.title(item?t(kinds[item.kind]):t('Pazaryeri talebi kaydet'));
  const mail=state.user?.role==='admin'&&searchable(item);
  shell.show(caseDetail(item?data:{...data,providers:providerOptions},item,token.company)+(mail?html`<article class="support-message" data-case-mail><strong>Mağaza postası · Yalnızca yönetici</strong><p role="status">Talep numarası aranıyor…</p><small>İletileri paylaşmadan önce göndereni ve mağazayı doğrulayın. Önizlemeler kayda eklenmez.</small></article>`:''));
  if(mail)void previewCaseMail(shell,token.company,item,shell.body.querySelector('[data-case-mail]'));
  const form=shell.body.querySelector('form');
  let changed=false,saving=false;
  shell.body.querySelector('[data-back-list]').onclick=()=>{if(!saving&&(!changed||window.confirm(t('Kaydedilmemiş değişikliklerden vazgeçilsin mi?'))))showList();};
  const pending=[];
  bindCaseFiles(shell.body,item,pending,()=>form.onchange());
  if(!form)return;
  const {status:tracking,event:operation,note}=form.elements;
  const statusOnly=()=>item&&data.status&&tracking.value!==item.status&&operation.value==='note';
  form.oninput=()=>{changed=true;};
  form.onchange=()=>{
   changed=true;
   note.required=!statusOnly()&&!(pending.length&&operation.value==='note');
   note.placeholder=note.required?'':t('Açıklama isteğe bağlıdır.');
  };
  for(const button of form.querySelectorAll('[data-delete-file]'))button.onclick=async()=>{
   if(saving||!shell.active())return;
   const file=item.attachments.find(entry=>entry.id===button.dataset.deleteFile);
   if(!file)return;
   saving=true;
   const error=form.querySelector('.form-error');
   try{
    const approved=await confirmAction(t('Bu dosya kalıcı olarak silinecek. Devam etmek istiyor musunuz?'),{
     heading:t('Talep ekini sil'),scope:file.name,approveLabel:t('Evet, sil')
    });
    if(!approved||!shell.active()||!form.isConnected)return;
    form.inert=true;
    error.textContent='';
    const {kind,ref,version}=item;
    const saved=await api(url(true),'POST',{kind,ref,version,deleteAttachment:file.id},{confirmed:true});
    if(!shell.active()||!form.isConnected)return;
    Object.assign(item,{attachments:saved.attachments,history:saved.history,version:saved.version,updated:saved.updated});
    if(form.querySelector('.case-preview').dataset.file===file.id)form.querySelector('[data-hide]').click();
    button.closest('.case-file').remove();
    form.insertAdjacentHTML('afterend',historyEntry(saved.history.at(-1)));
    toast(t('Dosya silindi.'));
   }catch(err){if(shell.active())error.textContent=err.message;}
   finally{saving=false;form.inert=false;}
  };
  form.onsubmit=async event=>{
   event.preventDefault();if(saving||!shell.active())return;
   const body={kind:item?.kind||'support',status:item?.status||'open',ref:item?.ref||'',provider:item?.provider||'',version:item?.version||0,...Object.fromEntries(new FormData(form))};
   if(statusOnly()&&!body.note.trim())body.note=t('Takip durumu')+' · '+t(states[item.status])+' → '+t(states[body.status]);
   if(pending.length&&!body.note.trim())body.note=t('Dosya eklendi')+' · '+pending.length;
   const submit=form.querySelector('[type=submit]');
   saving=true;form.inert=true;submit.disabled=true;submit.textContent=t('Kaydediliyor…');
   try{
    if(pending.length)body.attachments=await Promise.all(pending.map(encodeCaseFile));
    if(!shell.active())return;
    const saved=await api(url(Boolean(body.version)),'POST',body);
    if(!shell.active())return;
    data.items=[saved,...data.items.filter(row=>row!==item)];
    detail(saved);toast(t('Takip kaydı güncellendi.'));
   }catch(error){if(shell.active())form.querySelector('.form-error').textContent=error.message;}
   finally{saving=false;form.inert=false;submit.disabled=false;submit.textContent=t('Kaydet');}
  };
 }
 const match=source&&data.items.find(item=>item.kind===source.type&&item.provider===source.providerKey&&(source.dossierRef?source.dossierRef.startsWith(item.ref):item.orderNumber===source.orderNumber&&item.ticket===String(source.claimId??source.id)));
 if(match)detail(match);else showList();
}

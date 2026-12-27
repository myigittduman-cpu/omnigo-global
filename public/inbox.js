import {showDesktopDialog} from './desktop-dialog.js';
import {confirmReply} from './workspace-page-edits.js';
import {html,t} from './i18n.js';
import {selectedInboxStatus,inboxStatusFilters} from './inbox-status.js';
import {showConversation,conversationMarkup,bindConversation} from './inbox-conversation.js';
import {inboxQuestionProviderButtons,inboxQuestionFilters,inboxQuestionList,inboxQuestionPages,questionProviders,selectedQuestionProvider,selectedQuestionSort} from './inbox-question-list.js';
import {api} from './api.js';
import {pageSnapshot} from './workspace-page-cache.js';
import {loadingState,contentError} from './content-state.js';
import {hasTableTextSelection} from './table-text-selection.js';
import {workspaceToken,sameWorkspace} from './workspace-context.js';
import {esc,toast} from './ui.js';
import {showFeedback} from './save-feedback.js';
import {copyTableText} from './table-copy-button.js';
import {bindQuestionReplies} from './inbox-row-reply.js';
import {preserveTablePosition,scrollTableStart} from './table-page-scroll.js';
import {workspaceExportCompany} from './workspace-export-company.js';
import {documentOutputActions} from './document-output-actions.js';

const styles=document.createElement('link');styles.rel='stylesheet';styles.href='/inbox.css';document.head.append(styles);
const hasDraft=state=>Boolean(state.inboxConversation?.draft?.trim()||state.inboxConversation?.files?.length||state.inboxConversation?.sending);
const hasKoctas=state=>state.data?.channels?.some(channel=>channel.name==='Koçtaş'&&channel.status==='active'&&channel.connection!=='not_connected');
const storeQuestions=state=>!state.demo&&state.user?.role==='client'&&state.data?.workspaceAccess?.storeOverview===true&&
 Number(state.company)>0&&Number(state.company)===Number(state.user.companyId)&&Number(state.company)===Number(state.data.company?.id);
const inboxScanSource=state=>{
 if(state.user?.role!=='admin')return null;
 const provider=selectedQuestionProvider(state);
 if(provider==='koctas')return hasKoctas(state)?provider:null;
 return provider==='mediamarkt'&&state.data?.directQuestionSources?.some(
  source=>source.key===provider&&source.status==='available')?provider:null;
};
const paramsFor=(state,company,page=state.inboxPage||0,presentation='table')=>new URLSearchParams({
 company,page,status:selectedInboxStatus(state),
 size:presentation==='table'?String(state.inboxPageSize||10):'50',provider:selectedQuestionProvider(state),q:state.inboxSearch||'',
 sort:selectedQuestionSort(state),presentation,
});
const viewKey=state=>paramsFor(state,state.company).toString();
export const inboxNames={inbox:'Pazaryeri Soruları'};
export const isInbox=view=>Object.hasOwn(inboxNames,view);

export async function loadInbox(state){
 if((state.user?.role!=='admin'&&!storeQuestions(state))||!state.company||!selectedQuestionProvider(state))return false;
 const token=workspaceToken(state),key=viewKey(state),request=(state.inboxRequest||0)+1;
 state.inboxRequest=request;
 if(state.inboxRequestKey!==key)state.inboxData=null;
 const current=()=>sameWorkspace(state,token)&&state.view==='inbox'&&viewKey(state)===key&&state.inboxRequest===request;
 const params=paramsFor(state,token.company);
 try{
  const data=await api('/inbox/notifications?'+params);
  if(!current())return false;
  if(!data.items.length&&(state.inboxPage||0)>0){
   state.inboxPage=Math.max(0,Math.ceil((data.total||0)/(state.inboxPageSize||10))-1);
   return loadInbox(state);
  }
  state.inboxData=data;state.inboxRequestKey=key;
  if(storeQuestions(state)){state.inboxError='';return true;}
  if(data.available!==false)pageSnapshot(state,'inbox',['inboxData','inboxRequestKey']).save({inboxData:data,inboxRequestKey:key});
  state.inboxError='';
  const open=state.inboxConversation;
  if(!open||hasDraft(state)||open.record.jobs.some(job=>['pending','running'].includes(job.state)))return true;
  const record=await api('/inbox/threads/'+open.record.id+'?company='+token.company);
  if(current()&&state.inboxConversation===open&&!hasDraft(state))open.record=record;
  return current();
 }catch(error){
  if(!current())return false;
  state.inboxError=error.message;
  if([401,403,404].includes(error.status)){state.inboxData=null;pageSnapshot(state,'inbox',['inboxData']).save(state);}
  if(error.status===401)throw error;
  return true;
 }
}

export function inboxPage(state){
 if(!state.inboxData&&state.user?.role==='admin'){
  const saved={};pageSnapshot(state,'inbox',['inboxData','inboxRequestKey']).restore(saved);
  if(saved.inboxRequestKey===viewKey(state))Object.assign(state,{inboxData:saved.inboxData,inboxRequestKey:saved.inboxRequestKey});
 }
 return html`<section class="marketplace-questions" data-marketplace-questions>
 <div data-inbox-list>${inboxContent(state)}</div>
 <dialog class="inbox-detail-panel" id="inbox-question-detail" aria-label="Soru ayrıntısı">
  <button type="button" class="text-btn inbox-dialog-close" data-close-inbox-dialog aria-label="Soru ayrıntısını kapat">×</button>
  <p class="inbox-dialog-warning form-error" data-inbox-dialog-warning role="alert" hidden></p>
  <div class="inbox-dialog-body" data-inbox-dialog-body></div>
 </dialog>
</section>`;
}


function sizeInboxFilterColumns(list){
 const panel=list.querySelector('.inbox-filter-panel');
 if(!panel)return;
 const providers=panel.querySelector('.inbox-provider-filters')?.childElementCount??0;
 panel.style.setProperty('--inbox-column-count',String(Math.max(4,providers)));
}

export function bindInboxPage(root,state){
 const host=root.querySelector('[data-marketplace-questions]');if(!host)return;
 const list=host.querySelector('[data-inbox-list]');
 sizeInboxFilterColumns(list);
 host.addEventListener('error',event=>{
  if(event.target.matches?.('.inbox-product-image img'))event.target.hidden=true;
 },true);
 const token=workspaceToken(state);
 const current=()=>host.isConnected&&state.view==='inbox'&&sameWorkspace(state,token);
 const usingList=()=>host.contains(document.activeElement)&&document.activeElement?.matches('textarea,input,select')
  ||hasTableTextSelection(host)||hasDraft(state)||!!state.inboxOpening;
 const paint=()=>{
  if(!current())return;
  const next=inboxContent(state);
  if(host.inboxMarkup!==next){
   const restoreScroll=preserveTablePosition(list);
   const active=document.activeElement;
   const activeThread=host.contains(active)?active.dataset.inboxThread:null;
   const activeProvider=host.contains(active)?active.dataset.inboxProviderFilter:undefined;
   const activeReply=active?.closest('[data-inbox-row-reply]');
   const replyId=active?.matches('textarea')&&list.contains(activeReply)?activeReply.dataset.inboxRowReply:null;
   const selection=replyId?[active.selectionStart,active.selectionEnd,active.selectionDirection]:null;
   host.inboxMarkup=next;list.innerHTML=next;
   sizeInboxFilterColumns(list);
   restoreScroll();
   if(activeThread)host.querySelector('[data-inbox-thread="'+activeThread+'"]')?.focus({preventScroll:true});
   if(activeProvider!==undefined)host.querySelector('[data-inbox-provider-filter="'+activeProvider+'"]')?.focus({preventScroll:true});
   if(replyId){
    const field=list.querySelector('[data-inbox-row-reply="'+replyId+'"] textarea:not(:disabled)');
    if(field){field.focus({preventScroll:true});field.setSelectionRange(...selection);}
   }
  }
  bindInbox(host,state,paint);
 };
 let pending;
 const refresh=({passive=false}={})=>{
  if(!current()||(passive&&(usingList()||sameWorkspace(state,state.inboxManualRefresh||{}))))return;
  if(pending)return pending;
  pending=loadInbox(state).then(applied=>{
   if(!applied||!current()||(passive&&usingList()))return false;
   paint();return true;
  })
   .finally(()=>{pending=null;});
  return pending;
 };
 host.inboxMarkup=inboxContent(state);
 list.addEventListener('change',async event=>{
  if(!event.target.matches('[data-table-size]')||!current())return;
  state.inboxPageSize=Number(event.target.value);state.inboxPage=0;
  if(pending)await pending;
  if(current())await refresh();
 });
 host.inboxPaint=paint;
 host.inboxRefresh=()=>refresh({passive:true});
 host.pageRefresh=async()=>{
  if(sameWorkspace(state,state.inboxManualRefresh||{}))return false;
  if(!await refresh())return false;
  if(state.inboxError||state.inboxData?.available===false)throw new Error(state.inboxError||t('Soru listesi şu anda alınamıyor.'));
  return true;
 };
 bindInbox(host,state,paint);
 if(inboxScanSource(state))void scanInbox(state,false);
 void refresh().catch(error=>{if(current())toast(error.message);});
}

export function inboxContent(state){
 const data=state.inboxRequestKey&&state.inboxRequestKey!==viewKey(state)?null:state.inboxData;
 const available=Boolean(selectedQuestionProvider(state));
 const shown=data?.items.length||0,start=shown?(state.inboxPage||0)*(state.inboxPageSize||10)+1:0,total=data?.total??shown;
 return html`<div class="inbox-controls inbox-filter-panel workspace-control-panel">
  <div class="inbox-controls-head">
   ${inboxStatusFilters(state)}
   <button class="btn" type="button" data-inbox="local" ${!available||sameWorkspace(state,state.inboxManualRefresh||{})?'disabled':''}>Listeyi yenile</button>
  </div>
  ${inboxQuestionProviderButtons(state)}
 </div>
 ${state.inboxError?contentError(state.inboxError):''}
 <div class="inbox-workspace">
  <section class="inbox-list-panel" aria-label="Pazaryeri soruları listesi">
   <div class="inbox-list-tools"><p role="status">${shown?html`<strong>${start}–${start+shown-1}</strong> / ${total} kayıt`:available&&(data||!state.inboxError)?t(data?'0 kayıt':'Sorular yükleniyor…'):''}</p>
    <div class="inbox-toolbar">
     ${storeQuestions(state)?'':documentOutputActions({excel:{attr:'data-inbox',value:'download',disabled:!shown||state.inboxDownloading,label:state.inboxDownloading?'Hazırlanıyor…':undefined}})}
    </div>
   </div>
   ${inboxQuestionFilters(state)}
   <div class="inbox-list-scroll">${available?inboxQuestionList(data,state):html`<p class="inbox-empty" role="status">Bu mağazada soru bağlantısı bulunmuyor.</p>`}</div>
   ${inboxQuestionPages(data,state.inboxPage||0,state.inboxPageSize||10)}
  </section>
 </div>`;
}

export async function scanInbox(state,notify=true){
 if(state.user?.role!=='admin')return false;
 const token=workspaceToken(state);
 const mediaMarkt=inboxScanSource(state)==='mediamarkt';
 try{
  const result=await api((mediaMarkt?'/inbox/scan-mediamarkt':'/inbox/scan')+'?company='+token.company,'POST',{});
  if(!result.jobId)throw new Error(t('Soru kontrolü sıraya alınamadı.'));
  if(notify&&sameWorkspace(state,token))showFeedback(t('Soru kontrolü sıraya alındı.'),{kind:'pending'});
  return true;
 }catch(error){if(notify&&sameWorkspace(state,token))showFeedback(error.message,{kind:'error'});return error;}
}

async function refreshInboxManually(button,state,render,token){
 if(!selectedQuestionProvider(state)||sameWorkspace(state,state.inboxManualRefresh||{}))return;
 const key=viewKey(state);
 const current=()=>sameWorkspace(state,token)&&state.view==='inbox'&&viewKey(state)===key;
 state.inboxManualRefresh=token;
 button.disabled=true;
 let feedback;
 try{
  const scan=inboxScanSource(state)?await scanInbox(state,false):null;
  if(!current()||!await loadInbox(state)||!current())return;
  if(state.inboxError||state.inboxData?.available===false){
   feedback={message:state.inboxError||t('Soru listesi şu anda alınamıyor.'),kind:'error'};
  }else if(scan instanceof Error){
   feedback={message:scan.message,kind:'error'};
  }else if(scan===true){
   feedback={message:t('Liste yenilendi. Soru kontrolü sıraya alındı.'),kind:'pending'};
  }else feedback={message:t('Liste yenilendi.'),kind:'success'};
 }catch(error){feedback={message:error.message,kind:'error'};}
 finally{
  if(state.inboxManualRefresh===token)state.inboxManualRefresh=null;
  if(button.isConnected)button.disabled=false;
  if(current()&&feedback){render();showFeedback(feedback.message,{kind:feedback.kind,force:true});}
 }
}
export async function conversation(id,readId,state,render){return showConversation(id,readId,state,render,loadInbox);}

function bindInboxDetail(root,state,render){
 const dialog=root.querySelector('#inbox-question-detail');
 if(!dialog){bindConversation(root,state,render,loadInbox);return;}
 const body=dialog.querySelector('[data-inbox-dialog-body]');
 const warning=dialog.querySelector('[data-inbox-dialog-warning]');
 const thread=state.inboxOpening||state.inboxConversation?.record.id;
 const detail=state.inboxOpening?loadingState('Soru ayrıntısı yükleniyor…',{compact:true}):
  state.inboxConversation?conversationMarkup(state.inboxConversation):'';
 if(detail!==body.inboxMarkup){
  const conversationTop=body.querySelector('.inbox-dialog-history')?.scrollTop;
  const active=document.activeElement;
  body.inboxMarkup=detail;
  body.innerHTML=detail;
  warning.hidden=true;
  warning.textContent='';
  const messages=body.querySelector('.inbox-dialog-history');
  if(messages&&conversationTop!==undefined)messages.scrollTop=conversationTop;
  if(active?.matches('[data-question-heading]'))body.querySelector('[data-question-heading]')?.focus({preventScroll:true});
 }
 if(thread&&!dialog.open)showDesktopDialog(dialog);
 if(!thread&&dialog.open)dialog.close();
 bindConversation(root,state,render,loadInbox);
 if(!thread)return;
 dialog.canLeaveWorkspace=()=>confirmReply(state);
 const dismiss=async()=>{
  if(dialog.open)await closeInboxDetail(root,state,render);
 };
 dialog.querySelector('[data-close-inbox-dialog]').onclick=dismiss;
 const back=body.querySelector('[data-close-conversation]');
 if(back)back.onclick=dismiss;
 dialog.oncancel=event=>{
  event.preventDefault();
  const expanded=dialog.querySelector('[data-reply-templates-toggle][aria-expanded=true]');
  if(expanded){expanded.click();expanded.focus({preventScroll:true});return;}
  dismiss();
 };
 const outside=event=>{
  if(event.target!==dialog)return false;
  const box=dialog.getBoundingClientRect();
  return event.clientX<box.left||event.clientX>=box.right||event.clientY<box.top||event.clientY>=box.bottom;
 };
 let pressedOutside=false;
 dialog.onpointerdown=event=>{pressedOutside=outside(event);};
 dialog.onclick=event=>{
  if(pressedOutside&&outside(event))dismiss();
  pressedOutside=false;
 };
}

export function bindInbox(root,state,render){
 if(state.user?.role==='admin'){
  bindInboxDetail(root,state,render);
 }
 if(state.user?.role==='admin'||storeQuestions(state))bindQuestionReplies(root,state,render,loadInbox);
 root.querySelectorAll('[data-inbox-message-copy],[data-inbox-product-copy]').forEach(button=>button.onclick=async()=>{
  const product=button.dataset.inboxProductCopy;
  try{await copyTableText(JSON.parse(product??button.dataset.inboxMessageCopy));toast(t(product?'Kopyalandı':'Mesaj kopyalandı.'));}
  catch(error){toast(error.message);}
 });
 const form=root.querySelector('[data-inbox-filters]');
 if(!form)return;
 const apply=async()=>{
  if(hasDraft(state)){toast(t('Önce yanıtınızı gönderin veya taslağı temizleyin.'));return;}
  const token=workspaceToken(state);
  const previousProvider=selectedQuestionProvider(state);
  state.inboxSearch=form.elements.q.value.trim();
  state.inboxProvider=form.elements.provider.value;
  state.inboxSort=form.elements.sort.value;
  state.inboxPage=0;state.inboxConversation=null;state.inboxOpening=null;
  if(previousProvider!==selectedQuestionProvider(state)&&inboxScanSource(state))void scanInbox(state,false);
  try{if(await loadInbox(state)&&sameWorkspace(state,token)){
   render();root.querySelector('[data-inbox-filters] [type="submit"]')?.focus({preventScroll:true});
  }}
  catch(error){toast(error.message);}
 };
 form.onsubmit=event=>{event.preventDefault();void apply();};
}

async function closeInboxDetail(root,state,render){
 const token=workspaceToken(state);
 const thread=state.inboxOpening||state.inboxConversation?.record.id;
 if(!await confirmReply(state)||!sameWorkspace(state,token)||state.view!=='inbox'||thread!==(state.inboxOpening||state.inboxConversation?.record.id))return;
 state.inboxOpening=null;state.inboxConversation=null;render();
 if(thread)root.querySelector('[data-inbox-thread="'+thread+'"]')?.focus({preventScroll:true});
}

async function downloadInbox(state,render){
 if(state.inboxDownloading||!state.inboxData?.items.length)return;
 const token=workspaceToken(state),key=viewKey(state);
 const current=()=>state.view==='inbox'&&sameWorkspace(state,token)&&viewKey(state)===key;
 state.inboxDownloading=true;render();
 try{
  const {downloadInboxWorkbook}=await import('./inbox-question-download.js');
  if(current())await downloadInboxWorkbook(paramsFor(state,token.company,0,'download'),current,workspaceExportCompany(state,token.company));
 }
 finally{if(sameWorkspace(state,token)){state.inboxDownloading=false;render();}}
}

export async function inboxClick(el,state,render){
 if(state.user?.role!=='admin'&&(!storeQuestions(state)||el.dataset.inboxThread||!['local','provider','page','status'].includes(el.dataset.inbox)))return;
 try{
  if(el.dataset.inbox==='close-detail'){const root=el.closest('[data-marketplace-questions]');if(root)await closeInboxDetail(root,state,render);return;}
  if(hasDraft(state)){toast(t('Önce yanıtınızı gönderin veya taslağı temizleyin.'));return;}
  if(el.dataset.inboxThread){await conversation(Number(el.dataset.inboxThread),Number(el.dataset.inboxRead)||null,state,render);return;}
  const action=el.dataset.inbox,token=workspaceToken(state);
  if(!action)return;
  if(action==='local'){await refreshInboxManually(el,state,render,token);return;}
  if(action==='download'){await downloadInbox(state,render);return;}
  if(action==='provider'&&(!questionProviders(state).some(([key])=>key===el.dataset.inboxProviderFilter)
   ||selectedQuestionProvider(state)===el.dataset.inboxProviderFilter&&selectedInboxStatus(state)==='waiting'))return;
  if(['page','status','provider'].includes(action)){state.inboxConversation=null;state.inboxOpening=null;}
  if(action==='provider'){state.inboxProvider=el.dataset.inboxProviderFilter;state.inboxStatus='waiting';state.inboxPage=0;}
  if(action==='status'){state.inboxStatus=el.dataset.inboxStatus;state.inboxPage=0;}
  if(action==='page')state.inboxPage=Math.max(0,Number(el.dataset.inboxPage)||0);
  if(action==='provider'&&inboxScanSource(state))void scanInbox(state,false);
  const root=el.closest('[data-marketplace-questions]');
  const applied=await loadInbox(state);
  if(!applied||!sameWorkspace(state,token))return;
  render();
  if(action==='page'){
   scrollTableStart(root,'.inbox-question-table');
   root?.querySelector('.inbox-pagination [aria-current=page]')?.focus({preventScroll:true});
  }
 }catch(error){toast(error.message);}
}

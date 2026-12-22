import {draftValues} from './dialog-drafts.js';
import {confirmPendingChanges} from './pending-changes.js';
import {t} from './i18n.js';
import {workspaceToken,sameWorkspace} from './workspace-context.js';
import {bindListingPriceDrafts} from './listing-price-drafts.js';

const bindings=new WeakMap();
const pageForms=new WeakMap();
const savedReplies=new WeakMap();
const snapshot=form=>JSON.stringify(draftValues(form));

// Search, sorting, pagination and read-only filters are not records.
export function watchPageEdits(app,enabled,state){
 bindListingPriceDrafts(app,state);
 bindings.get(app)?.abort();
 bindings.delete(app);
 if(!enabled)return;
 const main=app.querySelector?.('.main');
 const controller=new AbortController(),forms=pageForms.get(main)??new Map();
 if(main)pageForms.set(main,forms);
 const options={capture:true,signal:controller.signal};
 const capture=event=>{
  const form=event.target.form;
  if(!form||form.closest('dialog,[inert],[data-shipments]')||!form.closest('.main')||
     form.matches('[data-inline-edit],[data-inline-reply],[role=search]')||forms.has(form))return;
  if(form.matches('form.form-grid')||form.querySelector('[type=submit][data-save]'))forms.set(form,snapshot(form));
 };
 for(const event of ['focusin','pointerdown','beforeinput'])app.addEventListener(event,capture,options);
 const binding={forms,state,token:workspaceToken(state),abort:()=>controller.abort()};
 bindings.set(app,binding);
}

function pendingRows(state){
 if(state.view!=='inbox')return [];
 return [...(state.inboxRowReplies||[])].filter(([,row])=>(row.body?.trim()||row.savedBody)&&row.body!==row.savedBody&&
  (!row.phase||['failed','cancelled','rejected'].includes(row.phase)));
}

export async function confirmPageEdits(app){
 const binding=bindings.get(app);
 if(!binding)return true;
 const {forms,state,token}=binding;
 const current=()=>binding===bindings.get(app)&&sameWorkspace(state,token);
 if(binding.pending)return binding.pending;
 const confirm=async()=>{
  for(const form of app.querySelectorAll('.main form[data-inline-edit]')){
   if(form.closest('dialog'))continue;
   if(await form.confirmLeaveInlineEdit?.()===false||!current())return false;
  }
  const rows=pendingRows(state);
  if(rows.length&&!await confirmPendingChanges({current,
   changes:[t('Pazaryeri yanıtları bu oturumda taslak olarak saklanır. Yanıtlar gönderilmez.')],
   save:()=>{for(const [,row] of rows)row.savedBody=row.body;return true;},
   discard:()=>{
    for(const [id,row] of rows)if(state.inboxRowReplies.get(id)===row){
     if(row.savedBody)row.body=row.savedBody;else state.inboxRowReplies.delete(id);
    }
    return true;
   }
  }))return false;
  for(const [form,before] of forms){
   if(!form.isConnected||snapshot(form)===before)continue;
   const ok=await confirmPendingChanges({current:()=>current()&&form.isConnected,
    changes:[form.getAttribute('aria-label')||app.querySelector('.workspace-page-title')?.textContent||t('Form alanı')],
    save:async()=>{
     const button=form.querySelector('[type=submit],[data-save]');
     if(!button||button.disabled||!form.checkValidity()||form.onsubmit?.constructor.name!=='AsyncFunction'||
        !button.matches('[data-save]')&&!/^(Kaydet|Save|Speichern)/i.test(button.textContent.trim())){
      throw new Error(t('Vazgeç ile forma dönüp bu işlemi kendi Kaydet düğmesinden tamamlayın.'));
     }
     const result=await form.onsubmit(new SubmitEvent('submit',{cancelable:true,submitter:button}));
     if(result===false||form.querySelector('.form-error,[role=alert]')?.textContent?.trim())return false;
     forms.delete(form);return true;
    },
    discard:()=>true
   });
   if(!ok||!current())return false;
  }
  return current();
 };
 binding.pending=confirm().finally(()=>{binding.pending=null;});
 return binding.pending;
}

// Replies are never sent by navigation. Retain a draft only within its account and store context.
export function restoreReply(state,id){
 const entry=savedReplies.get(state);
 if(!entry||!sameWorkspace(state,entry.token))return;
 const saved=entry.items.get(String(id));
 if(saved)return {...saved,files:saved.files.slice()};
}

export async function confirmReply(state){
 const conversation=state.inboxConversation;
 if(!conversation)return true;
 if(conversation.sending)return false;
 const id=String(conversation.record.id),token=workspaceToken(state);
 const existing=restoreReply(state,id);
 const body=conversation.draft??'',files=conversation.files??[];
 const clear=()=>{savedReplies.get(state)?.items.delete(id);return true;};
 if(!existing&&!body.trim()&&!files.length)return true;
 if(existing&&body===existing.draft&&JSON.stringify(files)===JSON.stringify(existing.files))return true;
 return confirmPendingChanges({
  current:()=>sameWorkspace(state,token)&&state.inboxConversation===conversation,
  changes:[t('Yanıt bu oturumda taslak olarak saklanır. Pazaryerine gönderilmez.')],
  save:()=>{
   if(!body.trim()&&!files.length)return clear();
   const entry=savedReplies.get(state);
   if(!entry||!sameWorkspace(state,entry.token))savedReplies.set(state,{token,items:new Map()});
   savedReplies.get(state).items.set(id,{draft:body,files:files.slice(),requestId:conversation.requestId});
   return true;
  },
  discard:()=>true
 });
}
export function forgetReply(state,id){savedReplies.get(state)?.items.delete(String(id));}

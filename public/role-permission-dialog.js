import {applyPermissionChoice} from './permission-grant-choice.js';
import {isDialogCancel} from './dialog-cancel.js';
import {confirmPendingChanges} from './pending-changes.js';
import {motionReduced} from './motion.js';
import {beginSaveFeedback,finishSaveFeedback} from './save-feedback.js';
import {html,t} from './i18n.js';
import {esc} from './ui.js';

/** A modal draft is isolated from the parent form until the save succeeds. */
export function openRolePermissionDialog({trigger,title,roleLabel,page,options,rights,current,save}){
 const doc=trigger.ownerDocument,dialog=doc.createElement('dialog');
 const draft={[page]:{...rights}};
 dialog.className='role-permission-dialog';
 dialog.setAttribute('aria-labelledby','role-permission-title');
 dialog.innerHTML=html`<form class="role-permission-editor">
  <header class="role-permission-heading"><div><p>${esc(roleLabel)}</p><h2 id="role-permission-title">${esc(title)} · İşlem izinleri</h2></div>
   <button type="button" class="btn" data-role-permission-close aria-label="Kapat" autofocus>×</button></header>
  <div class="role-permission-options">
   ${options.map(([action,label])=>html`<label><input type="checkbox" value="${esc(action)}"><span>${esc(t(label))}</span></label>`).join('')}
   ${rights.view?'':'<p class="form-help">'+esc(t('İşlem izinlerini düzenlemek için bu menünün görüntüleme iznini açın.'))+'</p>'}
  </div>
  <footer class="role-permission-footer"><p class="form-error" role="alert"></p><button type="submit" class="btn primary">Kaydet</button></footer>
 </form>`;
 const form=dialog.querySelector('form'),closeButton=form.querySelector('[data-role-permission-close]');
 const inputs=[...form.querySelectorAll('input[type=checkbox]')],submit=form.querySelector('[type=submit]'),error=form.querySelector('[role=alert]');
 let handling=false,saving=false,closing=false,opened;
 const active=()=>dialog.open&&current();
 const changed=()=>options.some(([action])=>Boolean(draft[page][action])!==Boolean(rights[action]));
 const onUnload=event=>{if(active()&&(saving||changed()))event.preventDefault();};
 function sync(){
  for(const input of inputs){input.checked=Boolean(draft[page][input.value]);input.disabled=saving||closing||!draft[page].view;}
  closeButton.disabled=saving||closing;
  submit.disabled=saving||closing||!changed();
 }
 async function persist(){
  if(!active()||saving||closing)return false;
  if(!changed())return true;
  saving=true;error.textContent='';sync();
  const feedback=beginSaveFeedback();let saved=false;
  try{await save(draft[page]);saved=true;return true;}
  catch(failure){if(active())error.textContent=failure.message;throw failure;}
  finally{saving=false;sync();finishSaveFeedback(feedback,saved);}
 }
 async function close(){
  if(closing)return;
  closing=true;sync();opened?.cancel();
  if(!motionReduced(doc.documentElement)&&dialog.animate){
   await dialog.animate([{opacity:1},{opacity:0}],{duration:140,easing:'ease-in',fill:'forwards'}).finished.catch(()=>{});
  }
  if(dialog.open)dialog.close();
 }
 async function dismiss(){
  if(handling||saving||closing)return;
  handling=true;
  try{
   if(active()&&changed()&&!await confirmPendingChanges({
    changes:[title],current:active,save:persist,discard:()=>true,
   }))return;
   await close();
  }finally{handling=false;}
 }
 form.addEventListener('change',event=>{
  if(!inputs.includes(event.target))return;
  applyPermissionChoice(draft,page,event.target.value,event.target.checked);error.textContent='';sync();
 });
 form.onsubmit=async event=>{
  event.preventDefault();if(handling)return;
  try{if(await persist())await close();}catch{ /* The error stays in the editor. */ }
 };
 closeButton.onclick=dismiss;
 dialog.addEventListener('cancel',event=>{if(isDialogCancel(event,dialog)){event.preventDefault();void dismiss();}});
 dialog.addEventListener('close',()=>{
  doc.defaultView.removeEventListener('beforeunload',onUnload);
  dialog.remove();if(trigger.isConnected)trigger.focus({preventScroll:true});
 },{once:true});
 sync();doc.body.append(dialog);dialog.showModal();
 doc.defaultView.addEventListener('beforeunload',onUnload);
 if(!motionReduced(doc.documentElement))opened=dialog.animate?.([{opacity:0},{opacity:1}],{duration:140,easing:'ease-out'});
 return dialog;
}

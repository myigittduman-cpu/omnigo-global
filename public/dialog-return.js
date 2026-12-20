import {canLeaveDialogDrafts} from './dialog-drafts.js';
import {t} from './i18n.js';

/** Wait for the old dialog's close handlers before reusing the shared dialog node. */
export async function closeDialogThen(dialog,next){
 if(!dialog.open||!await canLeaveDialogDrafts()||!dialog.open)return false;
 dialog.dispatchEvent(new Event('omnigo-dialog-navigation'));
 await new Promise(resolve=>{dialog.addEventListener('close',resolve,{once:true});dialog.close();});
 await next?.();return true;
}
export function bindManagementBack(dialog,onBack){
 const management=dialog.querySelector('.management-screen-back');
 const header=management||dialog.querySelector(':scope > .dialog-head > [data-workspace-page-back]');
 if(!header)return ()=>{};
 const previous=header.onclick;
 // Give an inline detail or wizard step first refusal before leaving the workspace page.
 const route=management?onBack:async()=>{
  if(!dialog.open||!await canLeaveDialogDrafts()||!dialog.open||!dialog.contains(header))return;
  if(dialog.dispatchEvent(new Event('omnigo-dialog-dismiss',{cancelable:true})))return onBack();
 };
 header.onclick=route;
 return ()=>{if(header.onclick===route)header.onclick=previous;};
}
export function addDialogBack(dialog,next,label='Geri'){
 const button=document.createElement('button');button.type='button';button.className='btn dialog-back';button.textContent='← '+t(label);
 dialog.querySelector('.dialog-body').prepend(button);button.onclick=async()=>{if(next?.restoresDialog){if(await canLeaveDialogDrafts())next();}else await closeDialogThen(dialog,next);};
 bindManagementBack(dialog,()=>button.click());
 return button;
}

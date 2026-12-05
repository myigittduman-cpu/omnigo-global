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
 const header=dialog.querySelector('.management-screen-back');
 if(!header)return ()=>{};
 const previous=header.onclick;
 header.onclick=onBack;
 return ()=>{if(header.onclick===onBack)header.onclick=previous;};
}
export function addDialogBack(dialog,next,label='Geri'){
 const button=document.createElement('button');button.type='button';button.className='btn dialog-back';button.textContent='← '+t(label);
 dialog.querySelector('.dialog-body').prepend(button);button.onclick=async()=>{if(next?.restoresDialog){if(await canLeaveDialogDrafts())next();}else await closeDialogThen(dialog,next);};
 bindManagementBack(dialog,()=>button.click());
 return button;
}

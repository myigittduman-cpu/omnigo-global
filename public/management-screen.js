import {openDialog} from './ui.js';
import {t} from './i18n.js';

export function openManagementScreen(screen,title,content,options={}){
 if(!screen)return openDialog(title,content,options);
 const dialog=openDialog(title,content,{...options,className:(options.className||'')+' management-fullscreen'});
 const head=dialog.querySelector('.dialog-head'),back=head.querySelector('.close');
 back.classList.add('btn','management-screen-back');
 back.textContent='← '+t('Geri dön');
 back.setAttribute('aria-label',t('Geri dön'));
 head.prepend(back);
 let navigating=false;
 const next=()=>{if(dialog.contains(head))navigating=true;};
 dialog.addEventListener('omnigo-dialog-navigation',next,{once:true});
 dialog.addEventListener('close',()=>{
  dialog.removeEventListener('omnigo-dialog-navigation',next);
  if(!dialog.open&&dialog.contains(head)&&!navigating)void Promise.resolve().then(()=>screen.onReturn?.());
 },{once:true});
 return dialog;
}

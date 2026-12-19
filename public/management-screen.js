import {openDialog} from './ui.js';
import {t} from './i18n.js';

function retainStoreContext(head,body){
 let caption=null;
 const update=()=>{
  const select=body.querySelector('[data-management-company],[data-permission-store]');
  const option=select?.selectedOptions?.[0];
  const hidden=select?.closest('[hidden]');
  if(!hidden||!option?.value){caption?.remove();caption=null;return;}
  if(!caption){
   caption=body.ownerDocument.createElement('span');
   caption.className='management-hidden-store';
   head.append(caption);
  }
  caption.textContent=t('Mağaza')+' · '+option.textContent;
 };
 const observer=new MutationObserver(update);
 observer.observe(body,{childList:true,subtree:true,attributes:true,attributeFilter:['hidden']});
 update();
 return ()=>observer.disconnect();
}

export function openManagementScreen(screen,title,content,options={}){
 if(!screen)return openDialog(title,content,options);
 const dialog=openDialog(title,content,{...options,dismissWithinDialog:true,className:(options.className||'')+' management-fullscreen'});
 const head=dialog.querySelector('.dialog-head'),back=head.querySelector('.close');
 back.classList.add('btn','management-screen-back');
 if(!dialog.hasAttribute('data-workspace-page')){
  back.textContent='← '+t('Geri dön');
  back.setAttribute('aria-label',t('Geri dön'));
  head.prepend(back);
 }
 const stopContext=retainStoreContext(head,dialog.querySelector('.dialog-body'));
 let navigating=false;
 const next=()=>{stopContext();if(dialog.contains(head))navigating=true;};
 dialog.addEventListener('omnigo-dialog-navigation',next,{once:true});
 dialog.addEventListener('close',()=>{
  stopContext();
  dialog.removeEventListener('omnigo-dialog-navigation',next);
  if(!dialog.open&&dialog.contains(head)&&!navigating)void Promise.resolve().then(()=>screen.onReturn?.());
 },{once:true});
 return dialog;
}

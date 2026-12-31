import {closeWorkspacePages,openWorkspacePages,showWorkspacePage,suspendWorkspacePage} from './desktop-dialog.js';
import {canLeaveDialogDrafts} from './dialog-drafts.js';
import {t} from './i18n.js';

function pageTitle(dialog){
 const heading=dialog.querySelector('[data-workspace-heading] :is(h1,h2,h3),.dialog-head h2,#dialogTitle');
 return heading?.textContent.trim()||dialog.getAttribute('aria-label')||t('Ayrıntılar');
}

// Keep inactive editors connected for outstanding reads, but outside document
// queries, the global dialog registry and the active page's focus order.
export function createTabDialogs({onOpen,onClose,doc=document}){
 const parked=new Map();
 let current=null,sequence=0;
 function notify(page){
  if(current!==page||!page.dialog.open)return;
  const title=pageTitle(page.dialog);
  if(page.title===title)return;
  page.title=title;
  onOpen(page);
 }
 function forget(page){
  page.observer.disconnect();
  page.dialog.removeEventListener('close',page.closed);
  if(current===page)current=null;
  parked.get(page.key)?.host.remove();
  parked.delete(page.key);
 }
 function opened({detail:dialog}){
  if(!dialog?.open||dialog.dataset.workspacePage!=='root'||current?.dialog===dialog)return;
  if(current){const old=current;forget(old);onClose(old.key);}
  const page={dialog,key:'dialog:'+(++sequence)};
  page.closed=()=>{
   if(dialog.open)return;
   forget(page);
   onClose(page.key);
  };
  current=page;
  dialog.addEventListener('close',page.closed);
  page.observer=new MutationObserver(()=>notify(page));
  page.observer.observe(dialog,{childList:true,characterData:true,subtree:true});
  notify(page);
 }
 function park(){
  if(!current||!current.dialog.open)return null;
  const page=current,dialog=page.dialog;
  const host=doc.createElement('div'),root=host.attachShadow({mode:'closed'});
  host.hidden=true;host.inert=true;
  // Release child layers first so each parent recovers its original inert state.
  const stack=openWorkspacePages();
  if(stack.at(-1)!==dialog)return null;
  const children=stack.slice(0,-1).map(child=>({child,scroll:child.scrollTop,inside:dialog.contains(child)}));
  const saved={page,host,scroll:dialog.scrollTop,focus:doc.activeElement,children};
  saved.offsets=Array.from(dialog.querySelectorAll?.('[data-workspace-tab-scroll]')??[],
   el=>[el,el.scrollLeft,el.scrollTop]);
  for(const {child} of children)suspendWorkspacePage(child);
  if(!suspendWorkspacePage(dialog))return null;
  current=null;
  page.observer.disconnect();
  if(dialog.id==='dialog'){
   const spare=doc.createElement('dialog');
   spare.id='dialog';
   spare.setAttribute('aria-labelledby','dialogTitle');
   dialog.before(spare);
  }
  doc.body.append(host);
  root.append(dialog);
  for(const {child,inside} of children)if(!inside)root.append(child);
  parked.set(page.key,saved);
  return saved;
 }
 function resume(saved){
  if(!saved||current||parked.get(saved.page.key)!==saved)return false;
  const {page,host,scroll,focus}=saved,{dialog}=page;
  if(!dialog.open||!doc.querySelector('#app .workspace'))return false;
  const spare=dialog.id==='dialog'&&doc.getElementById('dialog');
  if(spare?.open)return false;
  if(spare)spare.replaceWith(dialog);
  else doc.body.append(dialog);
  const layers=saved.children.slice().reverse().filter(({child})=>child.open);
  for(const {child,inside} of layers)if(!inside)doc.body.append(child);
  host.remove();
  parked.delete(page.key);
  current=page;
  showWorkspacePage(dialog,{resuming:true});
  page.observer.observe(dialog,{childList:true,characterData:true,subtree:true});
  dialog.scrollTop=scroll;
  for(const [el,x,y] of saved.offsets){el.scrollLeft=x;el.scrollTop=y;}
  for(const {child,scroll} of layers){
   showWorkspacePage(child,{resuming:true});
   child.scrollTop=scroll;
  }
  if((layers.at(-1)?.child??dialog).contains(focus))focus.focus({preventScroll:true});
  notify(page);
  return true;
 }
 async function close(){
  const page=current;
  if(!page||!await canLeaveDialogDrafts({home:true,withinDialog:true})||page!==current)return false;
  closeWorkspacePages();
  if(!page.dialog.open&&current===page){
   suspendWorkspacePage(page.dialog);
   page.closed();
  }
  return !page.dialog.open;
 }
 function reset(){
  for(const {page,children} of [...parked.values()]){
   for(const {child} of children){
    child.dispatchEvent(new Event('omnigo-dialog-navigation'));
    child.close();
   }
   page.dialog.dispatchEvent(new Event('omnigo-dialog-navigation'));
   forget(page);
   page.dialog.close();
  }
  if(current){
   const page=current;
   forget(page);
   if(openWorkspacePages().includes(page.dialog))closeWorkspacePages();
  }
 }
 doc.addEventListener('omnigo-workspace-page-open',opened);
 return {active:()=>current,park,resume,close,reset};
}

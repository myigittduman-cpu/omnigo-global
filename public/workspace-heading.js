import {t} from './i18n.js';

// The compact bar keeps the same footprint. Hysteresis also absorbs top-edge bounce on touch screens.
export function compactHeading(top,wasCompact){
 return top>20||(wasCompact&&top>3);
}

export function prepareDialogHeading(dialog,back){
 const doc=dialog.ownerDocument;
 let head=back.parentElement;
 if(head===dialog){
  head=doc.createElement('header');
  const title=doc.createElement('h2');
  title.textContent=dialog.getAttribute('aria-label')||t('Pazaryeri Soruları');
  back.before(head);head.append(back,title);
 }
 head.dataset.workspaceHeading='';
 if(head.querySelector('[data-workspace-home-exit]'))return;
 const exit=doc.createElement('button');
 exit.type='button';exit.className='btn';exit.dataset.workspaceHomeExit='';
 exit.title=t('Ana ekrana dön');exit.setAttribute('aria-label',exit.title);
 exit.textContent='×';
 head.append(exit);
}

export function installWorkspaceHeadings(app,goHome){
 const doc=app.ownerDocument,win=doc.defaultView;
 const sources=new WeakMap();
 const track=event=>{
  const target=event.target===doc?doc.scrollingElement:event.target;
  if(!target?.closest)return;
  const dialog=target.closest('dialog');
  if(dialog&&!dialog.hasAttribute('data-workspace-page'))return;
  const surface=dialog||app;
  const bar=surface.querySelector(dialog?':scope > [data-workspace-heading]':'.main > .workspace-content-actions > [data-workspace-heading]');
  if(!bar||bar.contains(target))return;
  const owner=target===doc.scrollingElement||target===app||target===dialog||
   target.matches('.main,.dialog-body,.transfer-dialog-body,.listing-detail-body,.product-channel-content,.publication-batch-body');
  if(!owner&&!target.closest('.main,dialog[data-workspace-page]'))return;
  let scrollers=sources.get(bar);
  if(!scrollers){scrollers=new Set();sources.set(bar,scrollers);}
  if(compactHeading(target.scrollTop,scrollers.has(target)))scrollers.add(target);
  else scrollers.delete(target);
  for(const source of scrollers)if(!source.isConnected||source.scrollTop<=3)scrollers.delete(source);
  bar.toggleAttribute('data-compact',scrollers.size>0);
 };
 const click=event=>{
  const button=event.target.closest?.('[data-workspace-home-exit]');
  if(!button||button.disabled||button.closest('[inert]'))return;
  event.preventDefault();event.stopImmediatePropagation();
  void goHome(button);
 };
 // A modal may autofocus its first button even when opened by touch.
 const root=doc.documentElement;
 doc.addEventListener('pointerdown',()=>root.setAttribute('data-heading-pointer',''),{capture:true,passive:true});
 doc.addEventListener('keydown',event=>{
  if(!['Shift','Control','Alt','Meta'].includes(event.key))root.removeAttribute('data-heading-pointer');
 },true);
 doc.addEventListener('scroll',track,{passive:true,capture:true});
 doc.addEventListener('click',click,true);
 // Replacing a view while scrolled need not dispatch a new scroll event.
 win.addEventListener('pageshow',()=>track({target:app.scrollTop?app:doc}));
}

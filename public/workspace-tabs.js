import {createTabHistory} from './workspace-tab-history.js';
import {createTabDialogs} from './workspace-tab-dialogs.js';
import {confirmPageEdits,confirmReply,watchPageEdits} from './workspace-page-edits.js';
import {canLeaveDialogDrafts} from './dialog-drafts.js';
import {clearMenuSnapshot} from './workspace-page-cache.js';
import {visibleClosing} from './month-closing-refresh.js';
import {workspaceToken} from './workspace-context.js';
import {t} from './i18n.js';

const home='home';
const scopeOf=state=>JSON.stringify([workspaceToken(state),state.user?.role,state.data?.workspaceAccess,state.data?.modules,state.data?.shopifyAvailable]);
const pageKey=(view,position)=>position?.section?[view,position.section,position.stockCategory||position.category||''].join(':'):view;
// Park only controls owned by this page. A sibling must not revive a closed page's filters.
const localKeys=new Map([
 ['overview',['overviewSections']],['shopify',['shopifySection','healthPage','healthSearch']],
 ['analytics',['reportFilters']],['payments',['filter','paymentDay']],['connections',['healthPage','healthSearch']]
]);
const capture=state=>Object.fromEntries(['view',...(localKeys.get(state.view)??[])].map(key=>[key,state[key]]));

// Closing a tab discards its navigation state only after the user accepts leaving.
export function resetClosedPage(state,view){
 clearMenuSnapshot(state,view);
 if(view==='orders')clearMenuSnapshot(state,'managementOrders');
 if(view==='shopify'){
  for(const section of ['archive','orders','managementOrders','returns','analytics','payments','connections']){
   clearMenuSnapshot(state,'shopify-'+section);
  }
  state.shopifySection=null;
 }
 if(view==='overview')state.overviewSections=null;
 if(view==='payments')Object.assign(state,{filter:'all',paymentDay:''});
 if(view==='analytics')state.reportFilters=null;
 if(view==='connections')Object.assign(state,{healthPage:0,healthSearch:''});
 if(view==='support')state.supportPage=0;
 if(view==='inbox')Object.assign(state,{inboxSearch:'',inboxPage:0,inboxProvider:'',inboxSort:'newest',inboxStatus:'waiting',
  inboxUnreadOnly:false,inboxFiltersOpen:false,inboxConversation:null,inboxOpening:null,inboxData:null,inboxRequestKey:null});
}

export function createWorkspaceTabs(app,state,{pageHistory,showHome,allowed,notify,refresh}){
 const history=createTabHistory(),pages=new Map(),titles=new Map(),surfaces=new Map();
 const bar=document.createElement('nav'),list=document.createElement('div');
 bar.className='workspace-tabbar';list.className='workspace-tablist';
 function button(attr,value,label,description=label){
  const el=document.createElement('button');
  el.type='button';el.setAttribute(attr,value);el.textContent=label;
  el.title=description;el.setAttribute('aria-label',description);return el;
 }
 bar.append(list);
 let scope='',base=home,busy=false;
 app.workspaceTabsBusy=checkForms=>surfaces.size>0||[...pages.values()].some(({main})=>main&&(
  main.querySelector('[data-shipments]')?.shipmentUpdateBlocked?.()||
  main.querySelector('form[data-inline-edit]')||checkForms(main.querySelectorAll('form'))));
 const dialogs=createTabDialogs({
  onOpen({key,title}){
   if(!scope)return;
   titles.set(key,title);
   if(!surfaces.has(key)){surfaces.set(key,{base});history.select(key);}
   paint();
  },
  onClose(key){
   const active=key===history.current();
   surfaces.delete(key);titles.delete(key);history.remove(key);
   if(active&&scope)activate(history.current());
   else paint();
  }
 });
 function alignDialog(){
  if(!bar.isConnected)return;
  const rect=bar.getBoundingClientRect();
  const mastHeight=masthead?.getBoundingClientRect().height||0;
  // Measure the tab stack only on resize or docking, never on scroll.
  for(const [key,size] of [['--workspace-tab-height',rect.height],['--workspace-mast-height',mastHeight]]){
   if(app.style.getPropertyValue(key)!==size+'px')app.style.setProperty(key,size+'px');
  }
  const dialog=dialogs.active()?.dialog;
  if(!dialog)return;
  const top=Math.max(0,rect.bottom)+'px';
  if(dialog.style.getPropertyValue('--workspace-page-top')!==top)dialog.style.setProperty('--workspace-page-top',top);
 }
 const sizes=new ResizeObserver(alignDialog);
 let masthead=null;
 function dock(){
  const header=app.querySelector('[data-home-hub] > .topbar');
  if(header&&header!==masthead){
   sizes.disconnect();masthead=header;
   sizes.observe(header);sizes.observe(bar);sizes.observe(list);
  }
  if(header&&header.nextElementSibling!==bar)header.after(bar);
 }
 function paint(){
  if(!scope)return;
  const active=history.current();
  dock();
  bar.setAttribute('aria-label',t('Açık sayfalar'));
  const focus=bar.contains(document.activeElement)?document.activeElement.dataset.tabSelect:null;
  const existing=new Map([...list.children].map(item=>[item.firstElementChild.dataset.tabSelect,item]));
  for(const key of history.keys()){
   const title=key===home?t('Ana sayfa'):titles.get(key)||key;
   let item=existing.get(key);
   existing.delete(key);
   if(!item||item.firstElementChild.textContent!==title){
    const next=document.createElement('span');
    const label=button('data-tab-select',key,title);
    // Keep the full name for assistive technology and the native tooltip.
    const caption=document.createElement('span');
    caption.textContent=title;
    label.replaceChildren(caption);
    const words=title.trim().split(/\s+/u).filter(word=>/[\p{L}\p{N}]/u.test(word));
    const [first='',second='']=Array.from(words[0]||title);
    label.dataset.initial=first;
    label.dataset.shortLabel=first+(words[1]?Array.from(words[1])[0]:second);
    next.append(label);
    if(key!==home)next.append(button('data-tab-close',key,'×',title+' · '+t('Kapat')));
    if(item)item.replaceWith(next);else list.append(next);
    item=next;
   }
   item.className='workspace-tab';item.toggleAttribute('data-active',key===active);
   if(key===active)item.firstElementChild.setAttribute('aria-current','page');
   else item.firstElementChild.removeAttribute('aria-current');
  }
  for(const item of existing.values())item.remove();
  list.style.setProperty('--tab-count',String(Math.max(1,list.childElementCount)));
  alignDialog();
  const current=list.querySelector('[aria-current]');
  if(focus)current?.focus({preventScroll:true});
 }
 function reset(){
  app.dispatchEvent(new Event('omnigo-workspace-reset'));
  sizes.disconnect();masthead=null;
  scope='';base=home;bar.remove();app.removeAttribute('data-workspace-tabs');
  dialogs.reset();
  for(const page of pages.values())page.host?.remove();
  pages.clear();surfaces.clear();titles.clear();history.reset();
 }
 function mount(){
  const next=scopeOf(state);
  if(scope&&scope!==next)reset();
  scope=next;
  app.setAttribute('data-workspace-tabs','');
  if(pageHistory.fullPage()){
   if(base===home||pages.get(base)?.view!==state.view){
    base=state.view;history.select(base);
   }
   pages.set(base,{view:state.view});
   const title=app.querySelector('.main .workspace-page-title')?.textContent.trim();
   if(title)titles.set(base,title);
  }else base=home;
  paint();
 }
 function parkDialog(){
  const current=dialogs.active();
  if(!current)return true;
  dock();
  const saved=dialogs.park();
  if(!saved){paint();return false;}
  surfaces.get(current.key).saved=saved;
  return true;
 }
 // Keep controls, file inputs and their handlers alive without duplicate IDs in the document.
 function parkMain(){
  if(!base||base===home)return;
  const main=app.querySelector('.workspace > .main');
  if(!main)return;
  const host=document.createElement('div'),root=host.attachShadow({mode:'closed'});
  host.hidden=true;host.inert=true;
  const parked={main,host,view:state.view,local:capture(state),scroll:app.scrollTop,y:window.scrollY,
   inner:main.scrollTop,focus:main.contains(document.activeElement)?document.activeElement:null,
   polished:main.parentElement.classList.contains('workspace-polished')};
  parked.offsets=[...(offsets.get(main)||[])].filter(el=>main.contains(el))
   .map(el=>[el,el.scrollLeft,el.scrollTop]);
  pages.set(base,parked);
  document.body.append(host);
  const slot=document.createElement('main');slot.className='main';
  main.replaceWith(slot);root.append(main);
 }
 function restore(key){
  if(base===key)return;
  const saved=pages.get(key);
  if(key!==home&&(!saved?.main||!allowed(saved.view)))return;
  parkMain();base=key;
  if(key===home){showHome();return;}
  Object.assign(state,saved.local);pageHistory.setFullPage(true);
  const main=saved.main;
  app.querySelector('.workspace > .main').replaceWith(main);
  main.parentElement.classList.toggle('workspace-polished',saved.polished);
  saved.host.remove();pages.set(key,{view:state.view});
  watchPageEdits(app,true,state);
  main.scrollTop=saved.inner;app.scrollTop=saved.scroll;window.scrollTo({top:saved.y,behavior:'instant'});
  for(const [el,x,y] of saved.offsets){el.scrollLeft=x;el.scrollTop=y;}
  saved.focus?.focus({preventScroll:true});
  if(visibleClosing(main)||main.querySelector('[aria-busy=true],.loading,.content-state--loading'))refresh(main);
 }
 function activate(key){
  const modal=surfaces.get(key);
  restore(modal?.base??key);
  if(modal&&!dialogs.resume(modal.saved)){
   history.remove(key);surfaces.delete(key);titles.delete(key);history.select(base);
  }
  paint();
 }
 function select(key,returning=false){
  if(!scope||scope!==scopeOf(state)||!history.keys().includes(key))return false;
  const page=pages.get(surfaces.get(key)?.base??key);
  if(page&&!allowed(page.view))return false;
  if(key===history.current())return true;
  if(!parkDialog())return false;
  if(returning)history.back();else history.select(key);
  activate(key);return true;
 }
 // Resolve only identified launcher destinations, never translated titles or record editors.
 app.addEventListener('click',event=>{
  const item=event.target.closest?.('button');
  if(!item||item.disabled||!scope||scope!==scopeOf(state))return;
  const market=item.dataset.homeMarket;
  const selector=item.hasAttribute('data-competitor-analysis')?'.competitor-analysis':
   item.hasAttribute('data-profit-estimate')?'.profit-estimate-dialog':
   item.hasAttribute('data-parasut-invoices')?'.parasut-invoices-dialog':
   item.hasAttribute('data-open-settings')?'.settings-dialog':
   item.hasAttribute('data-open-gmail')?'[data-gmail]':'';
  if(!market&&!selector)return;
  for(const [key,entry] of surfaces){
   const dialog=entry.saved?.page.dialog;
   if(!dialog?.open)continue;
   if(market?dialog.dataset.marketChannel!==market:!dialog.matches(selector)&&!dialog.querySelector(selector))continue;
   if(select(key)){event.preventDefault();event.stopImmediatePropagation();}
   break;
  }
 },true);
 function begin(view,position){
  const key=pageKey(view,position);
  if(history.keys().includes(key)){select(key);return false;}
  if(!parkDialog())return false;
  parkMain();base=key;pages.set(key,{view});history.select(key);return true;
 }
 async function safeToClose(){
  if(!await confirmPageEdits(app))return false;
  if(state.view==='inbox'&&!await confirmReply(state))return false;
  if(!await canLeaveDialogDrafts({home:true}))return false;
  return await app.querySelector('[data-shipments]')?.shipmentCanLeave?.()!==false;
 }
 async function close(key){
  if(key===home||!select(key))return;
  if(dialogs.active()){await dialogs.close();return;}
  if(!await safeToClose()||key!==history.current()||scope!==scopeOf(state))return;
  resetClosedPage(state,pages.get(key).view);
  for(const entry of surfaces.values())if(entry.base===key)entry.base=home;
  pages.delete(key);titles.delete(key);history.remove(key);
  base=null;
  activate(history.current());
 }
 async function canExit(){
  if(!scope)return true;
  const original=history.current();
  // Clean report tabs need no navigation when leaving the store.
  const needsReview=key=>surfaces.has(key)||pages.get(key)?.main?.querySelector(
   'form[data-inline-edit],form.form-grid,form [data-save],[data-shipments],[data-marketplace-questions]');
  const review=history.keys().filter(k=>k!==original&&needsReview(k));
  if(dialogs.active()&&base!==home)review.unshift(base);
  for(const key of [original,...new Set(review)]){
   if(!select(key))return false;
   if(dialogs.active()){
    if(!await canLeaveDialogDrafts({home:true,withinDialog:true}))return false;
   }else if(!await safeToClose())return false;
  }
  return select(original);
 }
 function previous(){return select(history.previous(),true);}
 // A linked report has its own tab. Park the caller before showing the sibling
 // so the standard dialog host won't attach it as an editor's child layer.
 app.openWorkspaceReport=(report,launch)=>{
  if(!scope||busy||scope!==scopeOf(state)||!report)return false;
  if(dialogs.active()?.dialog.dataset.workspaceReport===report)return true;
  for(const [key,entry] of surfaces){
   if(entry.saved?.page.dialog.dataset.workspaceReport===report)return select(key);
  }
  const caller=history.current();
  if(!parkDialog())return false;
  try{
   const dialog=launch(previous);
   if(!dialog||dialogs.active()?.dialog!==dialog)throw Error(t('Sayfa açılamadı.'));
   dialog.dataset.workspaceReport=report;
   return true;
  }catch(error){
   if(!dialogs.active())activate(caller);
   throw error;
  }
 };
 const offsets=new WeakMap();
 app.addEventListener('scroll',event=>{
  const el=event.target,main=el.closest?.('.main');
  if(!main||el===main)return;
  if(!offsets.has(main))offsets.set(main,new Set());
  const nodes=offsets.get(main);
  if(el.scrollLeft||el.scrollTop)nodes.add(el);else nodes.delete(el);
 },{capture:true,passive:true});
 bar.addEventListener('click',async event=>{
  const el=event.target.closest('button');if(!el||el.disabled||busy)return;
  event.preventDefault();event.stopPropagation();busy=true;
  try{
   if(el.dataset.tabClose)await close(el.dataset.tabClose);
   else select(el.dataset.tabSelect||home);
  }catch(error){notify(error.message);}finally{busy=false;}
 });
 return {mount,begin,reset,previous,canExit,home:()=>select(home),active:()=>Boolean(scope)};
}

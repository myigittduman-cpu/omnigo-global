import {pageSnapshot,pageRevision} from './workspace-page-cache.js';
import {workspaceToken,sameWorkspace} from './workspace-context.js';
import {monthDateRange} from './filter-date-range.js';
import {now} from './ui.js';
import {customerCan} from './customer-access.js';
import {defaultInventorySort} from './inventory-sorting.js';
import {defaultInventoryFilter} from './inventory-list-defaults.js';
export function navigationRead(state,view,today=now()){
 const company=Number(state.company);if(!company)return null;
 const prefix=state.user?.role==='admin'?'/admin':'';
 if(view==='orders'&&prefix){
  const model={query:'',provider:'all',province:'all',page:0,pageSize:15};
  return {cache:'managementOrders',model,path:'/admin/orders?'+new URLSearchParams({company,view:'management',...model})};
 }
 if(view==='orders'){
  const model={provider:'all',query:'',...monthDateRange(today),history:false,page:0,pageSize:15};
  return {model,path:prefix+'/orders?'+new URLSearchParams({company,...model,history:0})};
 }
 if(view==='inventory'||view==='stockCards'){
  const model={query:'',filter:defaultInventoryFilter,provider:'',category:'',sort:defaultInventorySort,page:0,pageSize:10};
  return {model,path:'/inventory?'+new URLSearchParams({query:model.query,page:model.page,pageSize:model.pageSize,filter:model.filter,provider:model.provider,category:model.category,sort:model.sort,company})};
 }
 if(view==='returns'){
  const cancelled=customerCan(state,'returns','viewCancelledRecords'),returned=customerCan(state,'returns','viewReturnedRecords');
  if(!cancelled&&!returned)return null;
  const model={provider:'all',type:cancelled&&returned?'all':cancelled?'cancellation':'return',status:'all',search:'',page:0,pageSize:20};
  return {model,path:prefix+'/returns?'+new URLSearchParams({company,page:model.page,pageSize:model.pageSize,...model})};
 }
 if(view==='cityProducts'){
  const model={city:'all',sort:'newest',page:0,pageSize:10};
  return {model,path:'/city-products?'+new URLSearchParams({company,page:model.page,pageSize:model.pageSize,sort:model.sort,group:'order',city:model.city})};
 }
 if(view==='fileCenter'&&prefix&&!state.demo){
  const setup=state.data?.workspaceAccess?.setupOptions;
  const fileCenterTab=!setup||setup.live.includes('fileCenter')?'products':'archive';
  const filters={query:'',brand:'',sort:'stable'},model={fileCenterTab,page:0,...filters,filter:'stocked'};
  const params=fileCenterTab==='products'?{...filters,availability:model.filter}:{};
  return {model,path:'/file-center/'+fileCenterTab+'?'+new URLSearchParams({company,page:0,...params})};
 }
 return null;
}
// A click may arrive before the hover or keyboard preview has finished.
const previews=new WeakMap();
const previewKey=(state,view)=>JSON.stringify([workspaceToken(state),state.user?.role,state.data?.workspaceAccess?.version,state.month,state.dateRange,view,pageRevision()]);
export function takeNavigationRead(state,view,path){
 const preview=previews.get(state);
 if(!preview||preview.path!==path||preview.key!==previewKey(state,view))return null;
 previews.delete(state);
 return preview.read;
}

/** One bounded, read-only request on navigation intent. No queue writes or API keys. */
export function createNavigationPrefetch({state,request,canOpen}){
 let running=false;const warmed=new Map();
 return async view=>{
  const connection=globalThis.navigator?.connection;
  if(running||view===state.view||!state.data||!canOpen(view)||globalThis.navigator?.onLine===false||connection?.saveData||['slow-2g','2g'].includes(connection?.effectiveType))return false;
  const plan=navigationRead(state,view);if(!plan)return false;
  const token=workspaceToken(state),access=state.data.workspaceAccess?.version;
  const key=previewKey(state,view);
  if(Date.now()-(warmed.get(key)||0)<25000)return false;
  const snapshot=pageSnapshot(state,plan.cache??view,['data',...Object.keys(plan.model)]);
  if(snapshot.available())return false;
  running=true;
  let preview;
  try{
   preview={key,path:plan.path,read:request(plan.path)};
   previews.set(state,preview);
   const data=await preview.read;
   if(!sameWorkspace(state,token)||key!==previewKey(state,view)||state.view===view||!canOpen(view)||state.data?.workspaceAccess?.version!==access||snapshot.available())return false;
   snapshot.save({...plan.model,data});warmed.set(key,Date.now());
   while(warmed.size>12)warmed.delete(warmed.keys().next().value);
   return true;
  }catch{return false;}finally{
   if(previews.get(state)===preview)previews.delete(state);
   running=false;
  }
 };
}
export function bindNavigationPrefetch(doc,options){
 const warm=createNavigationPrefetch(options);let timer;
 const cancel=()=>{if(timer!==undefined){clearTimeout(timer);timer=undefined;}};
 const button=target=>target?.closest?.('button[data-nav]:enabled:not([aria-disabled="true"])');
 doc.addEventListener('pointerover',event=>{
  const target=button(event.target);
  // Moving from the card icon to its caption is still the same navigation intent.
  if(!target||target===button(event.relatedTarget))return;
  cancel();
  timer=setTimeout(()=>{
   timer=undefined;
   if(target.isConnected&&button(target)===target)void warm(target.dataset.nav);
  },60);
 },{passive:true});
 doc.addEventListener('focusin',event=>{
  cancel();
  const view=button(event.target)?.dataset.nav;
  if(view)void warm(view);
 });
 doc.addEventListener('pointerout',event=>{
  if(timer!==undefined&&button(event.target)!==button(event.relatedTarget))cancel();
 },{passive:true});
 doc.addEventListener('pointerdown',event=>{
  cancel();
  const view=button(event.target)?.dataset.nav;
  if(view&&event.isPrimary&&event.button===0)void warm(view);
 },{passive:true});
}

import {workspaceToken,sameWorkspace} from './workspace-context.js';
const pages=new Map(),updatePositions=new Map();const lifetime=90000,limit=24;
const productWrites=new Map();
const transferWrites=new Map();
let localWrite=0;
export function transferReadGuard(path){
 const company=Number(new URLSearchParams(path.split('?')[1]||'').get('company'));
 if(!Number.isSafeInteger(company)||company<1)return null;
 const version=transferWrites.get(company),write=localWrite;
 return ()=>write===localWrite&&version===transferWrites.get(company);
}

// Retain navigation and filters, never rows from a previous transfer.
export function invalidateTransferPages(company){
 if(!Number.isSafeInteger(company)||company<1)return;
 transferWrites.set(company,++revision);
 for(const [key,item] of pages){
  const [token,,,,,view]=JSON.parse(key);
  if(Number(token.company)!==company||stockViews.has(view))continue;
  for(const field of ['data','report','counts','pendingTotal','inboxData','inboxRequestKey','revision'])delete item.value[field];
 }
}
let revision=0;
export const pageRevision=()=>revision;
const stockViews=new Set(['inventory','stockCards','fileCenter','marketplaceStocks','financeProfitability']);
// A pre-write read must never repopulate a cleared snapshot, even when a hover preview was already claimed.
function stockReadGuard(company){
 const key=Number(company),version=productWrites.get(key);
 return ()=>version===productWrites.get(key);
}
export function watchStockChanges(company,refresh){
 let timer;
 const changed=event=>{
  if(event.detail?.company!==Number(company))return;
  clearTimeout(timer);
  timer=setTimeout(refresh,80);
 };
 window.addEventListener('omnigo-inventory-changed',changed);
 return ()=>{clearTimeout(timer);window.removeEventListener('omnigo-inventory-changed',changed);};
}
// Defer a pending signal without polling the API while the user is editing.
export function watchStockTable(root,company,{pending,ready,refresh,dispose}){
 let timer;
 function update(){
  clearTimeout(timer);
  if(!root.isConnected){stop();return;}
  if(!pending())return;
  if(!ready()){timer=setTimeout(update,450);return;}
  void refresh();
 }
 const unsubscribe=watchStockChanges(company,update);
 const removal=new MutationObserver(()=>{if(!root.isConnected)stop();});
 removal.observe(root.ownerDocument.body,{childList:true,subtree:true});
 function stop(){
  removal.disconnect();clearTimeout(timer);unsubscribe();dispose?.();
 }
 return stop;
}
// Keep navigation state, but never revive stale stock or pricing from a previous read.
export function invalidateStockPages(company){
 if(!Number.isSafeInteger(company)||company<1)return;
 for(const [key,item] of pages){
  const [token,,,,,view]=JSON.parse(key);
  if(Number(token.company)!==company||!stockViews.has(view))continue;
  if(view==='fileCenter'&&item.value.fileCenterTab==='archive')continue;
  delete item.value.data;
  delete item.value.report;
 }
 notifyStockChange(company,++revision);
}
function notifyStockChange(company,version){
 productWrites.set(company,version);
 if(typeof window!=='undefined'&&typeof window.dispatchEvent==='function')window.dispatchEvent(new CustomEvent('omnigo-inventory-changed',{detail:{company}}));
}
const positionFields=new Set(['query','filter','provider','category','stockCategory','stockCategoryLabel','section','sort','page','pageSize','city','cities','queue','from','to','status','search','month','filters','brand','fileCenterTab']);

// Keep only navigation metadata. Never restore old records or drafts after a write.
export function createPageHistory(state){
 const stack=[];
 let focused=null;
 // Opening the landing page from its own menu is a distinct step in the back stack.
 const fullPage=()=>Boolean(focused&&focused.role===state.user?.role&&sameWorkspace(state,focused.token));
 const previous=allowed=>{
  while(stack.length){
   const entry=stack.at(-1);
   if(entry.role===state.user?.role&&sameWorkspace(state,entry.token)&&(entry.view!==state.view||entry.fullPage!==fullPage())&&allowed(entry.view))return entry;
   stack.pop();
  }
 };
 return {
  fullPage,
  reset(){stack.length=0;focused=null;},
  setFullPage(active){focused=active?{token:workspaceToken(state),role:state.user?.role}:null;},
  capture(app,page){
   const view=state.view;
   return {view,fullPage:fullPage(),token:workspaceToken(state),role:state.user?.role,position:capturePagePosition(state),app,page,
    overview:view==='overview'&&state.overviewSections?{...state.overviewSections}:null,
    shopify:view==='shopify'?state.shopifySection?.section:null};
  },
  previous,
  commit(from,returning){
   if(from.role!==state.user?.role||!sameWorkspace(state,from.token)||(state.view===from.view&&from.fullPage===fullPage()))return;
   if(returning){if(stack.at(-1)===returning)stack.pop();return;}
   stack.push(from);
   if(stack.length>48)stack.shift();
  }
 };
}
const positionKey=(state,view)=>JSON.stringify([Number(state.user?.id),state.user?.role,Number(state.company),view==='deliveries'?'delivery':view]);
const cleanPosition=value=>Object.fromEntries(Object.entries(value||{}).filter(([field,item])=>positionFields.has(field)&&JSON.stringify(item)?.length<8000));
/** Memory only. No drafts, selections, credentials or cross-customer snapshots. */
export function pageSnapshot(state,view,fields){
 const token=workspaceToken(state),key=JSON.stringify([token,state.user?.role,state.data?.workspaceAccess?.version,state.month,state.dateRange||null,view]);
 const guard=()=>stockViews.has(view)?stockReadGuard(token.company):()=>true;
 let fresh=guard();
 return {
  stale:()=>!fresh(),
  async readCurrent(read,active){
   let first=true;
   while(active()){
    const valid=guard();
    try{
     const result=await read(first);
     if(valid()){fresh=valid;return result;}
    }catch(error){
     if(valid()||error.name==='AbortError'||[401,403].includes(error.status))throw error;
    }
    first=false;
   }
  },
  available(){const item=pages.get(key);return updatePositions.has(positionKey(state,view))||Boolean(item&&Date.now()-item.at<=lifetime);},
  restore(model){const pendingKey=positionKey(state,view),pending=updatePositions.get(pendingKey);if(pending){updatePositions.delete(pendingKey);Object.assign(model,structuredClone(pending));return true;}const item=pages.get(key);if(!item||Date.now()-item.at>lifetime){pages.delete(key);return false;}Object.assign(model,structuredClone(item.value));return true;},
  save(model){if(!fresh())return;const value={};for(const field of fields)if(Object.hasOwn(model,field))value[field]=model[field];pages.delete(key);pages.set(key,{at:Date.now(),value:structuredClone(value)});while(pages.size>limit)pages.delete(pages.keys().next().value);if(typeof window!=='undefined')window.dispatchEvent(new CustomEvent('omnigo-page-data-ready',{detail:{user:state.user?.id,company:Number(state.company),view}}));}
 };
}
export function clearPageSnapshots(path='',data){
 localWrite++;
 revision++;
 pages.clear();updatePositions.clear();
 if(!/^\/(?:inventory|file-center\/products|management\/marketplaces(?:-bulk)?|integrations)(?:[/?]|$)/.test(path))return;
 const params=new URLSearchParams(path.split('?')[1]||'');
 const company=Number(params.get('company')??data?.company??data?.companyId);
 if(!Number.isSafeInteger(company)||company<1)return;
 notifyStockChange(company,revision);
}
export function clearMenuSnapshot(state,view){
 revision++;
 const scope=positionKey(state,view);
 for(const key of pages.keys()){
  const [token,role,,,,cachedView]=JSON.parse(key);
  if(positionKey({user:{id:token.user,role},company:token.company},cachedView)===scope)pages.delete(key);
 }
 updatePositions.delete(scope);
}
export function capturePagePosition(state){
 for(const [key,item] of [...pages].reverse()){const [token,role,,,,view]=JSON.parse(key);if(positionKey({user:{id:token.user,role},company:token.company},view)===positionKey(state,state.view))return cleanPosition(item.value);}
 return null;
}
export function stagePagePosition(state,position){if(position&&typeof position==='object'&&!Array.isArray(position))updatePositions.set(positionKey(state,state.view),cleanPosition(position));}
export function hasPageSnapshot(state){return [...pages.keys()].some(key=>{const [token,role,,,,view]=JSON.parse(key);return positionKey({user:{id:token.user,role},company:token.company},view)===positionKey(state,state.view);});}

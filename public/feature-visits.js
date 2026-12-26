import {api} from './api.js';
import {customerCan} from './customer-access.js';
import {usesStoreOverview,usesVizyonaInventory} from './customer-workspace-standard.js';
import {inventoryCapabilities} from './inventory-capabilities.js';
import {shipmentLayoutFor} from './shipment-layout.js';
import {canPrintShipmentLabel} from './shipment-permissions.js';
import {t} from './i18n.js';

const admin=s=>s.user.role==='admin';
const home=id=>'.home-card[data-home-item="'+id+'"]';
const stock=s=>admin(s)||(usesStoreOverview(s)&&!usesVizyonaInventory(s)&&inventoryCapabilities(s).viewMarketplaceStocks);

// Each distinct destination has a stable id. Only rendered, permitted controls receive a marker.
// New modules can also declare data-new-entry and data-new-ready with the same stable id.
export const features=[
 ['set-analysis',home('stockCards')+','+home('inventory')+',[data-marketplace-status],[data-set-analysis]>summary','[data-set-analysis][open] [data-search]',stock],
 ['market-cases',home('support')+','+home('returns')+',[data-support="market"],[data-return-case]','.support-detail-dialog [data-results] [data-prev],.support-detail-dialog [data-back-list]',s=>admin(s)||customerCan(s,'support')],
 ['smart-price',home('competitorAnalysis')+',[data-smart-prices]','.smart-price-dialog [data-smart-action="refresh"]',admin],
 ['order-expense',home('financeProfitability')+',[data-expense]','dialog.finance-entry[open] input[name=document]',admin],
 ['deduction-list','[data-deduction-list]>summary','[data-deduction-list][open]>p'],
 ['invoice-match','[data-link-invoice]','dialog.finance-entry[open] input[name=order]',admin],
 ['shipping-label',home('shipments')+',[data-cargo-label]','dialog[open] [data-label-print]',s=>shipmentLayoutFor(s.user.preferences?.preferences,s.company)==='invoice'&&canPrintShipmentLabel(s)],
 ['order-status',home('orders'),'[data-order-filters] select[name=status]:has(option:not([value=all]))'],
 ['question-deadline',home('inbox'),'.inbox-reply-deadline omnigo-deadline[data-end],.inbox-question-table thead,.inbox-empty'],
 ['payment-calendar',home('payments'),'.payment-calendar-panel [data-payment-day]'],
 ['price-volume','[data-volume-analysis]>summary','[data-volume-analysis][open] [data-volume-ready]']
];

let active;
export function mountFeatureVisits(state,request=api){
 if(typeof document==='undefined'||typeof IntersectionObserver==='undefined')return;
 const key=()=>state.user?.id&&state.company&&!state.demo&&!state.data?.publicDemo&&!state.user.websiteOnly
  ?[state.user.role,state.user.id,state.company].join(':'):'';
 const owner=key();
 if(active?.owner===owner){active.refresh();return;}
 active?.stop();
 active=null;
 if(!owner)return;
 const company=Number(state.company),seen=new Set(),pending=new Set(),watching=new Map();
 const controller=new AbortController(),signal=controller.signal;
 const valid=()=>!signal.aborted&&owner===key();
 let frame=0,loaded=false;
 const visible=node=>node.isConnected&&!document.hidden&&!node.closest('[hidden],[inert],[aria-hidden=true],dialog:not([open])')&&
   node.getClientRects().length>0&&getComputedStyle(node).visibility==='visible';
 const targets=new Map();
 function refresh(){
  if(!valid()||frame||!loaded||document.hidden)return;
  frame=requestAnimationFrame(scan);
 }
 async function mark(id){
  if(!valid()||seen.has(id)||pending.has(id))return;
  pending.add(id);
  try{
   const result=await request('/feature-visits','POST',{company,feature:id},{confirmed:true,signal});
   if(!valid()||!result.seen?.includes(id))return;
   for(const item of result.seen)seen.add(item);
   refresh();
  }catch{/* Keep the marker for the next visit if saving fails. */}
  finally{pending.delete(id);}
 }
 function cancel(node){clearTimeout(watching.get(node));watching.delete(node);}
 const observer=new IntersectionObserver(entries=>{
  for(const {target,isIntersecting,intersectionRatio} of entries){
   cancel(target);
   if(!isIntersecting||intersectionRatio<.25)continue;
   watching.set(target,setTimeout(()=>{
    if(valid()&&visible(target)&&targets.has(target))void mark(targets.get(target));
    watching.delete(target);
   },550));
  }
 },{threshold:[0,.25]});
 function scan(){
  frame=0;
  if(!valid())return;
  const entries=new Set(),current=new Map();
  const add=(node,id,ready)=>{
   if(seen.has(id)||!node||!id||id.length>48||!/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/.test(id)||(!ready&&node.matches(':disabled,[aria-disabled=true]')))return;
   if(ready)current.set(node,id);else entries.add(node);
  };
  for(const [id,path,ready,allowed] of features){
   if(seen.has(id)||(allowed&&!allowed(state)))continue;
   for(const selector of path.split(','))add(document.querySelector(selector+':not(:disabled)'),id,false);
   for(const node of document.querySelectorAll(ready))add(node,id,true);
  }
  for(const node of document.querySelectorAll('[data-new-entry]')){
   for(const id of node.dataset.newEntry.split(/\s+/))add(node,id,false);
  }
  for(const node of document.querySelectorAll('[data-new-ready]'))add(node,node.dataset.newReady,true);
  for(const badge of document.querySelectorAll('[data-feature-badge]')){
   if(!entries.delete(badge.parentElement))badge.remove();
  }
  for(const node of entries){
   const badge=document.createElement('span');
   badge.dataset.featureBadge='';
   badge.textContent=t('Yeni');
   node.append(badge);
  }
  for(const node of targets.keys()){
   if(current.get(node)===targets.get(node))continue;
   observer.unobserve(node);cancel(node);targets.delete(node);
  }
  for(const [node,id] of current){
   if(targets.has(node))continue;
   targets.set(node,id);observer.observe(node);
  }
 }
 const changes=new MutationObserver(records=>{
  if(!valid()){if(active?.owner===owner)active.stop();return;}
  if(frame||document.hidden)return;
  if(records.some(r=>r.type==='attributes'||[...r.addedNodes,...r.removedNodes].some(n=>n.nodeType===1&&!n.hasAttribute('data-feature-badge'))))refresh();
 });
 function stop(){
  controller.abort();observer.disconnect();changes.disconnect();cancelAnimationFrame(frame);
  for(const node of watching.keys())cancel(node);
  document.querySelectorAll('[data-feature-badge]').forEach(b=>b.remove());
  if(active?.owner===owner)active=null;
 }
 active={owner,stop,refresh};
 document.addEventListener('visibilitychange',()=>{
  for(const node of targets.keys()){cancel(node);observer.unobserve(node);observer.observe(node);}
  refresh();
 },{signal});
 changes.observe(document.body,{childList:true,subtree:true,attributes:true,attributeFilter:['open','hidden','disabled','inert','data-new-ready','data-new-entry','data-volume-ready']});
 void request('/feature-visits?company='+company,'GET',undefined,{signal}).then(result=>{
  if(!valid())return;
  if(!Array.isArray(result?.seen)){stop();return;}
  for(const id of result.seen)seen.add(id);
  loaded=true;refresh();
 }).catch(()=>{if(valid())stop();});
}

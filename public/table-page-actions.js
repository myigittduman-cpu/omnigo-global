import {documentOutputActions} from './document-output-actions.js';
import {t} from './i18n.js';
import {customerCan} from './customer-access.js';
import {sameWorkspace,workspaceToken} from './workspace-context.js';
import {workspaceExportCompany} from './workspace-export-company.js';
import {overviewExportCards,overviewExportTable,topLevelPageTables} from './table-page-export-data.js';
import {toast} from './ui.js';

const mounted=new WeakMap();
const existing={
 analytics:{selector:'[data-export="xlsx"]',permission:'export',complete:true},
 shipments:{selector:'[data-shipment-export="xlsx"]',permission:'export',complete:true},
 deliveries:{selector:'[data-excel]',permission:'export',complete:true},
 cityProducts:{selector:'[data-products-output="excel"]',permission:'export',complete:true},
 financeProfitability:{complete:true},
 payments:{complete:true},
 inbox:{selector:'[data-inbox="download"]',missing:['pdf','print','share']}
};

function allowed(state,view){
 if(!customerCan(state,view)||state.data?.workspaceAccess?.grants?.[view]?.export===false)return false;
 // Active payment documents already use the payment view grant.
 if(state.user?.role==='admin'||view==='payments')return true;
 return customerCan(state,view,'export');
}

const actionNames=['excel','pdf','print','share'];
function markup(names){
 return documentOutputActions(Object.fromEntries(names.map(name=>[name,{attr:'data-table-page-output',value:name}])));
}

function legacyButton(main,view){
 const selector=existing[view]?.selector;
 const button=selector&&main.querySelector(selector);
 return (button?.closest('.document-output-actions')||button)?.getClientRects().length?button:null;
}

export function bindTablePageActions(app,state){
 mounted.get(app)?.();
 const main=app.querySelector('main.main');
 if(!main)return;
 const view=state.view,token=workspaceToken(state),rule=existing[view];
 // Shopify replaces only the active section. Keep its output controls below the persistent tabs.
 const shopifyOutput=view==='shopify'?main.querySelector('[data-shopify-output]'):null;
 if(view==='shopify'&&!shopifyOutput)return;
 const fileCenter=shopifyOutput?null:main.querySelector('[data-file-center]');
 const fileOutput=fileCenter?.querySelector('.file-center-outputs');
 const fileBusy=()=>Boolean((shopifyOutput?main:fileCenter)?.querySelector('[data-file-center-result][aria-busy=true]'));
 const current=()=>main.isConnected&&state.view===view&&sameWorkspace(state,token)&&allowed(state,view);
 if(!current()||rule?.complete)return;
 let scheduled=0,busy=false,toolbar=null,original=null,usingExisting=null;
 const add=names=>{
  const template=main.ownerDocument.createElement('template');template.innerHTML=markup(names);
  return template.content.firstElementChild;
 };
 function clear(){
  if(original&&toolbar?.contains(original))toolbar.before(original);
  toolbar?.remove();toolbar=null;original=null;
  usingExisting?.querySelectorAll('[data-table-page-output]').forEach(button=>button.remove());usingExisting=null;
 }
 function sync(){
  scheduled=0;
  if(!current()||view==='overview'&&main.querySelector('[data-admin-closing]')?.getClientRects().length){clear();return;}
  const hasTables=topLevelPageTables(main).length>0||view==='overview'&&overviewExportCards(main).length>0;
  if(fileOutput){
   if(!toolbar){
    toolbar=add(actionNames);
    toolbar.classList.add('table-page-outputs');
    fileOutput.append(toolbar);
   }
   const inactive=fileCenter.dataset.fileCenterTab!=='archive';
   toolbar.toggleAttribute('data-file-output-inactive',inactive);
   const unavailable=!hasTables||fileBusy();
   toolbar.inert=inactive||unavailable;
   toolbar.toggleAttribute('data-output-unavailable',unavailable);
   return;
  }
  if(view==='stockCards'){
   const stockOutput=main.querySelector('[data-stock-cards-output]');
   if(!stockOutput)return;
   if(!toolbar){
    toolbar=add(actionNames);
    toolbar.classList.add('table-page-outputs');
   }
   if(toolbar.parentElement!==stockOutput)stockOutput.append(toolbar);
   const unavailable=!hasTables||main.querySelector('.inventory-table-wrap[aria-busy="true"]')!==null;
   toolbar.toggleAttribute('data-output-unavailable',unavailable);
   toolbar.inert=unavailable;
   return;
  }
  if(!hasTables||shopifyOutput&&fileBusy()){
   if(toolbar&&!original&&!shopifyOutput){toolbar.inert=true;toolbar.setAttribute('data-output-unavailable','');}
   else clear();
   return;
  }
  if(toolbar&&!original){toolbar.inert=false;toolbar.removeAttribute('data-output-unavailable');}
  const legacy=legacyButton(main,view);
  // Payment documents keep their period selection and permitted operations.
  if(view==='payments'&&!legacy){clear();return;}
  const group=legacy?.closest('.document-output-actions');
  if(group&&rule?.missing){
   if(usingExisting===group&&group.querySelector('[data-table-page-output]'))return;
   clear();
   usingExisting=group;
   const actions=add(rule.missing);
   const options=actions.querySelector('.document-download-options');
   if(options){group.querySelector('.document-download-options').append(...options.children);options.closest('.document-download').remove();}
   group.append(...actions.children);
   return;
  }
  const controls=shopifyOutput??(view==='shipmentInvoices'?main.querySelector('[data-tracking-search] .shipment-search-controls'):
   view==='returns'?main.querySelector('[data-return-output]'):
   view==='connections'?main.querySelector('[data-health-output]'):null);
  if(['shipmentInvoices','returns','connections'].includes(view)&&!controls){clear();return;}
  if(toolbar?.isConnected&&original===legacy&&(!controls||toolbar.parentElement===controls))return;
  clear();
  toolbar=add(legacy?rule.missing:actionNames);
  toolbar.classList.add('table-page-outputs');
  if(legacy){
   legacy.before(toolbar);(toolbar.querySelector('.document-download-options')||toolbar).prepend(legacy);original=legacy;
  }else if(controls)controls.append(toolbar);
  else if(main.querySelector('.workspace-date-range,.orders-filters'))main.querySelector('.workspace-date-range,.orders-filters').append(toolbar);
  else main.querySelector('.page-heading').after(toolbar);
 }
 function schedule(){
  if(view==='stockCards')sync();
  else if(!scheduled)scheduled=requestAnimationFrame(sync);
 }
 const observer=new MutationObserver(records=>{
  if(records.some(record=>record.type==='attributes'||[...record.addedNodes,...record.removedNodes].some(node=>
   node.nodeType===1&&(node.matches('table,thead,tbody,[data-stock-cards-output],[data-inbox="download"],.document-output-actions')||node.querySelector('table,[data-stock-cards-output],[data-inbox="download"],.document-output-actions')))))schedule();
 });
 observer.observe(main,{childList:true,subtree:true,attributes:true,
  attributeFilter:fileOutput?['hidden','aria-busy','data-file-center-tab']:view==='stockCards'||shopifyOutput?['hidden','aria-busy']:['hidden']});
 const handle=async event=>{
  const button=event.target.closest('[data-table-page-output]');
  if(!button||button.closest('[inert],[hidden]')||busy||!current()||fileBusy())return;
  const company=workspaceExportCompany(state,token.company);
  if(!company){toast(t('Rapor firması belirlenemedi. Sayfayı yenileyin.'));return;}
  const title=main.querySelector('h1')?.innerText.trim()||t('Tablo');
  const tables=topLevelPageTables(main);
  const summary=view==='overview'?overviewExportTable(overviewExportCards(main)):null;
  const dateRange=view==='overview'?state.dateRange:null;
  const action=button.dataset.tablePageOutput;
  busy=true;button.disabled=true;
  try{
   const {runTablePageOutput}=await import('./table-page-output.js');
   if(current())await runTablePageOutput(action,{company,title,view,tables,current,summary,dateRange});
  }catch(error){if(current())toast(error.message);}
  finally{busy=false;button.disabled=false;}
 };
 main.addEventListener('click',handle);
 const dispose=()=>{
  observer.disconnect();if(scheduled)cancelAnimationFrame(scheduled);
  main.removeEventListener('click',handle);clear();
  mounted.delete(app);
 };
 mounted.set(app,dispose);
 if(fileOutput||view==='stockCards')sync();else schedule();
}

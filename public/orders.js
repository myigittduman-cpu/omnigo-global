import {scopeOrderMarketplaces} from './order-operations.js';
import {takeNavigationRead} from './navigation-prefetch.js';
import {latestPageRead} from './latest-page-read.js';
import {paintContent} from './content-paint.js';
import {pageSnapshot} from './workspace-page-cache.js';
import {scrollTableStart} from './table-page-scroll.js';
import {bindLiveSearch} from './live-search.js';
import {readSearchFilters} from './search-input.js';
import {analysisPeriodRange} from './analysis-periods.js';
import {monthDateRange} from './filter-date-range.js';
import {customerCan} from './customer-access.js';
import {t as i18nT,text as i18nText,html as i18nHtml} from './i18n.js';
import {markPageUpdated} from './page-refresh.js';
import {openOrderDetail} from './order-detail.js';
import {api} from './api.js';
import {ordersView} from './orders-view.js';
import {bindManagementOrders} from './management-orders.js';
import {bindShipmentOperations} from './shipment-operations.js';
import {shipmentProductMode} from './shipment-product-policy.js';
import {workspaceToken,sameWorkspace} from './workspace-context.js';
import {now} from './ui.js';
import {bindWebsiteOrderLinks,bindWebOrderSource} from './website-order-links.js';
export function bindOrders(app,state){
 const shopify=state.view==='shopify';
 const root=app.querySelector('[data-orders]');if(!root||!customerCan(state,'orders'))return;
 if(!shopify)void bindWebsiteOrderLinks(root,state);
 if(state.user?.role==='admin')return bindManagementOrders(root,state);
 const token=workspaceToken(state),current=()=>root.isConnected&&sameWorkspace(state,token)&&state.view===(shopify?'shopify':'orders');
 const model={status:'all',productMode:shipmentProductMode(token.company),provider:shopify?'shopify':'all',query:'',...monthDateRange(now()),page:0,pageSize:15,data:null,error:'',busy:false};
 const reads=latestPageRead(model,current);
 const snapshot=pageSnapshot(state,shopify?'shopify-orders':'orders',["data","history","status","provider","query","from","to","page","pageSize"]);snapshot.restore(model);
 const restored=model.provider;
 scopeOrderMarketplaces(state,model);
 bindWebOrderSource(root,state,model,current,restored,()=>{void refresh();});
 const search=bindLiveSearch(root,{formSelector:'[data-order-filters]',fieldName:'query',current,isBusy:()=>model.busy});
 const menus=bindShipmentOperations(root);
 const paint=()=>{if(current())search.paint(()=>{menus.close();paintContent(root,ordersView(model));});};
 async function refresh({page=model.page,pageSize=model.pageSize,silent=false}={}){
  if(!current()||model.busy)return;const request=reads.begin();let loaded=false;model.error='';if(!silent&&!model.data)paint();
  try{const url=(state.user.role==='admin'?'/admin':'')+'/orders?'+new URLSearchParams({company:token.company,provider:model.provider,...(model.status&&model.status!=='all'?{status:model.status}:{}),query:model.query,from:model.from,to:model.to,history:model.history?1:0,page,pageSize});
   const preview=!shopify&&!model.data&&takeNavigationRead(state,'orders',url);
   const data=await (preview||api(url,'GET',undefined,{signal:request.signal}));if(request.active()){model.data=data;if(model.history&&data.historyStart)model.from=data.historyStart;markPageUpdated();model.page=data.page;model.pageSize=data.pageSize;snapshot.save(model);loaded=true;}}
  catch(error){if(request.active()){
   if([401,403,404].includes(error.status)){model.data=null;snapshot.save(model);}
   model.error=error.message;
  }}
  finally{if(request.finish())paint();}
  return loaded&&request.active();
 }
 function scrollAfterPageChange(loaded){
  if(!loaded||!current()||model.error)return;
  const data=model.data;
  // The output toolbar joins the filters on the next frame, changing their height on mobile.
  requestAnimationFrame(()=>{
   if(current()&&!model.loading&&!model.error&&model.data===data)scrollTableStart(root,'.orders-table-wrap');
  });
 }
 const applyFilters=(form,commitSearch=false)=>{if(!current()||model.busy)return;const fields=readSearchFilters(form,model,{commitSearch});if(fields.from>fields.to){form.elements.to.setCustomValidity(i18nT('Bitiş tarihi başlangıçtan önce olamaz.'));form.elements.to.reportValidity();return;}Object.assign(model,fields,{history:model.history&&fields.from===model.from&&fields.to===model.to,page:0,data:null});void refresh();};
 root.addEventListener('submit',event=>{if(!event.target.matches('[data-order-filters]'))return;event.preventDefault();applyFilters(event.target,true);});
 root.addEventListener('change',event=>{
  if(event.target.matches('select[data-table-size]')){
   const pageSize=Number(event.target.value);event.target.value=String(model.pageSize);
   void refresh({page:0,pageSize}).then(scrollAfterPageChange);return;
  }
  if(['provider','status'].includes(event.target.name)&&event.target.form?.matches('[data-order-filters]'))applyFilters(event.target.form);});
 root.addEventListener('input',event=>{if(['from','to'].includes(event.target.name))event.target.form.elements.to.setCustomValidity('');});
 root.addEventListener('click',event=>{if(event.target.closest('.shipment-sku-cell'))return;const row=event.target.closest('[data-order-id]');if(row&&!event.target.closest('a,input,select')&&!window.getSelection()?.toString()){void openOrderDetail(state,row.dataset.orderId);return;}const button=event.target.closest('button');if(!button||button.disabled||model.busy)return;if(button.hasAttribute('data-orders-history')){
   Object.assign(model,analysisPeriodRange('history',now(),state.data?.marketplaceSales?.historyStart),{history:true,page:0});
   void refresh();return;
  }if(button.hasAttribute('data-orders-page')){const page=Number(button.dataset.ordersPage);void refresh({page}).then(scrollAfterPageChange);}else if(button.hasAttribute('data-orders-refresh'))void refresh();});
 root.ordersRefresh=()=>{if(model.loading)return;const form=root.querySelector('form');if(document.querySelector('.order-detail-dialog[open]')||root.querySelector('details[data-shipment-product-name][open]')||!form||(root.contains(document.activeElement)&&document.activeElement?.matches('input,textarea,select,[contenteditable="true"]'))||['provider','status','query','from','to'].some(field=>form.elements[field].value!==model[field]))return;return refresh();};
 root.pageRefresh=async()=>{
  if(model.busy)throw new Error(i18nT('Siparişler yükleniyor. Lütfen tamamlanmasını bekleyin.'));
  const form=root.querySelector('form'),fields=readSearchFilters(form,model);
  if(fields.from>fields.to)throw new Error(i18nT('Başlangıç tarihi bitiş tarihinden sonra olamaz.'));
  if(['provider','status','query','from','to'].some(key=>fields[key]!==model[key]))Object.assign(model,fields,{page:0});
  await refresh();if(model.error)throw new Error(model.error);
 };
 model.loading=!model.data;
 paint();void refresh({silent:true});
}

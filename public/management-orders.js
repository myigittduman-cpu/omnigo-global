import {orderStatusOptions,scopeOrderMarketplaces} from './order-operations.js';
import {api} from './api.js';
import {paintContent} from './content-paint.js';
import {takeNavigationRead} from './navigation-prefetch.js';
import {latestPageRead} from './latest-page-read.js';
import {bindLiveSearch} from './live-search.js';
import {readSearchFilters} from './search-input.js';
import {openOrderDetail} from './order-detail.js';
import {markPageUpdated} from './page-refresh.js';
import {copyShipmentCell} from './shipment-copy.js';
import {bindShipmentOperations} from './shipment-operations.js';
import {scrollTableStart} from './table-page-scroll.js';
import {hasTableTextSelection} from './table-text-selection.js';
import {shipmentProductMode} from './shipment-product-policy.js';
import {workspaceToken,sameWorkspace} from './workspace-context.js';
import {pageSnapshot} from './workspace-page-cache.js';
import {managementOrdersShell,managementOrderProviderOptions,managementOrderRows,managementOrdersPager} from './management-orders-view.js';
import {t,text} from './i18n.js';
import {toast,date} from './ui.js';
import {bindVizyonaOrderSource} from './website-order-links.js';

export function bindManagementOrders(root,state){
 const shopify=state.view==='shopify';
 if(root.pageRefresh||state.user?.role!=='admin'||!(Number(state.company)>0))return;
 const token=workspaceToken(state);
 const current=()=>root.isConnected&&sameWorkspace(state,token)&&state.user?.role==='admin'&&state.view===(shopify?'shopify':'orders');
 const model={status:'all',productMode:shipmentProductMode(token.company),query:'',provider:shopify?'shopify':'all',province:'all',page:0,pageSize:15,data:null};
 const snapshot=pageSnapshot(state,shopify?'shopify-managementOrders':'managementOrders',['query','status','provider','province','from','to','page','pageSize','data']);
 snapshot.restore(model);
 const restored=model.provider;
 scopeOrderMarketplaces(state,model);
 bindVizyonaOrderSource(root,state,model,current,restored,()=>{
  for(const key of ['provider','status','query','province'])form.elements.namedItem(key).value=model[key];
  const clear=form.querySelector('[data-web-clear-range]');
  clear.hidden=!model.from||!model.to;
  if(!clear.hidden)clear.textContent=text`${date(model.from)} – ${date(model.to)} · Tüm geçmiş`;
  paint(null);
  void refresh().catch(()=>{});
 });
 const reads=latestPageRead(model,current);
 root.innerHTML=managementOrdersShell(model);
 const form=root.querySelector('form'),body=root.querySelector('tbody');
 const providerSelect=form.elements.namedItem('provider');
 const feedback=root.querySelector('[data-management-orders-status]'),pager=root.querySelector('[data-orders-pagination]');
 const menus=bindShipmentOperations(root),frame=body.closest('.management-orders-scroll');
 const filters=()=>Object.fromEntries(new FormData(form));
 const isEditing=()=>hasTableTextSelection(root)||Boolean(root.querySelector('details[open]'))||
  Boolean(document.querySelector('.order-detail-dialog[open]'))||
  Object.entries(filters()).some(([key,value])=>value!==model[key]);
 function paint(data){
  if(data?.orderStatuses)paintContent(form.elements.namedItem('status'),orderStatusOptions({...model,data}));
  const requestFilter=providerSelect.value;
  if(!shopify&&paintContent(providerSelect,managementOrderProviderOptions(data,undefined,model.marketplaces,model.vizyonaWeb))){
   providerSelect.value=requestFilter||model.provider;
   if(!providerSelect.value)providerSelect.value='all';
  }
  const open=menus.capture();
  if(paintContent(body,data?managementOrderRows(data.items,model.productMode):''))menus.restore(open);
  paintContent(pager,data?managementOrdersPager(data):'');
  feedback.textContent=data?(data.total?text`${data.total} sipariş · En yeni siparişler üstte`:t('Bu filtrelere uygun sipariş bulunmuyor.')):t('Siparişler yükleniyor…');
 }
 async function refresh({background=false,scroll=false,page=model.page,pageSize=model.pageSize}={}){
  if(!current()||(background&&(model.loading||isEditing())))return;
  const request=reads.begin();
  if(!background)frame.setAttribute('aria-busy','true');
  const query=new URLSearchParams({company:token.company,view:'management',query:model.query,provider:model.provider,...(model.status&&model.status!=='all'?{status:model.status}:{}),province:model.province,page,pageSize});
  try{
   if(model.provider==='vizyona-web'&&model.from&&model.to){query.set('from',model.from);query.set('to',model.to);}
   const url='/admin/orders?'+query;
   const preview=!shopify&&!model.data&&takeNavigationRead(state,'orders',url);
   const data=await (preview||api(url,'GET',undefined,{signal:request.signal}));
   if(!request.active()||(background&&isEditing()))return;
   model.page=data.page;model.pageSize=data.pageSize;model.data=data;snapshot.save(model);paint(data);markPageUpdated();
   if(scroll)scrollTableStart(root,'.management-orders-scroll');
  }catch(error){
   if(!request.active())return;
   if([401,403,404].includes(error.status)){model.data=null;snapshot.save(model);paint(null);}
   feedback.textContent=error.message||t('Siparişler yüklenemedi.');
   if(!background)throw error;
  }finally{if(request.finish())frame.removeAttribute('aria-busy');}
 }
 function clearWebDates(){
  model.from='';model.to='';
  const clear=form.querySelector('[data-web-clear-range]');if(clear)clear.hidden=true;
 }
 function applyFilters({commitSearch=false}={}){
  const next=readSearchFilters(form,model,{commitSearch});
  if(Object.entries(next).some(([key,value])=>model[key]!==value)){
   if(next.provider!==model.provider)clearWebDates();
   Object.assign(model,next,{page:0});
   feedback.textContent=t('Siparişler yükleniyor…');
  }
  return refresh();
 }
 bindLiveSearch(root,{formSelector:'[data-order-filters]',fieldName:'query',current});
 form.addEventListener('submit',event=>{event.preventDefault();if(current())void applyFilters({commitSearch:true}).catch(()=>{});});
 form.addEventListener('change',event=>{if(event.target.matches('select')&&current())void applyFilters().catch(()=>{});});
 pager.addEventListener('change',event=>{
  if(!current()||!event.target.matches('select[data-table-size]'))return;
  const pageSize=Number(event.target.value);event.target.value=String(model.pageSize);
  void refresh({page:0,pageSize,scroll:true}).catch(()=>{});
 });
 root.addEventListener('click',async event=>{
  const button=event.target.closest('button');
  if(!current()||!button||button.disabled)return;
  if(button.hasAttribute('data-web-clear-range')){
   clearWebDates();
   void refresh({page:0}).catch(()=>{});
  }else if(button.hasAttribute('data-shipment-copy')){
   try{await copyShipmentCell({},button.dataset.shipmentCopy,button.dataset.shipmentCopyValue);if(current())toast(t('Kopyalandı.'));}
   catch(error){if(current())toast(error.message);}
  }else if(button.hasAttribute('data-order-detail')){
   if(!hasTableTextSelection(root))void openOrderDetail(state,button.dataset.orderDetail);
  }else if(button.hasAttribute('data-orders-page')){
   const page=Number(button.dataset.ordersPage);
   if(model.data&&Number.isInteger(page)&&page>=0&&page<Math.ceil(model.data.total/model.data.pageSize)){
    model.page=page;void refresh({scroll:true}).catch(()=>{if(current()&&model.data)model.page=model.data.page;});
   }
  }
 });
 root.pageRefresh=applyFilters;
 root.ordersRefresh=()=>refresh({background:true});
 paint(model.data);void refresh({background:Boolean(model.data)}).catch(()=>{});
}

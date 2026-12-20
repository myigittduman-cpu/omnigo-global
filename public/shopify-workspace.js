import {api} from './api.js';
import {customerCan,customerPageVisible,shopifyPageVisible} from './customer-access.js';
import {workspaceToken,sameWorkspace} from './workspace-context.js';
import {dashboardQuery,workspaceDateRange,bindWorkspaceDateRange} from './workspace-date-range.js';
import {html,t} from './i18n.js';
import {esc,platform,money,now} from './ui.js';
import {salesTurnoverVisible,turnoverMoney,turnoverAverage,turnoverLabel} from './sales-turnover.js';
import {loadingState,contentError} from './content-state.js';
import {ordersContent} from './orders-view.js';
import {returnsContent} from './returns-view.js';
import {bindOrders} from './orders.js';
import {bindReturns} from './returns.js';
import {analysisShell} from './report-view.js';
import {bindReporting} from './reporting.js';
import {calendarShell} from './payment-calendar.js';
import {healthShell} from './connection-health.js';
import {shopifySettings,bindShopifySettings} from './shopify-settings.js';
import {bindFileCenter} from './file-center.js';
import {shopifyProducts,bindShopifyProducts} from './shopify-products.js';

export function shopifySections(state){
 if(!shopifyPageVisible(state))return [];
 const can=page=>customerPageVisible(state,page);
 const setup=state.data.workspaceAccess?.setupOptions;
 return [
  ['sales','Satış özeti',['overview','overviewSales'].some(can)],
  ['fileCenter','Dosya Merkezi',can('fileCenter')&&(!setup||setup.live.includes('fileCenter'))],
  ['archive','Hazırlanan dosyalar',can('fileCenter')],
  ['orders','Siparişler',can('orders')],
  ['returns','İptal ve iadeler',can('returns')],
  ['analytics','Analiz ve raporlar',can('analytics')],
  ['payments','Hakedişler',can('payments')],
  ['connections','Bağlantı kontrolü',can('connections')],
 ].filter(([, ,visible])=>visible);
}

export function shopifyNoticeSection(state,detail){
 const section=detail.type==='order'?'orders':detail.type==='operation'?'payments':null;
 if(!section||detail.shopifySection!==section||Number(detail.companyId)!==Number(state.company))return null;
 return shopifySections(state).some(([id])=>id===section)?section:null;
}

export function shopifyContent(state){
 if(!shopifyPageVisible(state))return '';
 const sections=shopifySections(state);
 return html`<section class="shopify-workspace" data-shopify-workspace aria-label="Shopify">
  <div class="shopify-toolbar">
   ${platform('Shopify')}
   <div class="shopify-switch" role="group" aria-label="Shopify bölümleri">
    ${sections.map(([id,label])=>html`<button type="button" class="btn" data-shopify-section="${id}" aria-controls="shopify-panel" aria-pressed="false">${esc(t(label))}</button>`).join('')}
   </div>
   <div class="shopify-actions">${shopifySettings(state)}</div>
  </div>
  <div id="shopify-panel" data-shopify-panel>
   <div data-shopify-output></div>
   <div data-shopify-view></div>
  </div>
 </section>`;
}

export function shopifySales(data){
 const sale=data.sales?.find(row=>row.channel==='Shopify');
 if(!sale)return html`<p class="report-empty">Bu dönemde aktarılmış Shopify satış kaydı yok.</p>`;
 const info=[[t('Sipariş sayısı'),sale.orders??'—']];
 if(salesTurnoverVisible(data)){
  const average=turnoverAverage(sale);
  info.push([t(turnoverLabel(sale)),turnoverMoney(sale)],[t('Ortalama sipariş tutarı'),average===null?'—':money(average)]);
 }
 return html`<dl class="shopify-metrics">${info.map(([label,value])=>html`<div><dt>${esc(label)}</dt><dd>${esc(value)}</dd></div>`).join('')}</dl>`;
}

function bindSales(host,state,current){
 // Date selection belongs to this store view, not to the shared dashboard.
 const period={company:state.company,month:now().slice(0,7),view:'overview'};
 host.innerHTML=html`<section class="report-panel shopify-sales">${workspaceDateRange(period)}
  <div data-shopify-summary aria-live="polite">${loadingState('Satışlar yükleniyor…')}</div></section>`;
 const result=host.querySelector('[data-shopify-summary]');
 let revision=0;
 async function read(){
  const sequence=++revision;
  result.setAttribute('aria-busy','true');
  try{
   const data=await api(dashboardQuery(period)+'&scope=shopify');
   if(!current()||sequence!==revision)return;
   if(Number(data.company?.id)!==Number(period.company))throw new Error(t('Mağaza doğrulanamadı.'));
   result.innerHTML=shopifySales(data);
  }catch(error){
   if(current()&&sequence===revision)result.innerHTML=contentError(error.message);
  }finally{if(current()&&sequence===revision)result.removeAttribute('aria-busy');}
 }
 bindWorkspaceDateRange(host,period,read);
 host.pageRefresh=read;
 host.shopifyRefresh=()=>{if(!result.hasAttribute('aria-busy'))return read();};
 void read();
}

export function bindShopify(app,state,{onSave}={}){
 const root=app.querySelector('[data-shopify-workspace]');
 if(!root||!shopifyPageVisible(state))return;
 const token=workspaceToken(state);
 const live=()=>root.isConnected&&state.view==='shopify'&&sameWorkspace(state,token)&&shopifyPageVisible(state);
 const panel=root.querySelector('[data-shopify-view]');
 const buttons=[...root.querySelectorAll('[data-shopify-section]')];
 bindShopifySettings(root,state,{current:live,onSave});
 function show(section){
  if(!live()||!shopifySections(state).some(([id])=>id===section))return;
  state.shopifySection={...token,section};
  for(const button of buttons)button.setAttribute('aria-pressed',String(button.dataset.shopifySection===section));
  const host=document.createElement('div');
  panel.replaceChildren(host);
  const current=()=>live()&&host.isConnected;
  root.shopifyRefresh=()=>host.shopifyRefresh?.();
  root.pageRefresh=()=>host.pageRefresh?host.pageRefresh():host.firstElementChild?.pageRefresh?.();
  switch(section){
   case 'sales':bindSales(host,state,current);break;
   case 'fileCenter':host.innerHTML=shopifyProducts();bindShopifyProducts(host,state,current);break;
   case 'archive':host.innerHTML=html`<section class="panel file-center" data-file-center></section>`;bindFileCenter(host,state);break;
   case 'orders':host.innerHTML=ordersContent();bindOrders(host,state);break;
   case 'returns':host.innerHTML=returnsContent();bindReturns(host,state);break;
   case 'analytics':
   case 'payments':{
    // Keep report and calendar selections local while inheriting the live workspace identity.
    const scoped=Object.create(state);
    scoped.reportFilters=null;
    scoped.paymentDay='';
    scoped.data={...state.data,channels:[{name:'Shopify',status:'active'}]};
    host.innerHTML=section==='analytics'?analysisShell(scoped):calendarShell(false,[],state.data.company,false);
    bindReporting(host,scoped);
    break;
   }
   case 'connections':host.innerHTML=healthShell();bindReporting(host,state);break;
  }
 }
 for(const button of buttons)button.addEventListener('click',()=>{
  if(button.getAttribute('aria-pressed')!=='true')show(button.dataset.shopifySection);
 });
 const saved=state.shopifySection;
 const preferred=saved&&sameWorkspace(state,saved)&&buttons.find(button=>button.dataset.shopifySection===saved.section);
 if(buttons.length)show((preferred||buttons[0]).dataset.shopifySection);
}

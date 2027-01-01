import {api} from './api.js';
import {calendarToday,shiftCalendarDay} from './calendar-date.js';
import {customerCan} from './customer-access.js';
import {currentLocale,html,t} from './i18n.js';
import {marketplaceLogo,webChannel,vizyonaWeb} from './marketplace-branding.js';
import {salesTurnoverVisible,salesPolicyActive} from './sales-turnover.js';
import {money,toast} from './ui.js';
import {sameWorkspace,workspaceToken} from './workspace-context.js';

export function canReadWebOrders(state){
 const {company,user,data}=state;
 return !state.demo&&!data?.publicDemo&&!user?.websiteOnly&&state.view!=='shopify'
  &&Boolean(webChannel(data?.company))&&Number(company)===Number(data.company.id)
  &&(user?.role==='admin'||(user?.role==='client'&&Number(user.companyId)===Number(company)))&&customerCan(state,'orders');
}

export function canReadVizyonaWeb(state){
 return canReadWebOrders(state)&&webChannel(state.data.company).id==='vizyona-web';
}

export function hasClosingWebSale(state){
 return state.user?.role==='admin'&&state.data.closingBreakdown===true&&
  state.data.sales?.some(row=>row.channel===vizyonaWeb&&row.month===state.month&&row.closingBreakdown===true)===true;
}

// A statement channel is not a marketplace connection or an additional live order feed.
export function salesChannels(state,activeOnly=false){
 if(salesPolicyActive(state.data)){
  const names=new Set((state.data.sales??[]).filter(row=>(!row.month||row.month===state.month)&&row.channel).map(row=>row.channel));
  return [...names].map(name=>({name,status:'active'}));
 }
 const channels=activeOnly?state.data.channels.filter(channel=>channel.status==='active'):state.data.channels;
 return hasClosingWebSale(state)&&!channels.some(channel=>channel.name===vizyonaWeb)
  ?[...channels,{name:vizyonaWeb}]:channels;
}

export function fiestaSalesChannel(state){
 if(!canReadWebOrders(state)||salesPolicyActive(state.data))return null;
 const web=webChannel(state.data.company);
 return web.id==='website'?web:null;
}

// All windows use the store-local date returned by the web order provider.
export function webSalesPeriods(rows,filter,amounts,today=''){
 const period=(from,to)=>({from,to,count:0,cents:amounts?0:null});
 const result={selected:period(filter.period==='history'?'':filter.from,filter.to)};
 if(today){
  result.day=period(today,today);
  result.week=period(shiftCalendarDay(today,-6),today);
  result.month=period(shiftCalendarDay(today,-29),today);
 }
 const windows=Object.values(result);
 for(const row of rows){
  if(!['approved','completed'].includes(row.status))continue;
  const date=row.date.slice(0,10);
  for(const window of windows){
   if((window.from&&date<window.from)||(window.to&&date>window.to))continue;
   window.count++;
   if(window.cents!==null){
    window.cents=Number.isSafeInteger(row.totalCents)&&Number.isSafeInteger(window.cents+row.totalCents)
     ?window.cents+row.totalCents:null;
   }
  }
 }
 return result;
}

function webSalesText({count,cents}){
 return count+' '+t('sipariş')+(cents===null?'':' · '+money(cents));
}

export function fiestaSalesCard(state,compact=false){
 const web=canReadWebOrders(state)?webChannel(state.data.company):null;
 if(web?.id!=='website')return '';
 const style=compact?'channel-card compact-channel-card':'active-sales-card';
 return html`<article class="panel ${style} fiesta-sales-card" data-fiesta-sales-card>
  <header>${marketplaceLogo(web.label)}<span class="fiesta-sales-label">Fiesta Web</span></header>
  <div><strong>Fiesta Ankastre</strong><small>www.fiestaankastre.com</small></div>
  <div class="fiesta-sales-period"><small>${t(salesPolicyActive(state.data)?'Seçili dönem':'Seçili dönem · Ödenen siparişler')}</small><strong data-web-period>—</strong></div>
  <dl class="fiesta-sales-windows">
   <div><dt>Bugün</dt><dd data-web-window="day">—</dd></div>
   <div><dt>Son 7 gün</dt><dd data-web-window="week">—</dd></div>
   <div><dt>Son 30 gün</dt><dd data-web-window="month">—</dd></div>
  </dl>
  ${salesPolicyActive(state.data)?'':html`<small>Pazaryeri toplamına dahil değildir.</small>`}
  <button type="button" class="text-btn channel-sales-link" data-web-card-link>Web siparişlerini incele <span aria-hidden="true">→</span></button>
 </article>`;
}

export function webOrdersEntry(state){
 if(!canReadWebOrders(state))return '';
 const web=webChannel(state.data.company);
 const marker=web.id==='vizyona-web'?'data-vizyona-web-orders':'data-fiesta-web-orders';
 const historyOnly=state.view==='overview'&&hasClosingWebSale(state);
 return html`<button type="button" class="btn" ${marker} title="Web sipariş geçmişi">${marketplaceLogo(web.label,'')}<span>${web.label}</span>${historyOnly?'':'<b data-web-period></b>'}</button>`;
}

export function bindWebOrdersEntry(root,state,range=()=>state.reportFilters,navigate){
 if(!canReadWebOrders(state))return;
 const web=webChannel(state.data.company);
 const entries=[...root.querySelectorAll(web.id==='vizyona-web'?'[data-vizyona-web-orders]':'[data-fiesta-web-orders]')];
 const card=web.id==='website'?root.querySelector?.('[data-fiesta-sales-card]'):null;
 const salesRow=web.id==='website'?root.querySelector?.('[data-web-sales-row]'):null;
 const distribution=root.querySelector?.('[data-web-distribution]');
 // The toolbar, sales card and legend share one period and one order query.
 if(!entries.length&&card)entries.push(card);
 for(const entry of entries){
  const token=workspaceToken(state);
  const output=entry.querySelector('[data-web-period]');
  const active=()=>entry.isConnected&&sameWorkspace(state,token)&&canReadWebOrders(state);
  const rowValue=salesRow?.querySelector('[data-web-period]');
  const windows=card?.querySelectorAll('[data-web-window]')??[];
  const unified=state.view!=='analytics'&&salesPolicyActive(state.data);
  const canSeeAmounts=()=>salesTurnoverVisible(state.data)&&state.data.tableSensitiveVisibility?.overviewSales?.turnover!==false;
  const show=(label,metric=label,periods=null)=>{
   for(const field of windows)field.textContent=periods?webSalesText(periods[field.dataset.webWindow]):label;
   if(unified){
    const row=state.data.sales?.find(item=>item.channel===web.label&&(!item.month||item.month===state.month));
    label=Number.isSafeInteger(row?.orders)?webSalesText({count:row.orders,cents:canSeeAmounts()?row.policyRevenueCents??null:null}):'—';
   }
   output.textContent=label;
   if(rowValue)rowValue.textContent=label;
   if(card&&entry!==card)card.querySelector('[data-web-period]').textContent=label;
   if(distribution&&!unified)distribution.querySelector('.balanced-sales-value').textContent=metric;
  };
  if(output){
   const paint=async()=>{
    if(!active())return;
    const filter=range()||{};
    const today=card?calendarToday():'';
    if(unified&&!windows.length){show('—');return;}
    const key=[filter.from,filter.to,filter.period,today,canSeeAmounts()].join('/');
    if(entry.dataset.range===key)return;
    entry.dataset.range=key;
    show('…');
    try{
     const data=await api(web.ordersPath+'?company='+token.company+'&view=history');
     if(!active()||entry.dataset.range!==key)return;
     if(!data.configured||(!data.checkedAt&&!data.archivedAt)||data.sourceState==='unavailable'||!Array.isArray(data.rows)){show('—');return;}
     const amounts=canSeeAmounts();
     const periods=webSalesPeriods(data.rows,filter,amounts,today);
     const {count,cents}=periods.selected;
     show(webSalesText(periods.selected),amounts?(cents===null?'—':money(cents)):String(count),periods);
    }catch{if(active()&&entry.dataset.range===key)show('—');}
   };
   void paint();
   if(state.view==='analytics'){
    root.addEventListener('submit',()=>queueMicrotask(paint),true);
    root.addEventListener('click',event=>{if(event.target.closest('.analysis-period'))queueMicrotask(paint);},true);
    const select=root.querySelector('.report-filter select[name=channel]');
    if(select)select.addEventListener('change',()=>{
     if(!active()||select.value!==web.id)return;
     select.value=state.reportFilters.channel||'all';
     entry.click();
    });
   }
  }
  const open=()=>{if(active())void openWebOrders(state,range(),navigate);};
  if(entry!==card)entry.onclick=open;
  if(card)card.querySelector('[data-web-card-link]').onclick=open;
  if(distribution)distribution.onclick=open;
  if(salesRow)salesRow.onclick=open;
 }
}

export function filterWebOrders(rows,term,approval,from="",to=""){
 const key=value=>String(value??'').toLocaleLowerCase('tr-TR').replaceAll('ı','i');
 const needle=key(term).trim();
 return rows.filter(row=>(!from||row.date.slice(0,10)>=from)&&(!to||row.date.slice(0,10)<=to)&&(!approval||row.status===approval)&&(!needle||
  [row.orderNo,row.date?.slice(0,10),orderDate(row.date),...row.items.flatMap(item=>[item.sku,item.name])].some(value=>key(value).includes(needle))));
}

function orderDate(value){
 if(typeof value!=='string'||!/^\d{4}-\d{2}-\d{2}/.test(value))return '—';
 const day=new Date(value.length===10?value+'T12:00:00Z':value);
 return Number.isFinite(day.getTime())?day.toLocaleDateString(currentLocale(),{timeZone:'Europe/Istanbul'}):'—';
}

export async function openVizyonaWebOrders(state,range={},navigate){
 return canReadVizyonaWeb(state)&&openWebOrders(state,range,navigate);
}

export async function openWebOrders(state,range={},navigate){
 if(!canReadWebOrders(state)||typeof navigate!=='function')return false;
 const token=workspaceToken(state);
 const filter={company:state.company,provider:webChannel(state.data.company).id,from:range?.period==='history'?'':range?.from||'',to:range?.to||''};
 state.webOrderFilter=filter;
 try{
  if(!await navigate('orders')||!sameWorkspace(state,token)||state.view!=='orders'||!canReadWebOrders(state))return false;
  // A parked Orders tab resumes its existing handlers instead of binding a fresh page.
  if(state.webOrderFilter===filter){
   const root=document.querySelector('#app .workspace > .main [data-orders]');
   return root?.applyWebOrderFilter?.()===true;
  }
  return true;
 }catch{
  if(sameWorkspace(state,token))toast(t('Siparişler açılamadı.'));
  return false;
 }finally{
  if(state.webOrderFilter===filter)delete state.webOrderFilter;
 }
}

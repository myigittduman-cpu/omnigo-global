import {api} from './api.js';
import {customerCan} from './customer-access.js';
import {currentLocale,html,t} from './i18n.js';
import {marketplaceLogo,webChannel} from './marketplace-branding.js';
import {salesTurnoverVisible} from './sales-turnover.js';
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

export function webOrdersEntry(state){
 if(!canReadWebOrders(state))return '';
 const web=webChannel(state.data.company);
 const marker=web.id==='vizyona-web'?'data-vizyona-web-orders':'data-fiesta-web-orders';
 return html`<button type="button" class="btn" ${marker} title="Web sipariş geçmişi">${marketplaceLogo(web.label,'')}<span>${web.label}</span><b data-web-period></b></button>`;
}

export function bindWebOrdersEntry(root,state,range=()=>state.reportFilters,navigate){
 if(!canReadWebOrders(state))return;
 const web=webChannel(state.data.company);
 for(const entry of root.querySelectorAll(web.id==='vizyona-web'?'[data-vizyona-web-orders]':'[data-fiesta-web-orders]')){
  const token=workspaceToken(state);
  const output=entry.querySelector('[data-web-period]');
  const active=()=>entry.isConnected&&sameWorkspace(state,token)&&canReadWebOrders(state);
  if(output){
   const paint=async()=>{
    if(!active())return;
    const filter=range()||{};
    const key=[filter.from,filter.to,filter.period].join('/');
    if(entry.dataset.range===key)return;
    entry.dataset.range=key;
    output.textContent='…';
    try{
     const data=await api(web.ordersPath+'?company='+token.company+'&view=history');
     if(!active()||entry.dataset.range!==key)return;
     if(!data.configured||(!data.checkedAt&&!data.archivedAt)||data.sourceState==='unavailable'){output.textContent='—';return;}
     const orders=filterWebOrders(data.rows,'','',filter.period==='history'?'':filter.from,filter.to)
      .filter(row=>['approved','completed'].includes(row.status));
     output.textContent=orders.length+' '+t('sipariş')+(salesTurnoverVisible(state.data)&&orders.every(r=>Number.isSafeInteger(r.totalCents))
      ?' · '+money(orders.reduce((n,row)=>n+row.totalCents,0)):'');
    }catch{if(active()&&entry.dataset.range===key)output.textContent='—';}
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
  entry.onclick=()=>{if(active())void openWebOrders(state,range(),navigate);};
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

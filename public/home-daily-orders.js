import {canReadWebOrders,openWebOrders} from './vizyona-web-orders.js';
import {salesDistribution} from './balanced-overview.js';
import {salesTurnoverVisible} from './sales-turnover.js';
import {webChannel,isWebLabel} from './marketplace-branding.js';
import {api} from './api.js';
import {calendarToday} from './calendar-date.js';
import {adminClosingShell,bindAdminClosing,canUseAdminClosing} from './admin-month-closing.js';
import {bindMonthlyClosing,closingShell} from './monthly-closing.js';
import {customerPageVisible} from './customer-access.js';
import {usesVizyonaInventory} from './customer-workspace-standard.js';
import {currentLocale,t} from './i18n.js';
import {esc,money} from './ui.js';
import {sameWorkspace,workspaceToken} from './workspace-context.js';

const minute=60_000;
const adminReport={shell:()=>adminClosingShell(true),bind:bindAdminClosing};
const customerReport={shell:closingShell,bind:bindMonthlyClosing};

// Resolve the page and its data source together, including on a workspace change.
export function dailyClosingReport(state){
 if(canUseAdminClosing(state))return adminReport;
 if(!usesVizyonaInventory(state)||state.user.websiteOnly||state.data.publicDemo||!customerPageVisible(state,'overview'))return null;
 const allowed=state.data.workspaceAccess.overviewSections;
 return !Array.isArray(allowed)||allowed.includes('summary')?customerReport:null;
}

// Keep the entire rim stationary. Only its opacity changes.
const dailyRim='<svg class="home-daily-rim" aria-hidden="true" focusable="false" fill="none">'+
 '<rect width="100%" height="100%" rx="11.5" stroke="#edc776"/>'+
 '</svg>';
function dailyActions(canClose,orders){
 const link=orders?'<button type="button" data-nav="orders" class="home-daily-orders">'+esc(t('Siparişlerim'))+' <span aria-hidden="true">→</span></button>':'';
 return canClose?'<div class="closing-daily-actions"><button type="button" class="home-daily-orders" data-month-close>'+esc(t('Ay Kapanış Raporu'))+'</button>'+link+'</div>':link;
}
export function dailyOrdersSection(web='',canClose=false){
 return '<section class="home-daily" aria-labelledby="home-daily-title">'+dailyRim+'<h2 id="home-daily-title">'+esc(t('Günün özeti'))+'</h2>'+
  '<div class="home-daily-flow" data-daily-orders aria-live="polite" title="'+esc(t('Bugün aktarılan pazaryeri siparişleri ve sipariş tutarları'))+'">'+esc(t('Siparişler yükleniyor…'))+web+'</div>'+
  dailyActions(canClose,true)+'</section>';
}

function channelStart(row){
 const status=Number.isSafeInteger(row.orders)&&row.orders>=0?(row.orders>0?'positive':'zero'):null;
 return (status?'<span data-daily-sales="'+status+'">':'<span>')+esc(row.channel)+' <b>';
}

export function dailyOrderFigures(data,connected=[]){
 const amount=cents=>data.showAmounts?' · '+(cents===null?'—':esc(money(cents))):'';
 const number=n=>esc(n.toLocaleString(currentLocale()));
 const channels=data.channels.filter(row=>!isWebLabel(row.channel));
 const present=new Set(channels.map(row=>row.channel));
 for(const name of new Set(connected)){
  if(!isWebLabel(name)&&!present.has(name)&&name.toLowerCase()!=='shopify')channels.push({channel:name,orders:0,grossCents:0});
 }
 const count=channels.reduce((sum,row)=>sum+row.orders,0);
 const total=channels.every(row=>Number.isSafeInteger(row.grossCents))?channels.reduce((sum,row)=>sum+row.grossCents,0):null;
 return '<strong>'+number(count)+' '+esc(t('sipariş'))+amount(total)+'</strong>'+
  channels.map(row=>channelStart(row)+number(row.orders)+amount(row.grossCents)+'</b></span>').join('');
}

function webCount(data,day,monthly=false){
 const count=monthly?data?.monthCount:data?.count;
 if(data?.configured!==true||data.day!==day||!Number.isSafeInteger(count)||count<0)return null;
 const known=data.sourceState==='ready'||(data.sourceState==='waiting'&&(data.checkedAt>0||data.archivedAt>0));
 return known?count:null;
}

export function webDailyLabel(data,day,showAmounts){
 const count=webCount(data,day);
 if(count===null)return '—';
 return count.toLocaleString(currentLocale())+(showAmounts?' · '+(Number.isSafeInteger(data.totalCents)?money(data.totalCents):'—'):'');
}

export function webMonthLabel(data,day,showAmounts){
 const count=webCount(data,day,true);
 if(count===null)return t('Veri bekleniyor');
 if(!showAmounts)return count.toLocaleString(currentLocale());
 return Number.isSafeInteger(data.monthTotalCents)?money(data.monthTotalCents):t('Veri bekleniyor');
}

function bindDailyWeb(holder,state,signal,navigate){
 let scope='',value=null,next=0,controller=null;
 signal.addEventListener('abort',()=>controller?.abort(),{once:true});
 return async function update(token,day,key){
  const entry=holder.querySelector('[data-web-today]');
  if(!entry||!canReadWebOrders(state)||signal.aborted)return;
  if(scope!==key){controller?.abort();scope=key;value=null;next=0;controller=null;}
  const active=()=>!signal.aborted&&scope===key&&sameWorkspace(state,token)&&calendarToday()===day&&canReadWebOrders(state);
  const open=()=>{if(active())void openWebOrders(state,{from:day,to:day},navigate);};
  entry.onclick=open;
  entry.onkeydown=event=>{if(event.key==='Enter'||event.key===' '){event.preventDefault();open();}};
  const monthly=holder.querySelector('[data-web-month]');
  if(monthly)monthly.onclick=()=>{if(active())void openWebOrders(state,{from:day.slice(0,7)+'-01',to:day},navigate);};
  const paint=()=>{
   if(!active())return;
   const currentEntry=holder.querySelector('[data-web-today]');
   const currentMonth=holder.querySelector('[data-web-month]');
   const amounts=salesTurnoverVisible(state.data);
   if(currentEntry){
    const count=webCount(value,day);
    if(count===null)delete currentEntry.dataset.dailySales;
    else currentEntry.dataset.dailySales=count?'positive':'zero';
    currentEntry.querySelector('b').textContent=webDailyLabel(value,day,amounts&&currentEntry.dataset.amounts==='true');
   }
   if(currentMonth){
    const moneyVisible=amounts&&state.data.homeMonth?.showAmounts===true;
    currentMonth.querySelector('.balanced-sales-value').textContent=webMonthLabel(value,day,moneyVisible);
    currentMonth.querySelector('.balanced-sales-pct').textContent=webCount(value,day,true)===0&&(!moneyVisible||value.monthTotalCents===0)?new Intl.NumberFormat(currentLocale(),{style:'percent'}).format(0):'—';
   }
  };
  paint();
  if(controller||Date.now()<next||document.hidden||!holder.isConnected||holder.closest('.workspace')?.querySelector('[data-full-page-back]'))return;
  const current=new AbortController();controller=current;
  try{
   const result=await api(webChannel(state.data.company).ordersPath+'?company='+token.company+'&view=summary','GET',undefined,{signal:current.signal});
   if(active()){value=result;next=Date.now()+5*minute;}
  }catch{if(active()){value={};next=Date.now()+minute;}}
  finally{if(controller===current){controller=null;paint();}}
 };
}

export function bindDailyOrders(holder,state,signal,navigate){
 holder.addEventListener?.('click',event=>{
  if(event.target.closest('[data-month-close]')&&dailyClosingReport(state))void navigate('overview',{position:{section:'closing'}});
 },{signal});
 const web=bindDailyWeb(holder,state,signal,navigate);
 let scope='',markup='',expires=0,request=null,previous=null,rendered='',showAmounts=false;
 function paint(){
  const output=holder.querySelector('[data-daily-orders]');
  if(!output||!markup)return;
  const entry=output.querySelector('[data-web-today]');
  if(entry)entry.dataset.amounts=String(showAmounts&&state.data.homeDay?.showAmounts!==false);
  if(output!==previous||rendered!==markup){
   output.innerHTML=markup;
   if(entry)output.append(entry);
   previous=output;rendered=markup;
  }
 }
 async function refresh(){
  const token=workspaceToken(state),day=calendarToday();
  const key=[token.user,token.company,token.revision,day].join('/');
  void web(token,day,key);
  if(scope!==key||!holder.querySelector('[data-daily-orders]')){
   request?.abort();request=null;scope=key;expires=0;markup=esc(t('Siparişler yükleniyor…'));paint();
  }
  if(signal.aborted||!holder.isConnected||Number(state.data?.company?.id)!==Number(token.company)||!holder.querySelector('[data-daily-orders]')||document.hidden||holder.closest('.workspace')?.querySelector('[data-full-page-back]'))return;
  paint();
  if(request||Date.now()<expires)return;
  const pending=new AbortController();request=pending;
  const active=()=>!signal.aborted&&request===pending&&sameWorkspace(state,token)&&calendarToday()===day;
  try{
   const endpoint=state.user.role==='admin'?'/admin/orders':'/orders';
   const data=await api(endpoint+'?'+new URLSearchParams({company:token.company,view:'daily'}),'GET',undefined,{signal:pending.signal});
   if(!active())return;
   if(data.date!==day||!Array.isArray(data.channels))throw new Error(t('Siparişler yüklenemedi.'));
   showAmounts=data.showAmounts===true&&salesTurnoverVisible(state.data);
   markup=dailyOrderFigures({...data,showAmounts},state.data?.inventoryLayout?.marketplaceChannels??[]);expires=Date.now()+minute;
  }catch(error){
   if(!active())return;
   markup=esc(error.message||t('Siparişler yüklenemedi.'));expires=Date.now()+15_000;
  }finally{
   if(request===pending){if(active()){paint();void web(token,day,key);}request=null;}
  }
 }
 const timer=setInterval(refresh,15_000);
 document.addEventListener('visibilitychange',refresh,{signal});
 signal.addEventListener('abort',()=>{clearInterval(timer);request?.abort();},{once:true});
 return refresh;
}

function dashboardDaySection(state,ordersLink,web){
 const day=state.data?.homeDay;
 const rows=day?.date===calendarToday()&&Array.isArray(day.channels)?day.channels.filter(row=>!isWebLabel(row.channel)):[];
 const moneyAllowed=day?.showAmounts===true&&salesTurnoverVisible(state.data);
 const count=value=>Number.isSafeInteger(value)?esc(value.toLocaleString(currentLocale())):'—';
 const price=value=>Number.isSafeInteger(value)?esc(money(value)):'—';
 const sum=key=>rows.length&&rows.every(row=>Number.isSafeInteger(row[key]))?rows.reduce((total,row)=>total+row[key],0):null;
 const total=rows.length?'<strong>'+count(sum('orders'))+' '+esc(t('sipariş'))+
  (moneyAllowed?' · '+esc(t('Toplam Ciro'))+' '+price(sum('turnoverCents')):'')+'</strong>':esc(t('Günlük özet verisi yok.'));
 return '<div class="home-daily" aria-labelledby="home-daily-title">'+dailyRim+'<h2 id="home-daily-title">'+esc(t('Günün özeti'))+'</h2>'+
  '<div class="home-daily-flow">'+total+rows.map(row=>channelStart(row)+count(row.orders)+
   (moneyAllowed?' · '+price(row.turnoverCents):'')+'</b></span>').join('')+web+'</div>'+
  dailyActions(Boolean(dailyClosingReport(state)),ordersLink)+'</div>';
}

export function homeSalesSection(state,ordersLink,restricted){
 const channel=ordersLink&&canReadWebOrders(state)?webChannel(state.data.company):null;
 const web=channel?'<span role="button" tabindex="0" data-web-today data-amounts="'+
  (restricted&&state.data.homeDay?.showAmounts===true)+'" aria-haspopup="dialog" title="'+esc(t('Web siparişleri toplama dahil değildir.'))+'">'+
  esc(channel.id==='website'?'Fiestaankastre Web':channel.label)+' <b>—</b></span>':'';
 const daily=ordersLink&&!restricted?dailyOrdersSection(web,Boolean(dailyClosingReport(state))):dashboardDaySection(state,ordersLink,web);
 const month=state.data?.homeMonth;
 if(!month&&!restricted)return '<section class="home-sales-summary">'+daily+'<p class="report-empty">'+esc(t('Aylık satış dağılımı bu hesap için kullanılamıyor.'))+'</p></section>';
 const amounts=month?.showAmounts===true&&salesTurnoverVisible(state.data);
 const metric=amounts?'turnoverCents':'orders';
 const series=month?.month===calendarToday().slice(0,7)&&Array.isArray(month.channels)?month.channels.filter(row=>!isWebLabel(row.channel)).map(row=>({
  name:row.channel,value:Number.isSafeInteger(row[metric])?row[metric]:null
 })):[];
 return '<section class="home-sales-summary">'+daily+'<h2>'+esc(t('Bu Ay'))+' · '+esc(t(amounts?'Satış dağılımı':'Sipariş dağılımı'))+'</h2>'+
  salesDistribution(series,amounts,true,web?webChannel(state.data.company).label:'')+'</section>';
}

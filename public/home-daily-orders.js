import {canReadVizyonaWeb,openVizyonaWebOrders} from './vizyona-web-orders.js';
import {salesDistribution} from './balanced-overview.js';
import {salesTurnoverVisible} from './sales-turnover.js';
import {api} from './api.js';
import {calendarToday} from './calendar-date.js';
import {currentLocale,t} from './i18n.js';
import {esc,money} from './ui.js';
import {sameWorkspace,workspaceToken} from './workspace-context.js';

const minute=60_000;
// Normalized lengths keep the highlight moving evenly around wide and narrow cards.
const dailyRim='<svg class="home-daily-rim" aria-hidden="true" focusable="false" fill="none">'+
 '<rect width="100%" height="100%" rx="11.5" pathLength="1000" stroke="#f1ce83" stroke-dasharray="55 945"/>'+
 '</svg>';
export function dailyOrdersSection(){
 return '<section class="home-daily" aria-labelledby="home-daily-title">'+dailyRim+'<h2 id="home-daily-title">'+esc(t('Günün özeti'))+'</h2>'+
  '<div class="home-daily-flow" data-daily-orders aria-live="polite" title="'+esc(t('Bugün aktarılan pazaryeri siparişleri ve sipariş tutarları'))+'">'+esc(t('Siparişler yükleniyor…'))+'</div>'+
  '<button type="button" data-nav="orders" class="home-daily-orders">'+esc(t('Siparişlerim'))+' <span aria-hidden="true">→</span></button></section>';
}

function channelStart(row){
 const status=Number.isSafeInteger(row.orders)&&row.orders>=0?(row.orders>0?'positive':'zero'):null;
 return (status?'<span data-daily-sales="'+status+'">':'<span>')+esc(row.channel)+' <b>';
}

export function dailyOrderFigures(data,connected=[]){
 const amount=cents=>data.showAmounts?' · '+(cents===null?'—':esc(money(cents))):'';
 const number=n=>esc(n.toLocaleString(currentLocale()));
 const channels=[...data.channels];
 const present=new Set(channels.map(row=>row.channel));
 for(const name of new Set(connected)){
  if(!present.has(name)&&name.toLowerCase()!=='shopify')channels.push({channel:name,orders:0,grossCents:0});
 }
 const count=channels.reduce((sum,row)=>sum+row.orders,0);
 const total=channels.every(row=>Number.isSafeInteger(row.grossCents))?channels.reduce((sum,row)=>sum+row.grossCents,0):null;
 return '<strong>'+number(count)+' '+esc(t('sipariş'))+amount(total)+'</strong>'+
  channels.map(row=>channelStart(row)+number(row.orders)+amount(row.grossCents)+'</b></span>').join('');
}

export function webDailyLabel(data,day,showAmounts){
 if(!data?.configured||data.day!==day||data.sourceState==='unavailable')return t('Güncel veri doğrulanamadı');
 if(data.sourceState==='waiting')return t('XML kaydı bekleniyor');
 if(data.sourceState!=='ready'||!Number.isSafeInteger(data.count)||data.count<0)return t('Güncel veri doğrulanamadı');
 return data.count+' '+t('sipariş')+(showAmounts&&Number.isSafeInteger(data.totalCents)?' · '+money(data.totalCents):'');
}

function bindDailyWeb(holder,state,signal){
 let scope='',value=null,next=0,controller=null;
 signal.addEventListener('abort',()=>controller?.abort(),{once:true});
 return async function update(token,day,key){
  const entry=holder.querySelector('[data-web-today]');
  if(!entry||!canReadVizyonaWeb(state)||signal.aborted)return;
  if(scope!==key){controller?.abort();scope=key;value=null;next=0;controller=null;}
  const active=()=>!signal.aborted&&scope===key&&sameWorkspace(state,token)&&calendarToday()===day&&canReadVizyonaWeb(state);
  entry.onclick=()=>{if(active())openVizyonaWebOrders(state);};
  const paint=()=>{
   const text=holder.querySelector('[data-web-today] b');
   if(text&&active()&&value)text.textContent=webDailyLabel(value,day,salesTurnoverVisible(state.data)&&state.data.homeDay?.showAmounts!==false);
  };
  paint();
  if(controller||Date.now()<next||document.hidden||!holder.isConnected||holder.closest('.workspace')?.querySelector('[data-full-page-back]'))return;
  const current=new AbortController();controller=current;
  try{
   const result=await api('/vizyona-web/orders?company='+token.company+'&view=summary','GET',undefined,{signal:current.signal});
   if(active()){value=result;next=Date.now()+5*minute;}
  }catch{if(active()){value={};next=Date.now()+minute;}}
  finally{if(controller===current){controller=null;paint();}}
 };
}

export function bindDailyOrders(holder,state,signal){
 const web=bindDailyWeb(holder,state,signal);
 let scope='',markup='',expires=0,request=null;
 function paint(){
  const output=holder.querySelector('[data-daily-orders]');
  if(output&&markup&&output.innerHTML!==markup)output.innerHTML=markup;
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
   markup=dailyOrderFigures({...data,showAmounts:data.showAmounts===true&&salesTurnoverVisible(state.data)},state.data?.inventoryLayout?.marketplaceChannels??[]);expires=Date.now()+minute;
  }catch(error){
   if(!active())return;
   markup=esc(error.message||t('Siparişler yüklenemedi.'));expires=Date.now()+15_000;
  }finally{
   if(request===pending){if(active())paint();request=null;}
  }
 }
 const timer=setInterval(refresh,15_000);
 document.addEventListener('visibilitychange',refresh,{signal});
 signal.addEventListener('abort',()=>{clearInterval(timer);request?.abort();},{once:true});
 return refresh;
}

function dashboardDaySection(state,ordersLink){
 const day=state.data?.homeDay;
 const rows=day?.date===calendarToday()&&Array.isArray(day.channels)?day.channels:[];
 const moneyAllowed=day?.showAmounts===true&&salesTurnoverVisible(state.data);
 const count=value=>Number.isSafeInteger(value)?esc(value.toLocaleString(currentLocale())):'—';
 const price=value=>Number.isSafeInteger(value)?esc(money(value)):'—';
 const sum=key=>rows.length&&rows.every(row=>Number.isSafeInteger(row[key]))?rows.reduce((total,row)=>total+row[key],0):null;
 const total=rows.length?'<strong>'+count(sum('orders'))+' '+esc(t('sipariş'))+
  (moneyAllowed?' · '+esc(t('Toplam Ciro'))+' '+price(sum('turnoverCents')):'')+'</strong>':esc(t('Günlük özet verisi yok.'));
 return '<div class="home-daily" aria-labelledby="home-daily-title">'+dailyRim+'<h2 id="home-daily-title">'+esc(t('Günün özeti'))+'</h2>'+
  '<div class="home-daily-flow">'+total+rows.map(row=>channelStart(row)+count(row.orders)+
   (moneyAllowed?' · '+price(row.turnoverCents):'')+'</b></span>').join('')+'</div>'+
  (ordersLink?'<button type="button" data-nav="orders" class="home-daily-orders">'+esc(t('Siparişlerim'))+' <span aria-hidden="true">→</span></button>':'')+'</div>';
}

export function homeSalesSection(state,ordersLink,restricted){
 const web=ordersLink&&canReadVizyonaWeb(state)?'<button type="button" class="home-daily-orders" data-web-today aria-haspopup="dialog">'+
  esc(t('Vizyona Web'))+' · '+esc(t('Bugün'))+' · <b>'+esc(t('Yükleniyor…'))+'</b> · '+esc(t('Ciroya dahil değil'))+' →</button>':'';
 const daily=(ordersLink&&!restricted?dailyOrdersSection():dashboardDaySection(state,ordersLink))+web;
 const month=state.data?.homeMonth;
 if(!month&&!restricted)return '<section class="home-sales-summary">'+daily+'<p class="report-empty">'+esc(t('Aylık satış dağılımı bu hesap için kullanılamıyor.'))+'</p></section>';
 const amounts=month?.showAmounts===true&&salesTurnoverVisible(state.data);
 const metric=amounts?'turnoverCents':'orders';
 const series=month?.month===calendarToday().slice(0,7)&&Array.isArray(month.channels)?month.channels.map(row=>({
  name:row.channel,value:Number.isSafeInteger(row[metric])?row[metric]:null
 })):[];
 return '<section class="home-sales-summary">'+daily+'<h2>'+esc(t('Bu Ay'))+' · '+esc(t(amounts?'Satış dağılımı':'Sipariş dağılımı'))+'</h2>'+
  salesDistribution(series,amounts,true)+'</section>';
}

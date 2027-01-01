import {canReadWebOrders,fiestaSalesChannel,salesChannels} from './vizyona-web-orders.js';
import {totalTurnoverLabel,displayedTurnoverValue,salesTurnoverVisible,salesPolicyActive} from './sales-turnover.js';
import {html,t,currentLocale} from './i18n.js';
import {marketplaceLogo,webChannel} from './marketplace-branding.js';
import {esc,money} from './ui.js';

const marketplaceColors={
 Hepsiburada:'#e49855',n11:'#ce82ba',idefix:'#858bf0','PTT AVM':'#75addc',Pazarama:'#58c1c1',
 Koçtaş:'#d17a60',Trendyol:'#e6c270','Amazon Türkiye':'#9aa9e3',Çiçeksepeti:'#cf90a6',
 'MediaMarkt Türkiye':'#d27881',Teknosa:'#b5a0dc',Shopify:'#9ac17a',
};
const otherColors=['#69bbaf','#927ee2','#d7b471','#81a9d1','#d881a5','#82b578'];
const ringStart=0.625,ringEnd=0.96;

/** Presentation only: use already-loaded daily values; missing days remain unknown. */
export function overviewDailyData(data){
 const amounts=salesTurnoverVisible(data),metric=amounts?'amountCents':'quantity';
 const valueOf=amounts?displayedTurnoverValue:day=>day&&Object.hasOwn(day,'orderedQuantity')?day.orderedQuantity:day?.quantity;
 const active=new Set(data.channels.filter(channel=>channel.status==='active').map(channel=>channel.name));
 const items=(data.marketplaceSales?.channels||[]).filter(item=>active.has(item.channel)&&item.available&&Array.isArray(item.days)&&item.days.some(day=>Number.isFinite(valueOf(day))));
 const dates=[...new Set(items.flatMap(item=>item.days.map(day=>day.date)))].sort();
 const series=items.map(item=>new Map(item.days.map(day=>[day.date,day])));
 const days=dates.map(date=>{
  const values=series.map(rows=>valueOf(rows.get(date)));
  return {date,[metric]:values.every(Number.isFinite)?values.reduce((sum,value)=>sum+value,0):null};
 });
 return {days,known:items.length,total:active.size};
}
// Each channel is already aggregated. Inconsistent duplicates cannot form a verified total.
export function uniqueSalesRows(rows,amountKey){
 const channels=new Map();
 for(const row of rows){
  const name=row.channel;
  if(!name)continue;
  const previous=channels.get(name);
  const value=key=>Number.isSafeInteger(row[key])&&row[key]>=0&&(!previous||previous[key]===row[key])?row[key]:null;
  channels.set(name,{channel:name,orders:value('orders'),[amountKey]:value(amountKey)});
 }
 return [...channels.values()];
}

function distributionRows(state,amounts){
 if(salesPolicyActive(state.data)){
  const rows=(state.data.sales??[]).filter(row=>!row.month||row.month===state.month);
  return uniqueSalesRows(rows,'policyRevenueCents').map(row=>({name:row.channel,value:amounts?row.policyRevenueCents:row.orders}));
 }
 const rows=salesChannels(state,true).map(channel=>{
  const sale=state.data.sales.find(item=>item.channel===channel.name&&item.month===state.month);
  const value=amounts?displayedTurnoverValue(sale):sale?.orders;
  return {name:channel.name,value:Number.isFinite(value)?value:null};
 });
 return rows;
}
function distributionSegments(rows){
 const total=rows.reduce((sum,row)=>sum+Math.max(0,row.value??0),0);
 let end=0,otherIndex=0;
 const segments=rows.map(row=>{
  const share=row.value>0?row.value/total:0;
  const color=Object.hasOwn(marketplaceColors,row.name)?marketplaceColors[row.name]:otherColors[otherIndex++%otherColors.length];
  const start=end;
  end+=share;
  return {...row,start,end,color,share};
 });
 const lastPositive=segments.findLast(row=>row.share>0);
 if(lastPositive)lastPositive.end=1;
 return {segments,total,partial:rows.some(row=>row.value===null),negative:rows.some(row=>row.value<0)};
}

function distribution(state,amounts){
 const unified=salesPolicyActive(state.data);
 const web=unified?(canReadWebOrders(state)?webChannel(state.data.company):null):fiestaSalesChannel(state);
 return salesDistribution(distributionRows(state,amounts),amounts,state.data.workspaceAccess?.vizyonaClient,web?.label,true,
  {unified,partial:unified&&state.data.salesPartial===true});
}

export function salesDistribution(rows,amounts,vizyona=false,webName='',selectedPeriod=false,options={}){
 const {segments,total,partial:unknown,negative}=distributionSegments(rows);
 const partial=unknown||options.partial===true;
 const separateWeb=webName&&!options.unified;
 const shortcut=selectedPeriod?'data-web-distribution':'data-web-month aria-haspopup="dialog"';
 if(!segments.length&&!separateWeb)return html`<p class="report-empty">Pazaryeri satış verisi bekleniyor.</p>`;
 const valueOf=amounts?money:value=>value.toLocaleString(currentLocale());
 const percent=new Intl.NumberFormat(currentLocale(),{style:'percent',maximumFractionDigits:1});
 const arcs=segments.filter(row=>row.share>0);
 const gradient=arcs.length
  ? 'conic-gradient('+arcs.map(row=>`${row.color} ${row.start}turn ${row.end}turn`).join(',')+')'
  : 'var(--balanced-line,#445169)';
 const totalLabel=t(negative?(amounts?'Grafikteki ciro':'Grafikteki sipariş sayısı'):partial?(amounts?'Bilinen ciro':'Bilinen sipariş sayısı'):(amounts?(vizyona?totalTurnoverLabel():'Toplam ciro'):'Toplam sipariş'));
 const totalValue=segments.every(row=>row.value===null)?t('Veri bekleniyor'):valueOf(total);
 const notes=[
  partial?t('Bazı pazaryerlerinin verisi bekleniyor. Paylar mevcut verilere göre hesaplandı.'):'',
  negative?t('Negatif tutarlar listede gösterilir ve halka grafiğin pay hesabına girmez.'):'',
 ].filter(Boolean);
 return html`<div class="balanced-sales-distribution" data-sales-distribution>
  <div class="balanced-sales-plot">
   <div class="balanced-sales-ring${arcs.length?' balanced-sales-ring--populated':''}" data-sales-gradient="${esc(gradient)}">
    <div class="balanced-sales-slice"></div>
    <div class="balanced-sales-center"><span data-sales-center-label data-default="${esc(totalLabel)}">${esc(totalLabel)}</span>
     <strong data-sales-center-value data-default="${esc(totalValue)}">${esc(totalValue)}</strong><small data-sales-center-share></small></div>
   </div>
  </div>
  <ul class="balanced-sales-legend" aria-label="${t('Pazaryeri payları')}">
   ${segments.map((row,index)=>{
    const value=row.value===null?t('Veri bekleniyor'):valueOf(row.value);
    const share=row.value===null||row.value<0?'':percent.format(row.share);
    const link=options.unified&&row.name===webName?shortcut:'';
    return html`<li><button type="button" class="balanced-sales-channel" data-sales-segment="${index}" ${link}
     data-start="${row.start}" data-end="${row.end}" data-share="${esc(share)}" data-sales-color="${row.color}" aria-pressed="false">
      <i class="balanced-sales-dot" aria-hidden="true"></i>${marketplaceLogo(row.name,'')}
      <span class="balanced-sales-name">${esc(row.name)}</span><strong class="balanced-sales-value">${esc(value)}</strong>
      <span class="balanced-sales-pct">${esc(share||'—')}</span>
     </button></li>`;
   }).join('')}
  ${separateWeb?html`<li><button type="button" class="balanced-sales-channel" ${shortcut} title="${esc(t('Web siparişleri toplama dahil değildir.'))}">
    <i class="balanced-sales-dot" aria-hidden="true"></i>${marketplaceLogo(webName,'')}
    <span class="balanced-sales-name">${esc(webName)}</span><strong class="balanced-sales-value">${esc(t('Veri bekleniyor'))}</strong>
    <span class="balanced-sales-pct">—</span></button></li>`:''}
  </ul>
  ${notes.length?html`<p class="balanced-sales-note">${esc(notes.join(' '))}</p>`:''}
 </div>`;
}

const mountedCharts=new WeakSet();
export function bindOverviewSalesDistribution(root){
 for(const chart of root.querySelectorAll('[data-sales-distribution]')){
  if(mountedCharts.has(chart))continue;
  mountedCharts.add(chart);
  const ring=chart.querySelector('.balanced-sales-ring');
  const label=chart.querySelector('[data-sales-center-label]');
  const value=chart.querySelector('[data-sales-center-value]');
  const share=chart.querySelector('[data-sales-center-share]');
  const buttons=[...chart.querySelectorAll('[data-sales-segment]')];
  ring.style.setProperty('--sales-gradient',ring.dataset.salesGradient);
  for(const button of buttons)button.style.setProperty('--sales-color',button.dataset.salesColor);
  let shown=null,pinned=null;
  function show(button){
   if(shown===button)return;
   shown?.classList.remove('is-highlighted');
   shown=button;
   shown?.classList.add('is-highlighted');
   label.textContent=button?.querySelector('.balanced-sales-name').textContent??label.dataset.default;
   value.textContent=button?.querySelector('.balanced-sales-value').textContent??value.dataset.default;
   share.textContent=button?.dataset.share??'';
   const style=ring.style;
   style.setProperty('--sales-highlight-start',(button?.dataset.start??0)+'turn');
   style.setProperty('--sales-highlight-end',(button?.dataset.end??0)+'turn');
   ring.classList.toggle('has-highlight',Boolean(button&&button.dataset.start!==button.dataset.end));
  }
  function pin(button){
   pinned=button===pinned?null:button;
   buttons.forEach(item=>item.setAttribute('aria-pressed',String(item===pinned)));
   show(pinned);
  }
  function at(event){
   const box=ring.getBoundingClientRect();
   const x=(event.clientX-box.left-box.width/2)/(box.width/2);
   const y=(event.clientY-box.top-box.height/2)/(box.height/2);
   const radius=Math.hypot(x,y);
   if(radius<ringStart||radius>ringEnd)return null;
   const angle=(Math.atan2(x,-y)/(2*Math.PI)+1)%1;
   return buttons.find(button=>angle>=Number(button.dataset.start)&&angle<Number(button.dataset.end))??null;
  }
  ring.onpointermove=event=>{if(event.pointerType==='mouse')show(at(event)??pinned);};
  ring.onpointerleave=()=>show(pinned);
  ring.onclick=event=>{const button=at(event);if(button)pin(button);};
  for(const button of buttons){
   button.onpointerenter=event=>{if(event.pointerType==='mouse')show(button);};
   button.onpointerleave=()=>show(pinned);
   button.onfocus=()=>show(button);
   button.onblur=()=>show(pinned);
   button.onclick=()=>pin(button);
   button.onkeydown=event=>{if(event.key==='Escape'&&pinned)pin(pinned);};
  }
 }
}
export function overviewSalesDistribution(state){
 const amounts=salesTurnoverVisible(state.data);
 return html`<div class="balanced-overview-charts balanced-overview-charts--distribution">
  <section class="panel balanced-overview-distribution"><div class="balanced-overview-heading"><h2>${t(amounts?'Satış dağılımı':'Pazaryeri sipariş sayıları')}</h2><small>${t('Seçili dönem')}</small></div>${distribution(state,amounts)}</section>
 </div>`;
}

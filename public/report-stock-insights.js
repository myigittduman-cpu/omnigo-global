import {api} from './api.js';
import {calendarToday,shiftCalendarDay} from './calendar-date.js';
import {paintContent} from './content-paint.js';
import {customerCan} from './customer-access.js';
import {currentLocale,html,t} from './i18n.js';
import {inventoryCapabilities} from './inventory-capabilities.js';
import {date,esc} from './ui.js';
import {sameWorkspace,workspaceToken} from './workspace-context.js';
import {watchStockChanges} from './workspace-page-cache.js';

export function stockInsightsAllowed(state,report){
 if(!state||state.view!=='analytics'||state.demo||state.data?.publicDemo||!['admin','client'].includes(state.user?.role)||
  !Number.isSafeInteger(Number(state.company))||Number(state.company)<1||Number(state.data?.company?.id)!==Number(state.company)||
  Number(report?.company?.id)!==Number(state.company)||report.channel!=='all'||report.to!==calendarToday()||
  state.user.role==='client'&&Number(state.user.companyId)!==Number(state.company))return false;
 const rights=inventoryCapabilities(state);
 return customerCan(state,'analytics')&&rights.view&&rights.viewSales&&rights.viewMarketplaceStocks;
}

export function insightSection(state,report){
 return stockInsightsAllowed(state,report)?html`<details class="report-panel" data-stock-insights>
  <summary><strong>Satış hızı ve stok planı</strong> · Son 7 tam gün</summary>
  <div data-stock-results aria-live="polite"></div>
 </details>`:'';
}

const amount=value=>Number.isSafeInteger(value)&&value>=0;
const number=(value,places=0)=>value.toLocaleString(currentLocale(),{maximumFractionDigits:places});
const diff=(previous,recent)=>recent===previous?t('Sabit'):previous===0?t('Önceki dönemde satış yok'):
 (recent>previous?'+':'')+number(100*(recent-previous)/previous,1)+'%';

export function stockPlan({previous,recent,stock}){
 if(!amount(recent)||!amount(previous))throw new Error('Invalid sales units');
 const trend=recent===previous?'Sabit':recent>previous?'Hızlanan':'Yavaşlayan';
 const speed=recent/7;
 if(!amount(stock)||!recent)return {trend,speed,days:null,needed:null,status:'—'};
 const days=7*stock/recent;
 return {trend,speed,days,needed:Math.max(0,2*recent-stock),status:stock===0?'Tükendi':days<=7?'Kritik':days<14?'Takviye':'Yeterli'};
}

export function stockFigures(data,company,today=calendarToday()){
 const day=n=>shiftCalendarDay(today,-n);
 if(data?.company!==Number(company)||JSON.stringify(data.ranges)!==JSON.stringify([[day(14),day(8)],[day(7),day(1)]])||
  !Array.isArray(data.channels)||!Array.isArray(data.excluded)||!Array.isArray(data.products)||
  !Number.isFinite(Date.parse(data.asOf))||Math.abs(Date.now()-Date.parse(data.asOf))>300000)throw new Error('Invalid stock scope');
 const omitted=data.excluded.length?html`<p class="report-warning">İki haftası da doğrulanamayan kanallar hesap dışı kaldı. ${esc(data.excluded.join(', '))}</p>`:'';
 if(!data.channels.length)return omitted+html('<p class="report-empty">İki tam haftayı karşılaştırmak için yeterli veri yok.</p>');
 const totals={channel:t(data.excluded.length?'İzlenen kanallar':'Mağaza toplamı'),previous:0,recent:0};
 const products=data.products.map(row=>({...row,...stockPlan(row)}));
 for(const key of ['previous','recent']){
  for(const channel of data.channels){
   if(!amount(channel[key]))throw new Error('Invalid channel units');
   totals[key]+=channel[key];
  }
  if(!amount(totals[key])||totals[key]!==products.reduce((acc,row)=>acc+row[key],0))throw new Error('Inconsistent sales totals');
 }
 const performance=[totals,...data.channels].map(row=>html`<tr><th scope="row">${esc(row.channel)}</th><td>${number(row.previous)}</td><td>${number(row.recent)}</td><td>${esc(diff(row.previous,row.recent))}</td></tr>`).join('');
 const priority=row=>row.days??Infinity;
 products.sort((a,b)=>priority(a)-priority(b)||Math.abs(b.recent-b.previous)-Math.abs(a.recent-a.previous));
 const rows=products.map(row=>html`<tr><td><strong>${esc(row.title)}</strong><small>${esc(row.sku)}</small></td>
  <td>${number(row.previous)}</td><td>${number(row.recent)}</td><td>${esc(t(row.trend))} · ${esc(diff(row.previous,row.recent))}</td>
  <td>${number(row.speed,2)}</td><td>${amount(row.stock)?number(row.stock):'—'}</td>
  <td>${row.days===null?'—':row.days>0&&row.days<0.1?'&lt; 0,1':number(row.days,1)}</td><td><strong>${esc(t(row.status))}</strong></td>
  <td>${row.needed===null?'—':number(row.needed)}</td></tr>`).join('');
 const time=new Date(data.asOf).toLocaleTimeString(currentLocale(),{hour:'2-digit',minute:'2-digit',timeZone:'Europe/Istanbul'});
 const labels={closed:'Stok var, satış kapalı',identity:'İlan eşleşmesi doğrulanamadı',different:'Stok adetleri farklı',idle:'14 günde net satış kaydı yok'};
 const alerts=(data.alerts??[]).filter(row=>Object.hasOwn(labels,row.kind));
 const warnings=alerts.length?html`<details><summary>Stok uyarıları (${number(alerts.length)})</summary>
  <div class="report-table-scroll" tabindex="0"><table><thead><tr><th>Stok kodu</th><th>Pazaryeri</th><th>Uyarı</th></tr></thead><tbody>
  ${alerts.map(row=>html`<tr><td>${esc(row.sku)}</td><td>${esc(row.channel)}</td><td>${esc(t(labels[row.kind]))}</td></tr>`).join('')}
  </tbody></table></div></details>`:'';
 return html`<p class="report-note">İstanbul saati · Önceki hafta ${date(day(14))} – ${date(day(8))} · Son hafta ${date(day(7))} – ${date(day(1))}</p>
  ${warnings}
  ${omitted}<div class="report-table-scroll" tabindex="0"><table><thead><tr><th>Pazaryeri</th><th>Önceki adet</th><th>Son adet</th><th>Değişim</th></tr></thead><tbody>${performance}</tbody></table></div>
  <p class="report-note">Güncel stok · ${date(today)} ${esc(time)}. Satış hızı izlenen kanallardaki son 7 günün günlük ortalamasıdır. En fazla 7 günlük stok kritik sayılır. Öneri 14 günlük ihtiyacı tamamlar. Beklenen teslimatlar hesaba katılmaz. Doğrulanamayan stok için öneri verilmez.</p>
  ${rows?html`<div class="report-table-scroll" tabindex="0"><table><thead><tr><th>Ürün / stok kodu</th><th>Önceki adet</th><th>Son adet</th><th>Eğilim</th><th>Adet / gün</th><th>Güncel stok</th><th>Kalan gün</th><th>Durum</th><th>Önerilen ek adet</th></tr></thead><tbody>${rows}</tbody></table></div>`:html('<p class="report-empty">Karşılaştırılacak satış bulunamadı.</p>')}`;
}

export function bindStockInsights(root,state,current,read=api){
 const token=workspaceToken(state);
 let pending=null,markup='',expires=0,panel=null,refresh=null;
 function invalidate(){
  pending?.abort();pending=null;markup='';expires=0;
 }
 function detach(){
  if(panel)panel.ontoggle=null;
  panel=null;refresh=null;
  pending?.abort();pending=null;
 }
 if(typeof window!=='undefined'&&root.ownerDocument?.body){
  const unsubscribe=watchStockChanges(token.company,()=>{
   invalidate();
   if(panel?.open)void refresh?.();
   else if(panel)paintContent(panel.querySelector('[data-stock-results]'),'');
  });
  const observer=new MutationObserver(()=>{
   if(!root.isConnected){
    unsubscribe();observer.disconnect();detach();invalidate();
   }else if(panel&&!panel.isConnected)detach();
  });
  observer.observe(root.ownerDocument.body,{childList:true,subtree:true});
 }
 return function sync(report,expanded){
  const target=root.querySelector('[data-stock-insights]');
  if(panel!==target)detach();
  if(!target||!sameWorkspace(state,token)||!stockInsightsAllowed(state,report)){
   detach();invalidate();target?.remove();return;
  }
  panel=target;
  const active=()=>panel===target&&current()&&sameWorkspace(state,token)&&stockInsightsAllowed(state,report)&&target.isConnected&&target.open;
  const host=panel.querySelector('[data-stock-results]');
  const update=async()=>{
   if(!active()){if(pending?.target===target){pending.abort();pending=null;}return;}
   if(expires>Date.now()&&markup){paintContent(host,markup);return;}
   if(pending?.target===panel)return;
   pending?.abort();
   const controller=new AbortController();
   pending={target:panel,controller,abort:()=>controller.abort()};
   if(!host.firstChild)paintContent(host,html('<p class="report-note">Satış ve stok verileri hazırlanıyor…</p>'));
   try{
    const data=await read('/analytics/report?'+new URLSearchParams({company:token.company,stockInsights:1}),'GET',undefined,{signal:controller.signal});
    if(controller.signal.aborted||!active())return;
    markup=stockFigures(data,token.company);expires=Date.now()+180000;
    const alertsOpen=host.querySelector?.('details')?.open;
    paintContent(host,markup);
    const alerts=host.querySelector?.('details');
    if(alerts&&alertsOpen)alerts.open=true;
   }catch{
    if(!controller.signal.aborted&&active()){
     markup='';paintContent(host,html('<p class="report-warning">Satış ve stok verileri doğrulanamadı. Bölümü tekrar açarak yenileyebilirsiniz.</p>'));
    }
   }finally{if(pending?.controller===controller)pending=null;}
  };
  refresh=panel.ontoggle=update;
  if(expanded)panel.open=true;
  void update();
 };
}

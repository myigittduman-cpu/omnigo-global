import {brandTurnover} from './brand-turnover.js';
import {salesTurnoverVisible,salesPolicyActive,withSalesPolicyAccess} from './sales-turnover.js';
import {loadingState} from './content-state.js';
import {documentOutputActions} from './document-output-actions.js';
import {t as i18nT,text as i18nText,html as i18nHtml} from './i18n.js';
import {currentLocale} from './i18n.js';
import {esc,date,now,platform} from './ui.js';
import {salesChart,chartColors} from './report-chart.js';
import {reportProducts} from './report-products.js';
import {marketplaceVisible} from './marketplace-visibility.js';
import {analysisMeasures,formatSalesMeasure,visibleSalesBreakdown,policyMarketplaceRows,analysisCoverageNote,unifiedAnalysis} from './analysis-metrics.js';
import {analysisPeriodButtons,analysisPeriodRange} from './analysis-periods.js';
import {manualSalesReport} from './manual-sales-view.js';
import {insightSection} from './report-stock-insights.js';
import {calendarToday,shiftCalendarDay} from './calendar-date.js';
import {customerCan} from './customer-access.js';
import {webOrdersEntry} from './vizyona-web-orders.js';
import {webChannel} from './marketplace-branding.js';
const excludedWeb='Seçili dönemin web siparişleri pazaryeri toplamlarına dahil değildir.';

export function syncAnalysisWebSummary(root,state,report){
 const note=root.querySelector('[data-web-exclusion]');
 if(!note)return;
 const web=webChannel(state.data.company);
 const included=web&&report?.series?.some(item=>item.channel===web.label);
 const unified=included&&unifiedAnalysis(report);
 const legacy=included&&report.closingBreakdown===true&&!unified;
 const pending=report===undefined;
 note.hidden=pending||Boolean(legacy);
 note.textContent=i18nT(unified?'Web siparişleri bu raporun kapsamındadır.':excludedWeb);
 const amount=root.querySelector('[data-vizyona-web-orders] [data-web-period], [data-fiesta-web-orders] [data-web-period]');
 if(amount)amount.hidden=Boolean(pending||unified||legacy||state.data.tableSensitiveVisibility?.analytics?.turnover===false);
}

export function analysisShell(state){
 const key=state.company+':'+state.month,today=now(),publicDemo=state.data.publicDemo===true;
 if(state.reportFilters?.key!==key){
  const period=publicDemo?'history':'current';
  state.reportFilters={key,period,...analysisPeriodRange(period,today,state.data?.marketplaceSales?.historyStart),channel:'all',hidden:[]};
 }
 const f=state.reportFilters;
 if(f.from>today||f.period>today.slice(0,7)&&/^\d{4}-\d{2}$/.test(f.period))f.period='current';
 if(f.to>today)f.to=today;
 Object.assign(f,analysisPeriodRange(f.period,today,state.data?.marketplaceSales?.historyStart));
 const shopify=state.view==='shopify';
 const web=state.view==='analytics'?webOrdersEntry(state):'';
 const channel=web?webChannel(state.data.company):null;
 if(shopify)f.channel='Shopify';
 const showMap=f.viewMode==='map'||(!f.viewMode&&!publicDemo&&!shopify);
 if(!marketplaceVisible(f.channel)||(!shopify&&!state.data.channels.some(c=>c.name===f.channel)))f.channel='all';
 return i18nHtml`<section class="reporting" data-reporting="analytics"><form class="report-filter"><label>Başlangıç tarihi<input type="date" max="${today}" name="from" value="${f.from}" required></label><label>Bitiş tarihi<input type="date" max="${today}" name="to" value="${f.to}" required></label><label>Pazaryeri<select name="channel">${shopify?'':i18nHtml('<option value="all">Tüm pazaryerleri</option>')}${state.data.channels.map(c=>i18nHtml`<option ${f.channel===c.name?'selected':''} value="${esc(c.name)}">${esc(c.name)}</option>`).join('')}${channel?i18nHtml`<option value="${esc(channel.id)}">${esc(channel.label)}</option>`:''}</select></label><button class="btn primary" type="submit">Filtrele</button></form>
 <div class="analysis-view-controls">
 <nav class="analysis-period" aria-label="Rapor dönemleri">${analysisPeriodButtons(f.period,today)}</nav>
 <div class="analysis-view-picker" role="group" aria-label="Satış raporu görünümü">
  <button class="btn" type="button" data-analysis-view="summary" aria-pressed="${!showMap}">Satış analizi</button>
  <button class="btn" type="button" data-analysis-view="map" aria-pressed="${showMap}">Satış haritası</button>
 </div>
 </div>
 ${web?i18nHtml`<div class="toolbar">${web}<span class="form-help" data-web-exclusion hidden>${i18nT(excludedWeb)}</span></div>`:''}
 <div class="report-result" aria-live="polite" ${showMap?'hidden':''}>${loadingState('Rapor hazırlanıyor…')}</div>
 <div data-sales-map-root ${showMap?'':'hidden'}></div></section>`;
}
export function comparisonLabel(current,previous){
 if(previous==null||current==null)return i18nT('Karşılaştırma verisi yok');
 if(previous===0)return current===0?i18nT('Değişim yok'):i18nT('Önceki dönem sıfır; yüzde hesaplanmaz');
 const change=(current-previous)/Math.abs(previous)*100;
 return i18nText`${change>0?'+':''}${new Intl.NumberFormat(currentLocale(),{maximumFractionDigits:1}).format(change)}% · önceki döneme göre`;
}
export function dailyManagerAllowed(state){
 return state?.view==='analytics'&&state.user?.role==='admin'&&!state.demo&&!state.data?.publicDemo&&
  Number(state.company)>0&&Number(state.data?.company?.id)===Number(state.company)&&customerCan(state,'analytics');
}

export function managerRange(today=calendarToday()){
 return {from:shiftCalendarDay(today,-2),to:shiftCalendarDay(today,-1),channel:'all'};
}

// Never treat missing orders or incomplete source days as verified zero sales.
export function dailyManagerFigures(state,report,range=managerRange()){
 if(!dailyManagerAllowed(state)||Number(report?.company?.id)!==Number(state.company)||report.channel!=='all'||
  !(report.from<=range.from&&report.to>=range.to)||!Array.isArray(report.series))return '';
 const amounts=salesTurnoverVisible(state.data)&&salesTurnoverVisible(report);
 const days=[range.from,range.to];
 const rows=report.series.map(series=>{
  const values=days.map(key=>{
   const matches=series.days?.filter(day=>day.date===key)??[];
   const day=matches.length===1?matches[0]:null;
   if(!series.available||!day||day.partial||day.coverageLimited)return null;
   const values=analysisMeasures(day);
   if(Object.hasOwn(day,'policyRevenueCents'))return {...values,turnover:values.policyRevenue};
   return day.closingBreakdown===true?{...values,turnover:values.afterReturns}:values;
  });
  return {name:series.channel,values};
 });
 const complete=rows.length>0&&rows.length===report.selectedChannels&&new Set(rows.map(row=>row.name)).size===rows.length;
 const sum=(index,field)=>{
  if(!complete||!rows.every(row=>Number.isSafeInteger(row.values[index]?.[field])))return null;
  const total=rows.reduce((sum,row)=>sum+row.values[index][field],0);
  return Number.isSafeInteger(total)?total:null;
 };
 const totals=days.map((_,index)=>({orders:sum(index,'orders'),turnover:sum(index,'turnover')}));
 const partial=totals.some(day=>day.orders===null||amounts&&day.turnover===null);
 const cells=([previous,current],field,monetary)=>{
  const before=previous?.[field]??null,after=current?.[field]??null;
  const falling=monetary&&before!==null&&after!==null&&after<before;
  const delta=after===null||before===null?'—':comparisonLabel(after,before);
  return i18nHtml`<td>${formatSalesMeasure(before,monetary)}</td><td>${formatSalesMeasure(after,monetary)}</td><td>${falling?i18nHtml('<strong>Ciro düşüşü</strong><br>'):''}${esc(delta)}</td>`;
 };
 const line=({name,values})=>i18nHtml`<tr><th scope="row">${esc(name)}</th>${cells(values,'orders',false)}${amounts?cells(values,'turnover',true):''}</tr>`;
 const rangeLabel=days.map(date).join(' → ');
 return i18nHtml`<p class="report-note">${esc(state.data.company.name)} · ${esc(rangeLabel)} · İstanbul saati · Tüm pazaryerleri</p>
 ${partial?i18nHtml('<p class="report-warning">Eksik veya kısmi günler karşılaştırmaya alınmadı. Doğrulanamayan toplamlar gösterilmiyor.</p>'):''}
 <div class="report-table-scroll" tabindex="0"><table><thead><tr><th scope="col">Pazaryeri</th><th>Sipariş · ${date(range.from)}</th><th>Sipariş · ${date(range.to)}</th><th>Sipariş değişimi</th>${amounts?i18nHtml`<th>Ciro · ${date(range.from)}</th><th>Ciro · ${date(range.to)}</th><th>Ciro değişimi</th>`:''}</tr></thead>
 <tbody>${line({name:i18nT('Mağaza toplamı'),values:totals})}${rows.map(line).join('')}</tbody></table></div>`;
}

export function analysisOutputActions(){
 return i18nHtml`<div class="report-downloads">${documentOutputActions({
  excel:{attr:'data-export',value:'xlsx'},pdf:{attr:'data-export',value:'pdf'},share:{attr:'data-report-share'},print:{attr:'data-report-print'},
 })}</div>`;
}
function marketplaceTable(report,fields,totals){
 const rows=policyMarketplaceRows(report);
 if(!rows.length)return '';
 const cells=values=>fields.map(([key,label,amount])=>i18nHtml`<td data-label="${i18nT(label)}" class="${key==='policyRevenue'?'monthly-net':''}">${formatSalesMeasure(values[key],amount)}</td>`).join('');
 return i18nHtml`<section class="report-panel monthly-sales" data-policy-markets>
 <div class="report-section-title"><h2>Pazaryeri satışları</h2></div>
 <div class="report-table-scroll" tabindex="0"><table>
 <thead><tr><th scope="col">Pazaryeri</th>${fields.map(([,label])=>i18nHtml`<th scope="col">${i18nT(label)}</th>`).join('')}</tr></thead>
 <tbody>${rows.map(({channel,values})=>i18nHtml`<tr><th scope="row">${platform(channel)}</th>${cells(values)}</tr>`).join('')}</tbody>
 <tfoot><tr><th scope="row">Toplam</th>${cells(totals)}</tr></tfoot></table></div></section>`;
}
export function analysisResult(report,hidden=[],state=null){
 const policy=salesPolicyActive(report);
 report=withSalesPolicyAccess(report,state);
 const amounts=salesTurnoverVisible(report);
 const sales=state&&state.view!=='shopify'?manualSalesReport(state,report):null;
 const values=analysisMeasures(report.totals,report.refundsVerified);
 const fields=sales?[
  ['turnover','Toplam ciro',true],['combined','İade / iptal',true],['afterReturns','İptal/iade sonrası ciro',true],['orders','Toplam sipariş',false],
 ]:visibleSalesBreakdown(report);
 if(sales){
  values.turnover=sales.turnover;
  values.afterReturns=sales.afterCancellations;
  values.combined=sales.deductions;
 }
 const chart=amounts?i18nHtml`<section class="report-panel analysis-chart" aria-labelledby="analysis-chart-title"><div class="report-section-title"><h2 id="analysis-chart-title">Satış grafiği</h2><span>${i18nT('Günlük ciro')}</span></div><div class="chart-legend">${report.series.map((s,i)=>i18nHtml`<label><input type="checkbox" data-chart-channel="${esc(s.channel)}" ${hidden.includes(s.channel)?'':'checked'} ${s.available?'':'disabled'}><span class="chart-dot color-${i%chartColors.length}"></span>${esc(s.channel)}${s.available?'':' · veri yok'}</label>`).join('')}</div><div data-chart>${salesChart(report.series,hidden)}</div></section>`:'';
 const summary=i18nHtml`<div class="report-metrics analysis-metrics" data-analysis-amounts="${amounts}">${fields.map(([key,label,monetary])=>i18nHtml`<article><div class="analysis-metric-value"><span>${i18nT(label)}</span><strong>${formatSalesMeasure(values[key],monetary)}</strong></div></article>`).join('')}</div>`+
  (policy?marketplaceTable(report,fields,values):'');
 const notes=report.notes.filter(note=>!note.endsWith(': seçilen dönemin tamamı henüz aktarılmadı.'));
 const coverage=analysisCoverageNote(report);
 const range=report.from===state?.data?.marketplaceSales?.historyStart&&report.to===now()?'':i18nHtml`<p class="report-note">Seçili dönem ${date(report.from)} – ${date(report.to)}</p>`;
 const distribution=sales?i18nHtml`<section class="report-panel monthly-sales"><div class="report-section-title"><h2>Pazaryeri satışları</h2></div>${sales.table}</section>`:'';
 const daily=dailyManagerAllowed(state)?i18nHtml('<details class="report-panel" data-manager-summary><summary><strong>Günlük yönetici raporu</strong> · Son iki tam gün</summary><div data-manager-figures aria-live="polite"></div></details>'):'';
 return i18nHtml`${range}${coverage?i18nHtml`<p class="report-note">${i18nT(coverage)}</p>`:''}<p class="report-export-status" role="status"></p>${summary}${daily}${insightSection(state,report)}${brandTurnover(report,state)}${distribution}${notes.map(n=>i18nHtml`<p class="report-warning">${esc(n)}</p>`).join('')}<section class="report-panel report-products" data-report-products>${reportProducts(report.products,{report})}</section>${chart}`;
}


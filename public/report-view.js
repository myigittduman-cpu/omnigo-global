import {salesTurnoverVisible} from './sales-turnover.js';
import {loadingState} from './content-state.js';
import {documentOutputActions} from './document-output-actions.js';
import {t as i18nT,text as i18nText,html as i18nHtml} from './i18n.js';
import {currentLocale} from './i18n.js';
import {esc,date,now} from './ui.js';
import {salesChart,chartColors} from './report-chart.js';
import {reportProducts} from './report-products.js';
import {marketplaceVisible} from './marketplace-visibility.js';
import {analysisMeasures,formatSalesMeasure,visibleSalesBreakdown} from './analysis-metrics.js';
import {analysisPeriodButtons,analysisPeriodRange} from './analysis-periods.js';
import {manualSalesReport} from './manual-sales-view.js';
export function analysisShell(state){
 const key=state.company+':'+state.month,today=now(),publicDemo=state.data.publicDemo===true;
 if(state.reportFilters?.key!==key){
  const period=publicDemo?'history':'current';
  state.reportFilters={key,period,...analysisPeriodRange(period,today,state.data?.marketplaceSales?.historyStart),channel:'all',hidden:[]};
 }
 const f=state.reportFilters;
 Object.assign(f,analysisPeriodRange(f.period,today,state.data?.marketplaceSales?.historyStart));
 const shopify=state.view==='shopify';
 if(shopify)f.channel='Shopify';
 const showMap=f.viewMode==='map'||(!f.viewMode&&!publicDemo&&!shopify);
 if(!marketplaceVisible(f.channel))f.channel='all';
 return i18nHtml`<section class="reporting" data-reporting="analytics"><form class="report-filter"><label>Başlangıç tarihi<input type="date" name="from" value="${f.from}" required></label><label>Bitiş tarihi<input type="date" name="to" value="${f.to}" required></label><label>Pazaryeri<select name="channel">${shopify?'':i18nHtml('<option value="all">Tüm pazaryerleri</option>')}${state.data.channels.map(c=>i18nHtml`<option ${f.channel===c.name?'selected':''} value="${esc(c.name)}">${esc(c.name)}</option>`).join('')}</select></label><button class="btn primary" type="submit">Filtrele</button></form>
 <div class="analysis-view-controls">
 <nav class="analysis-period" aria-label="Rapor dönemleri">${analysisPeriodButtons(f.period,today)}</nav>
 <div class="analysis-view-picker" role="group" aria-label="Satış raporu görünümü">
  <button class="btn" type="button" data-analysis-view="summary" aria-pressed="${!showMap}">Satış analizi</button>
  <button class="btn" type="button" data-analysis-view="map" aria-pressed="${showMap}">Satış haritası</button>
 </div>
 </div>
 <div class="report-result" aria-live="polite" ${showMap?'hidden':''}>${loadingState('Rapor hazırlanıyor…')}</div>
 <div data-sales-map-root ${showMap?'':'hidden'}></div></section>`;
}
export function comparisonLabel(current,previous){
 if(previous==null||current==null)return i18nT('Karşılaştırma verisi yok');
 if(previous===0)return current===0?i18nT('Değişim yok'):i18nT('Önceki dönem sıfır; yüzde hesaplanmaz');
 const change=(current-previous)/Math.abs(previous)*100;
 return i18nText`${change>0?'+':''}${new Intl.NumberFormat(currentLocale(),{maximumFractionDigits:1}).format(change)}% · önceki döneme göre`;
}
export function analysisOutputActions(){
 return i18nHtml`<div class="report-downloads">${documentOutputActions({
  excel:{attr:'data-export',value:'xlsx'},pdf:{attr:'data-export',value:'pdf'},share:{attr:'data-report-share'},print:{attr:'data-report-print'},
 })}</div>`;
}
export function analysisResult(report,hidden=[],state=null){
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
 const summary=i18nHtml`<div class="report-metrics analysis-metrics" data-analysis-amounts="${amounts}">${fields.map(([key,label,monetary])=>i18nHtml`<article><div class="analysis-metric-value"><span>${i18nT(label)}</span><strong>${formatSalesMeasure(values[key],monetary)}</strong></div></article>`).join('')}</div>`;
 const notes=report.notes.filter(note=>!note.endsWith(': seçilen dönemin tamamı henüz aktarılmadı.'));
 const incomplete=report.series.some(series=>series.days.some(day=>day.coverageLimited));
 const range=report.from===state?.data?.marketplaceSales?.historyStart&&report.to===now()?'':i18nHtml`<p class="report-note">Seçili dönem ${date(report.from)} – ${date(report.to)}</p>`;
 const distribution=sales?i18nHtml`<section class="report-panel monthly-sales"><div class="report-section-title"><h2>Pazaryeri satışları</h2></div>${sales.table}</section>`:'';
 return i18nHtml`${range}${incomplete?i18nHtml('<p class="report-note">Toplamlar doğrulanmış kayıtları içerir.</p>'):''}<p class="report-export-status" role="status"></p>${summary}${distribution}${notes.map(n=>i18nHtml`<p class="report-warning">${esc(n)}</p>`).join('')}<section class="report-panel report-products" data-report-products>${reportProducts(report.products,{report})}</section>${chart}`;
}


import {currentLocale,html,t,text} from './i18n.js';
import {date,esc} from './ui.js';
import {manualSalesTotals} from './manual-sales-view.js';
import {analysisMeasures,formatSalesMeasure,visibleSalesBreakdown} from './analysis-metrics.js';

const periods=[['month','Bu Ay'],['previousMonth','Geçen Ay']];
const month=value=>new Intl.DateTimeFormat(currentLocale(),{
 month:'long',year:'numeric',timeZone:'Europe/Istanbul'
}).format(new Date(value+'T12:00:00+03:00'));

export function periodChange(current,previous){
 if(!Number.isSafeInteger(current)||!Number.isSafeInteger(previous)||previous<=0)return '';
 const ratio=(current-previous)/previous;
 const label=new Intl.NumberFormat(currentLocale(),{style:'percent',signDisplay:'exceptZero',maximumFractionDigits:1}).format(ratio);
 return html`<small class="period-change ${ratio<0?'period-change-down':ratio>0?'period-change-up':''}" title="${t('Geçen aya göre')}" aria-label="${text`Geçen aya göre ${label}`}">${label}</small>`;
}

export function overviewMeasureBar(value,other){
 if(!Number.isSafeInteger(value)||!Number.isSafeInteger(other)||value<0||other<0)return '';
 const maximum=Math.max(value,other);
 const width=maximum?Math.round(value/maximum*1000)/10:0;
 return html`<progress class="overview-measure-track" aria-hidden="true" max="100" value="${width}"></progress>`;
}

function coverageNote(period,fields){
 const missing=period.missingChannels||{};
 const visible=new Set(fields.map(([key])=>key));
 const lines=[];
 const add=(label,names)=>{if(names?.length)lines.push(esc(label+' · '+names.join(', ')))};
 if(visible.has('turnover'))add('Cirosu eksik',missing.turnover);
 if(visible.has('cancellationAmount')||visible.has('customerCancellationAmount'))add('İptal tutarı eksik',missing.cancelledTurnover);
 if(visible.has('returnAmount'))add('İadesi doğrulanamadı',missing.returns);
 add('Dönemin bir kısmı aktarıldı',missing.coverage);
 if(!lines.length)return period.partial?html`<p class="sales-period-coverage">Kısmi aktarım · Mevcut kayıtlar</p>`:'';
 return html`<div class="sales-period-coverage"><strong>Kısmi aktarım · Yalnız doğrulanmış tutarlar</strong><br>${lines.join('<br>')}</div>`;
}

export function salesPeriodMetrics(metrics,state){
 const details=Object.fromEntries(periods.filter(([key])=>metrics[key]).map(([key])=>{
  const period=metrics[key],manual=state?manualSalesTotals(state,period):null;
  const measures=analysisMeasures(period,period.refundsVerified);
  if(manual?.open){
   measures.turnover=manual.turnover;
   measures.afterReturns=manual.afterCancellations;
   measures.combined=manual.deductions;
  }
  return [key,{manual,measures}];
 }));
 return html`<section class="sales-period-metrics" aria-label="Dönemlere göre satış özeti">${periods.filter(([key])=>metrics[key]).map(([key,label])=>{
  const period=metrics[key];
  const report=state?.data||{};
  const {manual,measures:current}=details[key];
  const other=details[key==='month'?'previousMonth':'month'];
  const fields=manual?.open?[
   ['turnover','Toplam ciro',true],['combined','İade / iptal',true],['afterReturns','İptal/iade sonrası ciro',true],['orders','Toplam sipariş',false],
  ]:visibleSalesBreakdown(report,{period});
  const previous=key==='month'&&!period.partial&&!metrics.previousMonth?.partial?metrics.previousMonth:null;
  const prior=analysisMeasures(previous,previous?.refundsVerified);
  return html`<article class="panel sales-period-card overview-period-visual" data-current-period="${key==='month'}">
   <header><h3>${t(label)}</h3><span>${date(period.from)} – ${date(period.to)}</span></header>
   <dl>${fields.map(([field,name,amount])=>html`<div><dt>${t(name)}</dt><dd>${formatSalesMeasure(current[field],amount)}${manual?.open?'':periodChange(current[field],prior[field])}${Boolean(manual?.open)===Boolean(other?.manual?.open)?overviewMeasureBar(current[field],other?.measures[field]):''}</dd></div>`).join('')}</dl>
   ${period.coverageFrom?html`<p class="sales-period-coverage">Aktarım başlangıcı · ${month(period.coverageFrom)}</p>`:''}
   ${manual?.open?'':coverageNote(period,fields)}
  </article>`;
 }).join('')}</section>`;
}

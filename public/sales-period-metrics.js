import {currentLocale,html,t,text} from './i18n.js';
import {date} from './ui.js';
import {manualSalesTotals} from './manual-sales-view.js';
import {analysisMeasures,formatSalesMeasure,visibleSalesBreakdown} from './analysis-metrics.js';

const periods=[['month','Bu Ay'],['previousMonth','Geçen Ay']];
const month=value=>new Intl.DateTimeFormat(currentLocale(),{
 month:'long',year:'numeric',timeZone:'Europe/Istanbul'
}).format(new Date(value+'T12:00:00+03:00'));

export function currentMonthCardBorder(period){
 return period==='month'?'<svg class="current-month-card-border" aria-hidden="true" focusable="false"><rect width="100%" height="100%" pathLength="100" rx="6"></rect></svg>':'';
}

export function periodChange(current,previous){
 if(!Number.isSafeInteger(current)||!Number.isSafeInteger(previous)||previous<=0)return '';
 const ratio=(current-previous)/previous;
 const label=new Intl.NumberFormat(currentLocale(),{style:'percent',signDisplay:'exceptZero',maximumFractionDigits:1}).format(ratio);
 return html`<small class="period-change ${ratio<0?'period-change-down':ratio>0?'period-change-up':''}" title="${t('Geçen aya göre')}" aria-label="${text`Geçen aya göre ${label}`}">${label}</small>`;
}

export function salesPeriodMetrics(metrics,state){
 return html`<section class="sales-period-metrics" aria-label="Dönemlere göre satış özeti">${periods.filter(([key])=>metrics[key]).map(([key,label])=>{
  const period=metrics[key];
  const report=state?.data||{};
  const manual=state?manualSalesTotals(state,period):null;
  const fields=manual?.open?[
   ['turnover','Toplam ciro',true],['combined','İade / iptal',true],['afterReturns','İptal/iade sonrası ciro',true],['orders','Toplam sipariş',false],
  ]:visibleSalesBreakdown(report);
  const previous=key==='month'&&!period.partial&&!metrics.previousMonth?.partial?metrics.previousMonth:null;
  const current=analysisMeasures(period,period.refundsVerified),prior=analysisMeasures(previous,previous?.refundsVerified);
  if(manual?.open){
   current.turnover=manual.turnover;
   current.afterReturns=manual.afterCancellations;
   current.combined=manual.deductions;
  }
  return html`<article class="panel sales-period-card">
   ${currentMonthCardBorder(key)}
   <header><h3>${t(label)}</h3><span>${date(period.from)} – ${date(period.to)}</span></header>
   <dl>${fields.map(([field,name,amount])=>html`<div><dt>${t(name)}</dt><dd>${formatSalesMeasure(current[field],amount)}${manual?.open?'':periodChange(current[field],prior[field])}</dd></div>`).join('')}</dl>
   ${period.coverageFrom?html`<p class="sales-period-coverage">Aktarım başlangıcı · ${month(period.coverageFrom)}</p>`:''}
   ${period.partial?html`<p class="sales-period-coverage">Kısmi aktarım · Mevcut kayıtlar</p>`:''}
  </article>`;
 }).join('')}</section>`;
}

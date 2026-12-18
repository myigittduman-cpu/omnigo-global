import {currentLocale,html,t,text} from './i18n.js';
import {date,money} from './ui.js';
import {manualSalesTotals} from './manual-sales-view.js';

const periods=[['month','Bu Ay'],['previousMonth','Geçen Ay']];
const fields=[
 ['turnoverCents','Toplam ciro',money],
 ['returnCents','Toplam iade',money],
 ['orders','Toplam sipariş',value=>value.toLocaleString(currentLocale())],
 ['averageCents','Sipariş başına satış',money]
];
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
  const detailed=state?.data?.detailedTurnover&&period.from>='2026-12-01';
  const visibleFields=detailed?[fields[0],['salesTurnoverCents','İptal sonrası ciro',money],fields[1],
   ['afterReturnsCents','İade sonrası ciro',money],...fields.slice(2)]:fields;
  const value=(row,field)=>field==='afterReturnsCents'?
   Number.isSafeInteger(row?.salesTurnoverCents)&&Number.isSafeInteger(row?.returnCents)?row.salesTurnoverCents-row.returnCents:null:row?.[field];
  const manual=state?manualSalesTotals(state,period):null;
  const previous=key==='month'&&!period.partial&&!metrics.previousMonth?.partial?metrics.previousMonth:null;
  return html`<article class="panel sales-period-card">
   ${currentMonthCardBorder(key)}
   <header><h3>${t(label)}</h3><span>${date(period.from)} – ${date(period.to)}</span></header>
   <dl>${(manual?.open?fields.map(([field,label,format])=>[field,field==='returnCents'?'İade / iptal':label,format]).filter(([field])=>field!=='averageCents'):visibleFields).map(([field,name,format])=>html`<div><dt>${t(name)}</dt><dd>${manual?.open&&field==='turnoverCents'?money(manual.turnover):manual?.open&&field==='returnCents'?money(manual.deductions):value(period,field)==null?'—':format(value(period,field))}${manual?.open?'':periodChange(value(period,field),value(previous,field))}</dd></div>`).join('')}</dl>
   ${period.coverageFrom?html`<p class="sales-period-coverage">Aktarım başlangıcı · ${month(period.coverageFrom)}</p>`:''}
   ${period.partial?html`<p class="sales-period-coverage">Kısmi aktarım · Mevcut kayıtlar</p>`:''}
  </article>`;
 }).join('')}</section>`;
}

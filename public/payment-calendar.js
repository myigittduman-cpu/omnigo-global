import {loadingState} from './content-state.js';
import {paymentRangeGrid} from './payment-range-grid.js';
import {html as i18nHtml} from './i18n.js';
import {esc,money,platform} from './ui.js';
import {paymentRecords} from './payment-records.js';
import {paymentCalendarEvents} from './payment-calendar-events.js';
import {paymentSummaryCards} from './payment-summary-cards.js';
import {awaitingPayments} from './received-payments-data.js';
import {webChannel,marketplaceLogo} from './marketplace-branding.js';
import {paymentMarketplaceFilter} from './payment-marketplace-filter.js';
import {upcomingPayments} from './upcoming-payments.js';
import {currentPaymentForecast} from './upcoming-payment-model.js';
import {payoutSourceWarning} from './payout-source-warning.js';
export {paymentLabel} from './payment-records.js';
function confirmationNotice(report){
 const rows=awaitingPayments(report);
 if(!rows.length)return '';
 return i18nHtml`<section class="report-panel" data-confirmation-notice>
  <div class="report-section-title"><h2>Teyit bekliyor</h2>
   <button class="btn" type="button" data-awaiting-payments>Detaylar (${rows.length})</button></div>
  <p class="report-note">Ödeme tarihi geçen ve Omnigo yöneticisinin banka teyidini bekleyen hakedişler. Önceki dönemler dahildir.</p>
  <strong>${money(rows.reduce((sum,item)=>sum+item.amountCents,0))}</strong>
 </section>`;
}
function marketplacePaidOrders(data){
 if(!data?.items?.length)return '';
 const days=new Map();
 for(const row of data.items)days.set(row.expectedDate,(days.get(row.expectedDate)||0)+row.netCents);
 return i18nHtml`<section class="report-panel"><div class="report-section-title"><h2>Pazaryeri ödeme emirleri</h2></div>
 <p class="report-note">Trendyol’un ödendi olarak bildirdiği tutarlar. Banka tahsilatı ayrıca doğrulanır.</p>
 <div class="table-wrap"><table><thead><tr><th>Pazaryeri</th><th>Ödeme tarihi</th><th>Tutar</th></tr></thead><tbody>
 ${[...days].sort(([a],[b])=>b.localeCompare(a)).map(([day,cents])=>i18nHtml`<tr><th scope="row">${platform('Trendyol')}</th><td><time datetime="${esc(day)}">${esc(day.split('-').reverse().join('.'))}</time></td><td>${money(cents)}</td></tr>`).join('')}
 </tbody></table></div></section>`;
}
function orderEstimates(report){
 const totals=new Map();
 for(const row of report.marketplaceFinancials??[]){
  if(!['all',row.channel].includes(report.channel)||row.date<report.from||row.date>report.to)continue;
  if(!Number.isSafeInteger(row.amountCents)||row.amountCents<0)continue;
  if(!(row.channel==='idefix'&&row.estimateBasis==='earningAmount')&&
     !(row.channel==='Çiçeksepeti'&&row.estimateBasis==='allowanceRate'))continue;
  totals.set(row.channel,(totals.get(row.channel)??0)+row.amountCents);
 }
 if(!totals.size)return '';
 const date=value=>esc(value.split('-').reverse().join('.'));
 return i18nHtml`<section class="report-panel" data-order-estimates>
 <div class="report-section-title"><h2>Sipariş bazlı hakediş tahmini</h2></div>
 <p class="report-note">${date(report.from)} – ${date(report.to)} arasında verilen siparişler. Ödenmiş tutarlar da bulunabilir. Bu tutarlar ödeme takvimine ve bekleyen bakiyeye eklenmez.</p>
 <div class="table-wrap"><table><thead><tr><th>Pazaryeri</th><th>Hesaplama</th><th>Tutar</th></tr></thead><tbody>
 ${[...totals].map(([name,value])=>i18nHtml`<tr><th scope="row">${platform(name)}</th><td>${name==='idefix'?'API’nin bildirdiği sipariş kazancı':'Oranı bilinen, teslim edilmiş indirimsiz ürünler. Ek kesintiler hariç.'}</td><td>${money(value)}</td></tr>`)}
 </tbody></table></div></section>`;
}
function marketplaceFinancials(rows){
 if(!rows?.length)return '';
 return i18nHtml`<section class="report-panel"><div class="report-section-title"><h2>Pazaryeri finans kayıtları</h2></div>
 <div class="table-wrap"><table><thead><tr><th>Pazaryeri</th><th>Tarih</th><th>Durum</th><th>Tutar</th></tr></thead><tbody>
 ${rows.map(row=>i18nHtml`<tr><th scope="row">${platform(row.channel)}</th><td>${esc(row.date?row.date.split('-').reverse().join('.'):'Bildirilmedi')}</td><td>${esc(row.status)}</td><td>${money(row.amountCents)}</td></tr>`).join('')}
 </tbody></table></div></section>`;
}
// Web orders have no settlement feed. Render an empty, read-only projection for
// the selected period without modifying the provider list used by payment forms.
export function paymentCalendarView(report,company,channel){
 const web=webChannel(company);
 if(!web||report.channel==='Shopify'||channel!==web.label)return report;
 const {from,to,periodView,marketplaces,upcoming}=report;
 return {from,to,periodView,marketplaces,channel,items:[],summary:{estimatedCents:0,confirmedCents:0,sentCents:0,receivedCents:0},
  upcoming:upcoming?{today:upcoming.today,items:[],periodItems:[],periods:upcoming.periods?.map(({start,end})=>({start,end}))}:null};
}

export function paymentFilterChannels(report,company){
 const channels=report.marketplaces??[],web=webChannel(company);
 return web&&report.channel!=='Shopify'?[...new Set([...channels,web.label])]:channels;
}

export function webSettlementNotice(company,channel='all'){
 const web=webChannel(company);
 if(web?.id!=='website'||!['all',web.label].includes(channel))return '';
 return i18nHtml`<div class="fiesta-payout-note">
  ${marketplaceLogo(web.label)}
  <div><strong>Fiesta Ankastre</strong><small>Fiesta Web · PayTR</small></div>
  <span>Veri yok · PayTR hakedişleri aktarılmıyor.</span>
 </div>`;
}

export function calendarShell(admin=false,marketplaces=[],company=null,showForecast=admin){
 return i18nHtml`<section class="reporting" data-reporting="payments">
  ${showForecast?upcomingPayments(undefined,'all',marketplaces,company,'',{canManage:admin,canExport:showForecast}):''}
  ${paymentSummaryCards(null,showForecast)}
  <section class="report-panel payment-calendar-panel" aria-busy="true">
   <div class="report-section-title"><h2>Hakediş takvimi</h2></div>
   ${loadingState('Hakediş takvimi hazırlanıyor…')}
  </section></section>`;
}
export function paymentCalendar(report,selected='',admin=false,company=null,upcomingPeriod='',exportSelection){
 const web=webChannel(company),webOnly=web&&report.channel===web.label;
 if(webOnly){
  admin=false;
  report=paymentCalendarView(report,company,report.channel);
 }
 const events=paymentCalendarEvents(report);
 const forecast=currentPaymentForecast(report,upcomingPeriod,exportSelection?.selectedMonths);
 return i18nHtml`${forecast?upcomingPayments(report.upcoming,report.channel,report.marketplaces,company,upcomingPeriod,{...exportSelection,canManage:admin,canExport:!webOnly&&(exportSelection?.canExport??admin),model:forecast}):''}
 ${webOnly?'':paymentSummaryCards(report.summary,forecast)}
 ${confirmationNotice(report)}
 ${marketplacePaidOrders(report.marketplacePaidOrders)}
 ${orderEstimates(report)}
 ${marketplaceFinancials(report.marketplaceFinancials)}
 <section class="report-panel payment-calendar-panel">
  <div class="report-section-title"><h2>Hakediş takvimi</h2><div class="payment-calendar-actions">${paymentMarketplaceFilter({...report,marketplaces:paymentFilterChannels(report,company)})}${admin?i18nHtml('<button class="btn" type="button" data-calendar-payment-selection>Takvim kayıtlarını yönet</button>'):''}</div></div>
  ${forecast?'':webSettlementNotice(company,report.channel)}
  <p class="report-note">${webOnly?i18nHtml`${esc(web.label)} için hakediş bilgisi sağlanmıyor. Tutarlar yalnızca kayıtlı ödemeleri gösterir.`:i18nHtml('Ödeme kaydını görmek için takvimde bir gün seçin.')}</p>
  ${admin?payoutSourceWarning(report.upcoming?.sourceWarnings):''}
  ${webOnly?'<div inert>':''}${paymentRangeGrid(report,selected,events,{canManage:admin})}${webOnly?'</div>':''}
 </section>
 ${report.undatedItems?.length?i18nHtml`<section class="report-panel"><div class="report-section-title"><h2>Tarih belirlenmedi</h2><strong>${money(report.undatedCents)}</strong></div><p class="report-note">Bu ödemeler seçili döneme veya güne atanmaz ve yukarıdaki dönem toplamlarına dahil değildir. Yönetici tarih eklediğinde ilgili güne taşınır.</p>${paymentRecords(report.undatedItems,admin)}</section>`:""}`;
}


import {fiestaSalesChannel,salesChannels} from './vizyona-web-orders.js';
import {marketplaceLogo} from './marketplace-branding.js';
import {refundCoverageNote} from './sales-refund-notice.js';
import {customerSensitiveVisibility} from './customer-sensitive-visibility.js';
import {t,html,currentLocale} from './i18n.js';
import {esc,money,platform} from './ui.js';
import {turnoverDescription,salesTurnoverVisible,salesPolicyActive} from './sales-turnover.js';
import {analysisMeasures,formatSalesMeasure,visibleSalesBreakdown} from './analysis-metrics.js';

export function monthlySales(state,{grossOnly=false}={}){
 const {data,month}=state;
 const visibility=data.tableSensitiveVisibility?.overviewSales||data.sensitiveVisibility||customerSensitiveVisibility(state,{},'overviewSales');
 const policy=salesPolicyActive(data);
 const visible=salesTurnoverVisible(data)&&visibility.turnover!==false;
 const report={...data,role:state.user?.role,sensitiveVisibility:visible?visibility:{...visibility,turnover:false}};
 const fields=visibleSalesBreakdown(report);
 const rows=salesChannels(state).map(channel=>({channel,sale:data.sales.find(s=>s.channel===channel.name&&s.month===month)})).filter(({channel,sale})=>channel.status==='active'||sale);
 const label=data.dateRange?[data.dateRange.from,data.dateRange.to].map(d=>d.split('-').reverse().join('.')).join(' – '):new Date(month+'-01T12:00:00+03:00').toLocaleDateString(currentLocale(),{timeZone:'Europe/Istanbul',month:'long',year:'numeric'});
 const values=rows.map(({sale})=>analysisMeasures(sale,sale?.refundsVerified));
 const primary=policy?fields.find(([key])=>key==='policyRevenue'):data.closingBreakdown===true?fields.find(([key])=>key==='afterReturns')??fields[0]:fields[0];
 const amounts=visible&&Boolean(primary);
 const metric=amounts?primary?.[0]:'turnover';
 const total=amounts&&(!policy||values.length)&&values.every(row=>Number.isSafeInteger(row[metric]))?values.reduce((sum,row)=>sum+row[metric],0):null;
 const note=amounts&&!grossOnly&&!policy?[data.turnoverDisplayBasis==='after_cancellations'?'':t(turnoverDescription(data)),refundCoverageNote(data)].filter(Boolean).join(' '):'';
 const web=fiestaSalesChannel(state);
 const webRow=web?html`<button type="button" class="fiesta-sales-row" data-web-sales-row>
  ${marketplaceLogo(web.label)}
  <span><strong>Fiesta Ankastre</strong><small>Web siparişleri · Pazaryeri toplamına dahil değildir.</small></span>
  <strong data-web-period>—</strong><span aria-hidden="true">→</span>
 </button>`:'';
 const tableRows=rows.map(({channel,sale},index)=>html`<tr><th scope="row">${platform(channel.name)}${sale?'':html`<small>Veri bekleniyor</small>`}</th>${fields.map(([key,name,amount])=>html`<td data-label="${t(name)}" class="${key===metric?'monthly-net':''}">${key===metric?html`<strong>${formatSalesMeasure(values[index][key],amount)}</strong>`:formatSalesMeasure(values[index][key],amount)}</td>`).join('')}</tr>`).join('');
 return html`<section class="panel monthly-sales" aria-labelledby="monthlySalesTitle"><div class="monthly-sales-heading"><div><span class="eyebrow">${esc(label)}</span><h2 id="monthlySalesTitle">Satış dağılımı</h2><p>Seçili dönemin kayıtları · ${rows.length} pazaryeri</p></div>${amounts?html`<div class="monthly-sales-total"><span>${t(primary[1])}</span><strong>${total===null?t('Bekleniyor'):money(total)}</strong></div>`:''}</div><div class="table-scroll"><table><thead><tr><th scope="col">Pazaryeri</th>${fields.map(([,name])=>html`<th scope="col">${t(name)}</th>`).join('')}</tr></thead><tbody>${tableRows}</tbody></table></div>${webRow}${state.user?.role==='admin'?html`<div class="monthly-sales-actions"><button class="btn secondary" data-add="sales">Satış özeti ekle</button></div>`:''}${note?html`<p class="panel-note">${esc(note)}</p>`:''}</section>`;
}

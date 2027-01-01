import {totalTurnoverLabel} from './sales-turnover.js';
import {esc} from './ui.js';
import {formatSalesMeasure} from './analysis-metrics.js';
import {t} from './i18n.js';
import {api} from './api.js';
import {bindClosingRefresh} from './month-closing-refresh.js';
import {workspaceToken,sameWorkspace} from './workspace-context.js';
import {salesWithManualDetail,bindManualSales} from './manual-sales-view.js';
const labels={turnoverCents:'Toplam ciro',cancelledTurnoverCents:'İptal tutarı',returnCents:'İade tutarı',afterReturnsCents:'İptal/iade sonrası ciro',orders:'Toplam sipariş',cancelledOrders:'İptal edilen sipariş',returnedOrders:'İade edilen sipariş',salesTurnoverCents:'Ciro',salesOrders:'Sipariş sayısı'};
export function closingShell(){
 return '<section class="panel monthly-closing"><div class="panel-heading"><h2>Ay Kapanışı</h2><form class="monthly-closing-filter" data-closing-form><label>Rapor ayı<input type="month" data-closing-month required aria-label="Rapor ayı"></label><button class="btn" type="submit">Raporu getir</button></form></div><div data-closing-result aria-live="polite"></div></section>';
}
export function closingResult(data){
 if(data.salesPolicy===true&&data.month>='2027-01')return customerClosingResult(data);
 const fields=(data.fields||[]).filter(f=>Object.hasOwn(labels,f)&&(!data.vizyonaClient||['turnoverCents','orders'].includes(f)));
 const cell=(row,f)=>formatSalesMeasure(row[f],f.endsWith('Cents'));
 return '<p class="panel-note">'+esc(data.from)+' – '+esc(data.to)+(data.inProgress?' · Devam eden ay':' · Ay kapanışı')+'</p>'+(data.partial?'<p class="sales-warning">Bazı pazaryerlerinde tarih kapsamı eksik veya aktarım bekleniyor. Toplam, yalnız aktarılmış verileri içerir; eksik kayıtlar sıfır kabul edilmez.</p>':'')+'<div class="table-scroll"><table class="corporate-table monthly-closing-table"><thead><tr><th>Pazaryeri</th>'+fields.map(f=>'<th class="numeric">'+esc(t(data.vizyonaClient&&f==='turnoverCents'?totalTurnoverLabel():labels[f]))+'</th>').join('')+'<th>Veri durumu</th></tr></thead><tbody>'+data.rows.map(row=>'<tr><td>'+esc(row.channel)+'</td>'+fields.map(f=>'<td class="numeric">'+cell(row,f)+'</td>').join('')+'<td>'+esc(row.message)+'</td></tr>').join('')+'</tbody><tfoot><tr><th>'+(data.partial?'Aktarılmış toplam':'Toplam')+'</th>'+fields.map(f=>'<th class="numeric">'+cell(data.totals,f)+'</th>').join('')+'<th></th></tr></tfoot></table></div>'+(fields.includes('cancelledOrders')?'<p class="panel-note">İptal edilen sipariş sayısına tamamen iptal edilenler dahildir. Kısmi iptaller iptal tutarına yansır.</p>':'');
}
function customerClosingResult(data){
 const columns=[['orders','Sipariş adedi'],['policyGrossCents','Toplam satış'],['policyAdjustmentCents','İade / İptal'],['policyRevenueCents','Ciro']]
  .filter(([key])=>data.fields?.includes(key));
 const values=row=>columns.map(([key])=>'<td class="numeric">'+formatSalesMeasure(row[key],key.endsWith('Cents'))+'</td>').join('');
 return '<p class="panel-note">'+esc(data.from)+' – '+esc(data.to)+'</p>'+
  (data.partial?'<p class="sales-warning">'+esc(t('Bazı pazaryerlerinde aktarım bekleniyor.'))+'</p>':'')+
  '<div class="table-scroll" tabindex="0"><table class="corporate-table monthly-closing-table"><thead><tr><th>'+esc(t('Pazaryeri'))+'</th>'+
  columns.map(([,name])=>'<th class="numeric">'+esc(t(name))+'</th>').join('')+'</tr></thead><tbody>'+
  data.rows.map(row=>'<tr><th scope="row">'+esc(row.channel)+'</th>'+values(row)+'</tr>').join('')+
  '</tbody><tfoot><tr><th scope="row">'+esc(t(data.partial?'Aktarılmış toplam':'Genel toplam'))+'</th>'+
  values(data.totals)+'</tr></tfoot></table></div>';
}

export function bindMonthlyClosing(root,state){
 const form=root.querySelector('[data-closing-form]'),result=root.querySelector('[data-closing-result]');if(!form||!result)return ()=>{};
 const token=workspaceToken(state),view=state.view,input=form.querySelector('[data-closing-month]');
 const today=new Intl.DateTimeFormat('sv-SE',{timeZone:'Europe/Istanbul',year:'numeric',month:'2-digit',day:'2-digit'}).format(new Date()).slice(0,7);
 input.max=today;input.value=state.monthlyClosing?.company===state.company?state.monthlyClosing.month:today;
 const valid=()=>form.isConnected&&sameWorkspace(state,token)&&state.view===view;
 return bindClosingRefresh({
  panel:form,form,input,result,valid,
  select(month){state.monthlyClosing={company:token.company,month};},
  read:(month,signal)=>api('/overview/monthly-closing?'+new URLSearchParams({company:token.company,month}),'GET',undefined,{signal}),
  render(data,month){
   if(data.month!==month)throw Object.assign(new Error(t('Rapor dönemi doğrulanamadı.')),{status:403});
   return {markup:salesWithManualDetail(state,data,closingResult(data)),commit:()=>bindManualSales(result,state,data)};
  }
 }).open;
}

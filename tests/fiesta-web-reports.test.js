import {webSalesPeriods} from '../public/vizyona-web-orders.js';
import {monthlySales} from '../public/monthly-sales.js';
import {activeSalesOverview} from '../public/sales-panels.js';
import {channelCards} from '../public/channel-cards.js';
import {overviewSalesDistribution} from '../public/balanced-overview.js';
import test from 'node:test';
import assert from 'node:assert/strict';
import {overviewSections,overviewTopContent,webTopProducts} from '../public/overview-sections.js';
import {analysisShell} from '../public/report-view.js';
import {paymentCalendar,paymentCalendarView,paymentFilterChannels} from '../public/payment-calendar.js';
import {currentPaymentForecast,upcomingPaymentDocumentModel} from '../public/upcoming-payment-model.js';
import {upcomingPayments} from '../public/upcoming-payments.js';
import {marketplaceLogo} from '../public/marketplace-branding.js';

const company={id:4,name:'FIESTA ANKASTRE'};
const web='Fiesta Web';
function workspace(role){
 return {company:4,month:'2026-12',user:{role,companyId:4},
  data:{company,channels:[{name:'n11',status:'active'}],workspaceAccess:{
   pages:{orders:'shown'},grants:{orders:{view:true}}
  }}};
}
function screens(state){
 return [
  overviewSections({...state,view:'overview'},{summary:'Özet',sales:'Satışlar'}),
  analysisShell({...state,view:'analytics'}),
  overviewTopContent({...state,view:'overviewTop'}),
 ];
}
test('Fiesta Web stays separate from report channels for both roles',()=>{
 for(const role of ['admin','client']){
  const state=workspace(role);
  const [summary,analysis,top]=screens(state);
  for(const page of [summary,analysis]){
   assert.equal(page.match(/data-fiesta-web-orders/g)?.length,1);
   assert.match(page,/pazaryeri toplamlarına dahil değildir/);
   assert.doesNotMatch(page,/Vizyona Web|data-vizyona-web-orders/);
  }
  for(const page of [analysis,top])assert.equal(page.match(/<option value="website">Fiesta Web<\/option>/g)?.length,1);
  assert.deepEqual(state.data.channels,[{name:'n11',status:'active'}]);
  assert.doesNotMatch(analysisShell({...state,view:'shopify'}),/Fiesta Web|data-fiesta-web-orders/);
 }
});

test('Fiesta Web report entry and top product option require the selected company and order access',()=>{
 for(const change of [
  state=>{state.company=1;},
  state=>{state.user.companyId=2;},
  state=>{state.data.workspaceAccess.grants.orders.view=false;},
  state=>{state.data.publicDemo=true;},
  state=>{state.user.websiteOnly=true;},
  state=>{state.data.company={id:4,name:'Başka'};},
 ]){
  const state=workspace('client');
  change(state);
  for(const page of screens(state))assert.doesNotMatch(page,/Fiesta Web|data-fiesta-web-orders|value="website"/);
 }
});

test('Web rankings count only accepted orders in the requested period',()=>{
 const status=['pending','approved','completed','returned','cancelled','unknown'];
 const rows=status.map((status,index)=>({date:'2026-12-10',status,items:[{sku:'SKU',name:'Ürün',quantity:index+1}]}));
 rows.push({...rows[1],date:'2026-11-30'});
 assert.deepEqual(webTopProducts(rows,'2026-12-01','2026-12-31'),[{sku:'SKU',name:'Ürün',quantity:5}]);
});

const day='2026-12-10';
const report={
 from:day,to:'2026-12-15',channel:'all',marketplaces:['n11'],items:[],
 summary:{receivedCents:90000,sentCents:100000},
 marketplaceFinancials:[{channel:'n11',date:day,status:'Test',amountCents:67800}],
 upcoming:{today:day,items:[{date:day,channel:'n11',amountCents:12000,verification:'confirmed'}],manualChannels:['n11']},
};

test('Fiesta Web placeholder does not create a forecast, receipt, or export row',()=>{
 const before=structuredClone(report);
 assert.ok(marketplaceLogo(web));
 for(const admin of [true,false]){
  const markup=paymentCalendar(report,'',admin,company);
  assert.ok(markup.includes(marketplaceLogo(web)));
  assert.match(markup,/Veri yok/);
  assert.match(markup,/₺120,00/);
  assert.doesNotMatch(markup,/Vizyona Web|data-upcoming-market-selection value="Fiesta Web"/);
 }
 assert.deepEqual(paymentFilterChannels(report,company),['n11',web]);
 assert.deepEqual(paymentFilterChannels({...report,marketplaces:['n11',web]},company),['n11',web]);
 assert.deepEqual(paymentFilterChannels({...report,channel:'Shopify'},company),['n11']);
 assert.deepEqual(paymentFilterChannels(report,{id:2,name:'TERZİOĞLU SHOP'}),['n11']);
 assert.deepEqual(paymentFilterChannels(report,{id:1,name:'VİZYONA'}),['n11','Vizyona Web']);
 assert.deepEqual(upcomingPaymentDocumentModel(currentPaymentForecast(report)).rows.map(row=>row.name),['n11']);
 assert.deepEqual(report,before);
});

test('Fiesta Web calendar preserves dates, isolates totals and stays read-only after re-render',()=>{
 const view=paymentCalendarView(report,company,web);
 assert.equal(view.from,report.from);
 assert.equal(view.to,report.to);
 assert.deepEqual(view.items,[]);
 assert.deepEqual(currentPaymentForecast(view).rows,[]);
 assert.equal(paymentCalendarView(report,company,'n11'),report);
 assert.equal(paymentCalendarView(report,{id:1,name:'VİZYONA'},web),report);
 for(const admin of [false,true]){
  const actions={canManage:admin,canExport:true,editing:true};
  const markup=paymentCalendar(view,'',admin,company,'',actions);
  assert.match(markup,/option value="Fiesta Web" selected/);
  assert.match(markup,/Fiesta Web için PayTR raporu alınamadı/);
  for(const content of [markup,upcomingPayments(view.upcoming,web,view.marketplaces,company,'',actions)]){
   assert.match(content,/Veri yok/);
   assert.doesNotMatch(content,/₺120,00|₺678,00|₺900,00|data-upcoming-(?:manual|edit|share|download|excel|print)|data-calendar-payment-selection|Hakediş ekle|data-payment-notice|data-paid-payments|data-pending-payments/);
  }
 }
});

test('Fiesta has a branded read-only payout state with or without a forecast',()=>{
 for(const upcoming of [undefined,report.upcoming])for(const channel of ['all',web]){
  const view=paymentCalendar({...report,upcoming,channel},'',true,company);
  assert.equal(view.split(marketplaceLogo(web)).length,2);
  assert.match(view,/Fiesta Ankastre/);
  assert.match(view,/PayTR/);
  assert.match(view,/Veri yok/);
 }
 for(const channel of ['Shopify','n11']){
  const view=paymentCalendar({...report,channel},'',false,company);
  assert.doesNotMatch(view,/fiesta-web.png|PayTR/);
 }
});

test('Fiesta sales shortcuts remain separate from the marketplace chart and management actions',()=>{
 for(const role of ['client','admin']){
  const state=workspace(role);
  state.data.sales=[];
  for(const render of [channelCards,activeSalesOverview]){
   for(const channels of [[],state.data.channels]){
    const card=render({...state,data:{...state.data,channels}}).split('data-fiesta-sales-card>')[1].split('</article>')[0];
    assert.ok(card.includes(marketplaceLogo(web)));
    assert.match(card,/data-web-card-link/);
    assert.doesNotMatch(card,/data-edit|data-connect|data-sales-channel/);
   }
  }
  assert.match(monthlySales(state),/data-web-sales-row/);
  const legend=overviewSalesDistribution(state);
  assert.equal(legend.match(/data-sales-segment=/g).length,1);
  assert.match(legend,/data-web-distribution/);
  assert.doesNotMatch(legend,/data-web-month/);
  for(const hidden of [{...state,company:1},{...state,demo:true},{...state,view:'shopify'},{...state,user:{...state.user,websiteOnly:true}}]){
   for(const render of [channelCards,activeSalesOverview,overviewSalesDistribution,monthlySales])assert.doesNotMatch(render(hidden),/fiesta-web.png/);
  }
 }
});

test('Web sales use inclusive store-local dates, preserve missing amounts and skip cancelled orders',()=>{
 const rows=['2026-11-30','2026-12-01','2026-12-23','2026-12-24','2026-12-30','2026-12-31']
  .map(day=>({date:day+'T00:05:00+03:00',status:'completed',totalCents:1234}));
 rows.push({date:'2026-12-30',status:'cancelled',totalCents:5000},{date:'2026-12-29',status:'returned',totalCents:5000});
 const filter={from:'2026-12-01',to:'2026-12-23'};
 const periods=show=>webSalesPeriods(rows,filter,show,'2026-12-30');
 const visible=periods(true);
 assert.equal(visible.selected.count,2);
 assert.equal(visible.selected.cents,2468);
 assert.equal(visible.day.count,1);
 assert.equal(visible.week.count,2);
 assert.equal(visible.month.count,4);
 assert.equal(visible.month.cents,4936);
 assert.ok(Object.values(periods(false)).every(({cents})=>cents===null));
 rows[4].totalCents=null;
 assert.equal(periods(true).day.cents,null);
 assert.equal(periods(true).week.cents,null);
 assert.equal(periods(true).selected.cents,2468);
});

test('Paid and planned PayTR amounts stay separate, permission-safe and outside the marketplace forecast',()=>{
 const data={state:'ready',from:'2026-12-10',to:'2026-12-15',checkedAt:1798634000,rows:[
  {date:'2026-12-10',kind:'settled',currency:'TRY',netCents:45678},
  {date:'2026-12-11',kind:'scheduled',currency:'TRY',netCents:12345},
  {date:'2026-12-12',kind:'scheduled',currency:'USD',netCents:1020},
 ]};
 const statement={...report,upcoming:{...report.upcoming,fiestaPaytr:data}};
 const original=structuredClone(statement);
 for(const admin of [false,true]){
  const all=paymentCalendar(statement,'',admin,company);
  assert.match(all,/data-paytr-statement/);
  assert.match(all,/456,78/);
  assert.match(all,/123,45/);
  assert.match(all,/10,20/);
  assert.doesNotMatch(all,/Veri yok|aktarılmıyor|bilgisi sağlanmıyor|466,98/);
  const filtered=paymentCalendarView(statement,company,web);
  const only=paymentCalendar(filtered,'',admin,company);
  assert.match(only,/Planlanan PayTR hakedişi/);
  assert.match(only,/PayTR aktardı/);
  assert.match(only,/123,45/);
  assert.doesNotMatch(only,/120,00|<th>İade|data-upcoming-manual|data-upcoming-excel|data-calendar-payment-selection/);
  assert.deepEqual(upcomingPaymentDocumentModel(currentPaymentForecast(statement)).rows.map(row=>row.name),['n11']);
  for(const c of [{id:2,name:'TERZİOĞLU SHOP'},{id:1,name:'VİZYONA'}])assert.doesNotMatch(paymentCalendar(statement,'',admin,c),/456,78|data-paytr-statement/);
  assert.doesNotMatch(paymentCalendar({...statement,channel:'n11'},'',admin,company),/456,78|data-paytr-statement/);
  const render=patch=>paymentCalendar({...report,upcoming:undefined,fiestaPaytr:{...data,...patch}},'',admin,company);
  assert.match(render({rows:[]}),/ödeme hareketi yok/);
  assert.match(render({state:'stale'}),/Son başarılı aktarım/);
  assert.match(render({state:'unavailable',rows:[]}),/PayTR raporuna ulaşılamadı/);
 }
 assert.deepEqual(statement,original);
});

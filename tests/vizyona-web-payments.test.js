import test from 'node:test';
import assert from 'node:assert/strict';
import {paymentCalendar,paymentCalendarView,paymentFilterChannels} from '../public/payment-calendar.js';
import {currentPaymentForecast} from '../public/upcoming-payment-model.js';

const company={id:1,name:'VİZYONA'};
const web='Vizyona Web';
const day='2026-12-10';
const report={
 from:day,to:'2026-12-15',channel:'all',marketplaces:['Koçtaş'],items:[],
 summary:{receivedCents:90000,sentCents:100000},
 upcoming:{today:day,items:[{date:day,channel:'Koçtaş',amountCents:12000,verification:'confirmed'}],manualChannels:['Koçtaş']}
};
test('Web in the Vizyona calendar is a read-only display row, not a forecast or payment source',()=>{
 for(const admin of [false,true]){
  const html=paymentCalendar(report,'',admin,company);
  assert.match(html,/marketplace-mark--wide[^>]*><img src="assets\/vizyona-web.webp"/);
  assert.match(html,/Veri yok/);
  assert.match(html,/option value="Vizyona Web"/);
  assert.match(html,/₺120,00/);
  assert.doesNotMatch(html,/data-upcoming-market-selection value="Vizyona Web"/);
 }
 assert.deepEqual(currentPaymentForecast(report).rows.map(row=>row.name),['Koçtaş']);
 assert.deepEqual(report.marketplaces,['Koçtaş']);
 assert.deepEqual(report.upcoming.manualChannels,['Koçtaş']);
});
test('Web calendar preserves period and never shows grants, receipts, actions or amounts from real marketplaces',()=>{
 const view=paymentCalendarView(report,company,web);
 const html=paymentCalendar(view,'',true,company,'',{canExport:true});
 assert.equal(view.from,day);
 assert.equal(view.to,report.to);
 assert.match(html,/option value="Vizyona Web" selected/);
 assert.match(html,/0 kayıt/);
 assert.match(html,/₺0,00/);
 assert.doesNotMatch(html,/₺120,00|₺900,00|data-upcoming-manual|data-upcoming-edit|data-calendar-payment-selection|Hakediş ekle/);
 assert.deepEqual(report.summary,{receivedCents:90000,sentCents:100000});
});
test('Calendar web channel is isolated to Vizyona and excluded from Shopify',()=>{
 for(const scope of [null,{id:2,name:'Vizyona'},{id:1,name:'Başka'}]){
  assert.equal(paymentCalendarView(report,scope,web),report);
  assert.doesNotMatch(paymentCalendar(report,'',true,scope),/Vizyona Web|vizyona-web.webp/);
 }
 assert.deepEqual(paymentFilterChannels({...report,channel:'Shopify'},company),['Koçtaş']);
 assert.equal(paymentCalendarView(report,company,'Koçtaş'),report);
 assert.equal(paymentFilterChannels({...report,marketplaces:[web]},company).length,1);
});

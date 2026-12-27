import test from 'node:test';
import assert from 'node:assert/strict';
import {paymentTable} from '../public/views.js';
import {paymentCalendar} from '../public/payment-calendar.js';
import {paymentSummaryCards} from '../public/payment-summary-cards.js';
import {now} from '../public/ui.js';
test('Beklenen hakediş, tahmin tablosu olduğunda tek yerde gösterilir',()=>{
 const report={
  from:'2026-11-24',to:'2026-12-08',channel:'all',marketplaces:['n11','Hepsiburada'],
  items:[],summary:{estimatedCents:800000,confirmedCents:900000,sentCents:30000,receivedCents:40000},
  upcoming:{today:'2026-11-24',items:[
   {date:'2026-11-24',channel:'n11',amountCents:12500,verification:'estimated'},
   {date:'2026-11-25',channel:'Hepsiburada',amountCents:25000,verification:'confirmed'},
   {date:'2026-12-09',channel:'n11',amountCents:60000,verification:'confirmed'},
  ]},
 };
 const html=paymentCalendar(report);
 assert.match(html,/upcoming-payments-total[\s\S]*?<strong>₺375,00<\/strong>/);
 assert.doesNotMatch(html,/<span>Tahmini hakediş<\/span>/);
 assert.doesNotMatch(html,/data-payment-(estimated|confirmed)-total/);
 assert.match(html,/Aktarımı bildirilen/);
 assert.match(html,/Hesaba geçen/);
 assert.match(paymentSummaryCards({estimatedCents:12500,confirmedCents:25000},null),/<span>Tahmini hakediş<\/span><strong>₺375,00</);
});
test('Yaklaşan ödemelerde tarihsiz ödeme ayrı görünür; geçmiş aktarım öne çıkarılmaz',()=>{
 const base={id:1,channel:'Pazarama',expectedDate:now(),expectedCents:6438501,status:'pending',integration:'pazarama'};
 const payments=[base,{...base,id:2,expectedDate:'2000-01-01',channel:'n11',integration:null,status:'sent'},{...base,id:3,expectedDate:'',channel:'Koçtaş'}];
 const html=paymentTable({user:{role:'admin'},data:{payments}},true);
 assert.match(html,/64\.385,01/);assert.match(html,/Resmi API kaydı/);assert.ok(!html.includes('data-payment="2"'));assert.ok(!html.includes('data-payment="3"'));assert.ok(!html.includes('Düzenle'));
 assert.match(html,/Tarih belirlenmedi/);assert.match(html,/aylık toplama dahil değildir/);
 assert.match(paymentTable({user:{role:'admin'},data:{payments}}),/Tarih belirlenmedi/);
});
test('Güncel takvim manuel ödemeleri gösterir; eski otomatik ve eksik kanal uyarılarını taşımaz',()=>{
 const base={id:5,channel:'Pazarama',expectedDate:'',expectedCents:1090037,status:'pending',verification:'confirmed',integration:'pazarama'};
 const html=paymentCalendar({from:'2026-10-01',to:'2026-10-31',summary:{},items:[],undatedItems:[base],undatedCents:1090037,legacyItems:[{...base,id:6,channel:'n11',integration:null,legacyManual:true,excludedFromTotals:true}],missingPaymentChannels:['n11','idefix']},'2026-10-20',true);
 assert.doesNotMatch(html,/otomatik hakediş verisi henüz yok|Geçmiş elle girilmiş kayıtlar|data-calendar-edit="6"/);
 assert.match(html,/Hakediş takvimi/);assert.match(html,/<h3>Ekim 2026<\/h3>/);
});
test('Takvimde API hakedişinin düzenleme düğmesi yok',()=>{
 const html=paymentCalendar({from:'2026-10-01',to:'2026-10-31',summary:{},items:[{id:1,inCalendar:true,calendarDate:'2026-10-26',expectedDate:'2026-10-26',channel:'Pazarama',expectedCents:6438501,status:'pending',verification:'confirmed',integration:'pazarama'}]},'',true);
 assert.doesNotMatch(html,/API kaydı/);assert.doesNotMatch(html,/Hakedişler yalnızca elle girilir/);assert.ok(!html.includes('data-calendar-edit="1"'));
});
test('Order earnings remain separate from scheduled payments and follow the selected period',()=>{
 const report={from:'2026-12-01',to:'2026-12-31',channel:'all',marketplaces:['idefix','Çiçeksepeti'],items:[],
  summary:{estimatedCents:0,confirmedCents:0,sentCents:0,receivedCents:0},marketplaceFinancials:[
   {channel:'idefix',estimateBasis:'earningAmount',amountCents:12500,date:'2026-12-10',status:'Sipariş satırı kazancı'},
   {channel:'idefix',estimateBasis:'earningAmount',amountCents:3500,date:'2026-12-11',status:'Sipariş satırı kazancı'},
   {channel:'Çiçeksepeti',estimateBasis:'allowanceRate',amountCents:8500,date:'2026-12-11',status:'Tahmin'},
  ]};
 const panel=options=>paymentCalendar({...report,...options}).split('data-order-estimates>')[1]?.split('</section>')[0];
 assert.match(panel({}),/₺160,00/);
 assert.match(panel({}),/₺85,00/);
 assert.doesNotMatch(panel({channel:'idefix'}),/₺85,00/);
 assert.equal(panel({channel:'n11'}),undefined);
 assert.equal(panel({from:'2026-12-12'}),undefined);
 assert.equal(report.summary.estimatedCents,0);
});

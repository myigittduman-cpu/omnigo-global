import assert from'node:assert/strict';import test from'node:test';import{upcomingPaymentPeriods,selectUpcomingPaymentPeriod}from'../public/upcoming-payment-periods.js';
const payment=date=>({date,channel:'n11',amountCents:100});
test('Güncel dönem ilk sırada; boş geçmiş dönemler atlanmaz',()=>{
 const rows=[payment('2026-10-17'),payment('2026-11-30'),payment('2026-12-07')],before=structuredClone(rows),periods=upcomingPaymentPeriods(rows,'2026-11-29');
 assert.deepEqual(periods.map(p=>p.start),['2026-11-20','2026-11-10','2026-11-01','2026-10-20','2026-10-10','2026-12-01']);assert.deepEqual(periods[0].items,[rows[1]]);assert.deepEqual(rows,before);
 assert.equal(selectUpcomingPaymentPeriod(periods,'2026-11-16').period.start,'2026-11-10');assert.equal(selectUpcomingPaymentPeriod(periods,'bozuk').page,1);
});
test('Takvim ayının her günü bir döneme aittir; Şubat ve artık yıl kapsanır',()=>{
 for(const year of[2026,2028])for(let month=1;month<=12;month++){
  const prefix=year+'-'+String(month).padStart(2,'0')+'-',last=new Date(Date.UTC(year,month,0)).getUTCDate();
  for(let day=1;day<=last;day++){const date=prefix+String(day).padStart(2,'0'),p=upcomingPaymentPeriods([payment(date)],date)[0];assert(p.start<=date&&p.end>=date);const start=day<10?1:day<20?10:20;assert.equal(p.start,prefix+String(start).padStart(2,'0'));assert.equal(p.end,prefix+String(start===20?last:start===1?9:19).padStart(2,'0'));}
 }
});
test('Dönemin son günü korunur, yeni ayda güncel boş dönem açılır',()=>{
 assert.equal(upcomingPaymentPeriods([payment('2026-11-30')],'2026-11-30')[0].end,'2026-11-30');
 const p=upcomingPaymentPeriods([payment('2026-11-30')],'2026-12-01');assert.deepEqual(p.map(x=>x.start),['2026-12-01','2026-11-20']);assert.deepEqual(p[0].items,[]);
 assert.equal(upcomingPaymentPeriods([],'2027-01-01')[0].start,'2027-01-01');assert.deepEqual(upcomingPaymentPeriods([],''),[]);
});
test('Gizli pazaryeri ve bozuk tarihler ödeme oluşturmaz',()=>{
 const p=upcomingPaymentPeriods([{...payment('2026-11-02'),channel:'Teknosa'},payment('2026-11-31'),null],'2026-11-01');assert.equal(p.length,1);assert.deepEqual(p[0].items,[]);assert.deepEqual(selectUpcomingPaymentPeriod([]),{period:null,page:0,pages:0});
});

test('Gelecekte iki hakediş arasındaki boş dönem de gösterilir',()=>{const periods=upcomingPaymentPeriods([payment('2028-02-29')],'2028-02-04');assert.deepEqual(periods.map(({start,end})=>[start,end]),[['2028-02-01','2028-02-09'],['2028-02-10','2028-02-19'],['2028-02-20','2028-02-29']]);});

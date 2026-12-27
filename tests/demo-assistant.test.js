import test from 'node:test';
import assert from 'node:assert/strict';
import {assistant,exampleRows} from '../public/demo/assistant.js';
import {company,period,providers,shift,today,paymentReport} from '../public/demo/data.js';
import {inventory} from '../public/demo/workspace-data.js';

const ask=(question,previousQuestion='')=>assistant({company:company.id,question,previousQuestion});
const money=cents=>(cents/100).toLocaleString('tr-TR',{minimumFractionDigits:2,maximumFractionDigits:2})+' TL';

test('Each demo suggestion returns a customer report without an external request',()=>{
 const original=globalThis.fetch;
 globalThis.fetch=()=>{throw new Error('Unexpected request');};
 try{
  const summary=ask('Günlük özet');
  assert.equal(summary.intent,'summary');
  assert.ok(summary.suggestions.length>=6);
  for(const question of summary.suggestions){
   const result=ask(question);
   assert.equal(result.status,'ok',question);
   assert.ok(result.answer.length>10);
   assert.doesNotMatch(result.answer,/NaN|undefined|@example|telefon/i);
   assert.ok(!result.openMarketplaceAnalysis);
  }
 }finally{globalThis.fetch=original;}
});

test('Sales charts, net counts and period follow-ups match the customer fixtures',()=>{
 const day=today(),from=shift(day,-29);
 const sales=ask('SON 30 GÜNDE CİROM NE KADAR?');
 const rows=providers.map(name=>period(name,from,day));
 const count=rows.reduce((sum,row)=>sum+row.orders-row.cancelOrders,0);
 assert.ok(sales.answer.includes(count+' sipariş'));
 assert.deepEqual(sales.bars,providers.map((label,i)=>({label,cents:rows[i].netCents})).sort((a,b)=>b.cents-a.cents));
 const yesterday=shift(day,-1);
 const follow=ask('Peki dün nasıldı?','Koçtaş satışları nasıl?');
 assert.deepEqual(follow.bars,[{label:'Koçtaş',cents:period('Koçtaş',yesterday,yesterday).netCents}]);
 assert.equal(ask('Olağandışı bir durum var mı?').intent,'anomaly');
 assert.equal(ask('Önceliklerim neler?').intent,'priorities');
 assert.match(ask('En çok satanlar').answer,/Adede göre/);
});

test('Stock, unit profit, competitor and payment reports use the demo records',()=>{
 const item=inventory(new URLSearchParams()).items[0];
 assert.ok(ask(item.sku+' stok adedi nedir?').answer.includes(item.totalQuantity+' adet'));
 assert.match(ask('DEMO-999 stok').answer,/bulunamadı/);
 const row=exampleRows('Pazarama')[0];
 assert.ok(ask('Pazarama '+item.sku+' birim kârı').answer.includes(money(row.profit)));
 assert.ok(ask('Pazarama '+item.sku+' rakip fiyatı').answer.includes(money(row.offer)));
 assert.deepEqual(exampleRows('unknown'),[]);
 const payments=paymentReport(today(),today());
 const answer=ask('Bu ayki hakedişlerim').answer;
 for(const cents of Object.values(payments.summary))assert.ok(answer.includes(money(cents)));
});

test('Demo assistant rejects other stores, malformed input, mutations and admin actions',()=>{
 for(const companyId of [undefined,1,[company.id],company.id+1]){
  assert.throws(()=>assistant({company:companyId,question:'Günlük özet'}),{status:403});
 }
 for(const question of [' ',null,3,{},'a'.repeat(401)])assert.throws(()=>ask(question),{status:422});
 assert.throws(()=>ask('Dün','x'.repeat(401)),{status:422});
 for(const question of ['Mağazaları karşılaştır','Hangi bağlantılarda aktarım sorunu var?','Stokları güncelle','Fiyat değiştir','İade tutarı']){
  assert.equal(ask(question).status,'denied');
 }
 const unknown=ask('<script>alert(1)</script>');
 assert.equal(unknown.status,'unknown');
 assert.doesNotMatch(unknown.answer,/script/);
});

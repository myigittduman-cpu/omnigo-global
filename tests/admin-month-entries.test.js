import test from 'node:test';
import assert from 'node:assert/strict';
import {entryRequest,entryHistory,manualPeriod} from '../public/admin-month-entries.js';
import {closingDocument} from '../public/admin-month-closing.js';

const channel='Örnek & Mağaza';
const rows=[{channel,orders:3,gross:200000,returned:0,customer:0,panel:60000,revenue:200000,unclassified:0},
 {channel:'Bekliyor',revenue:null},{channel:'Boş',revenue:0}];
const entries=[{channel,orderNumber:'ORDER-0001',amountCents:25000,note:'<img onerror=x>',createdAt:'2026-12-31T22:05:00Z'},
 {channel,orderNumber:'ORDER-0002',amountCents:35000,note:'İkinci kayıt',createdAt:'2027-01-01T10:01:00Z'},
 {channel:'Diğer',amountCents:900,note:'İlgisiz',createdAt:'2027-01-01T10:02:00Z'}];
const report={admin:true,month:'2027-01',from:'2027-01-01',to:'2027-01-31',store:'Test',rows,stats:rows[0],manualEntries:entries};
const values={channel,orderNumber:'  AB-12_3.4/5  ',amount:'1.234,56',note:'  İlk kayıt  '};

test('Manual controls belong only to the interactive manager statement from January 2027',()=>{
 for(const input of [{...report,admin:false},{...report,month:'2026-12'},{...report,month:'2027-13'}]){
  assert.equal(manualPeriod(input),false);
  assert.doesNotMatch(closingDocument(input,true),/data-close-add|data-close-history/);
  assert.throws(()=>entryRequest(input,1)(values));
  assert.equal(entryHistory(input,entries,channel),'');
 }
 const current=closingDocument(report,true);
 assert.match(current,/data-close-add/);
 assert.match(current,/data-close-history="Örnek &amp; Mağaza"/);
 assert.doesNotMatch(current,/İkinci kayıt|İlgisiz|onerror/);
 assert.doesNotMatch(closingDocument(report),/data-close-add|data-close-history|İkinci kayıt|İlgisiz|onerror|ORDER-0001/);
});

test('Retries retain the same UUID and intentionally separate requests are independent',()=>{
 const request=entryRequest(report,11);
 const first=request(values);
 assert.match(first.requestId,/^[\da-f]{8}-(?:[\da-f]{4}-)4[\da-f]{3}-[89ab][\da-f]{3}-[\da-f]{12}$/);
 assert.deepEqual(first,{companyId:11,month:'2027-01',channel,orderNumber:'AB-12_3.4/5',amountCents:123456,note:'İlk kayıt',requestId:first.requestId});
 assert.equal(request({...values,amount:'1234,56'}).requestId,first.requestId);
 assert.equal(request({...values,orderNumber:'ab-12_3.4/5'}).requestId,first.requestId);
 assert.notEqual(request({...values,note:'Başka'}).requestId,first.requestId);
 assert.notEqual(entryRequest(report,11)(values).requestId,first.requestId);
 assert.equal(request({...values,amount:'1.000.000.000,00'}).amountCents,100000000000);
 assert.equal(request({...values,amount:'0,01',note:'🌐'.repeat(500)}).amountCents,1);
 for(const amount of ['','0','-1','1.000.000.000,01','1,293','3e2'])assert.throws(()=>request({...values,amount}));
 for(const note of [' ','x'.repeat(501)])assert.throws(()=>request({...values,note}));
 for(const name of ['Yabancı','Boş','Bekliyor'])assert.throws(()=>request({...values,channel:name}));
 assert.throws(()=>entryRequest(report,0)(values));
});

test('Order numbers are validated and scoped to channel and month',()=>{
 const request=entryRequest(report,1);
 for(const orderNumber of [null,undefined,'','   ','-_./','A '.repeat(3),'A#1','İ1','A'.repeat(81),' ORDER-0001 ','order-0001'])
  assert.throws(()=>request({...values,orderNumber}));
 assert.equal(request({...values,orderNumber:'0'.repeat(80)}).orderNumber,'0'.repeat(80));
 assert.notEqual(request({...values,orderNumber:'ABC'}).requestId,request({...values,orderNumber:'DEF'}).requestId);
 for(const change of [{month:'2027-02'},{channel:'Diğer'}]){
  const other=entryRequest(report,1,[{...entries[0],...change}]);
  assert.equal(other({...values,orderNumber:'ORDER-0001'}).orderNumber,'ORDER-0001');
 }
});

test('Verified zero-order and zero-net channels accept entries above revenue',()=>{
 const empty={channel,orders:0,gross:0,returned:0,customer:0,revenue:0,panel:0,unclassified:0};
 const request=row=>entryRequest({...report,rows:[row]},1);
 assert.equal(request(empty)(values).amountCents,123456);
 const adjusted={...empty,panel:123456,revenue:123456,gross:123456};
 assert.equal(request(adjusted)(values).amountCents,123456);
 assert.equal(request({...empty,orders:1,returned:200,gross:200})(values).amountCents,123456);
 for(const amount of ['0','-1',''])assert.throws(()=>request(empty)({...values,amount}));
 for(const field of ['orders','gross','returned','customer','revenue','panel'])
  assert.throws(()=>request({...empty,[field]:null})(values));
 for(const change of [{gross:100},{orders:-1},{returned:1},{customer:1},{revenue:-1},{panel:-1}])
  assert.throws(()=>request({...empty,...change})(values));
 assert.throws(()=>request({...adjusted,orders:1,gross:100,revenue:-123356})(values));
});

test('History uses the selected channel and Istanbul timestamps, escapes notes and checks the server total',()=>{
 const html=entryHistory(report,entries,channel);
 assert.match(html,/600,00/);
 assert.match(html,/ORDER-0002.*ORDER-0001/s);
 assert.match(html,/01:05:00/);
 assert.match(html,/İkinci kayıt.*&lt;img onerror=x&gt;/s);
 assert.doesNotMatch(html,/İlgisiz|<img /);
 assert.doesNotMatch(entryHistory(report,entries.slice(1),channel),/İkinci kayıt/);
});

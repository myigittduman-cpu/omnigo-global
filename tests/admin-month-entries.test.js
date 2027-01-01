import test from 'node:test';
import assert from 'node:assert/strict';
import {entryRequest,entryHistory,manualPeriod} from '../public/admin-month-entries.js';
import {closingDocument} from '../public/admin-month-closing.js';

const channel='Örnek & Mağaza';
const rows=[{channel,orders:3,gross:200000,returned:0,customer:0,panel:60000,revenue:140000,unclassified:0},
 {channel:'Bekliyor',revenue:null},{channel:'Boş',revenue:0}];
const entries=[{channel,amountCents:25000,note:'<img onerror=x>',createdAt:'2026-12-31T22:05:00Z'},
 {channel,amountCents:35000,note:'İkinci kayıt',createdAt:'2027-01-01T10:01:00Z'},
 {channel:'Diğer',amountCents:900,note:'İlgisiz',createdAt:'2027-01-01T10:02:00Z'}];
const report={admin:true,month:'2027-01',from:'2027-01-01',to:'2027-01-31',store:'Test',rows,stats:rows[0],manualEntries:entries};
const values={channel,amount:'1.234,56',note:'  İlk kayıt  '};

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
 assert.doesNotMatch(closingDocument(report),/data-close-add|data-close-history|İkinci kayıt|İlgisiz|onerror/);
});

test('Retries retain the same UUID and intentionally separate requests are independent',()=>{
 const request=entryRequest(report,11);
 const first=request(values);
 assert.match(first.requestId,/^[\da-f]{8}-(?:[\da-f]{4}-)4[\da-f]{3}-[89ab][\da-f]{3}-[\da-f]{12}$/);
 assert.deepEqual(first,{companyId:11,month:'2027-01',channel,amountCents:123456,note:'İlk kayıt',requestId:first.requestId});
 assert.equal(request({...values,amount:'1234,56'}).requestId,first.requestId);
 assert.notEqual(request({...values,note:'Başka'}).requestId,first.requestId);
 assert.notEqual(entryRequest(report,11)(values).requestId,first.requestId);
 assert.equal(request({...values,amount:'1.400,00'}).amountCents,140000);
 assert.equal(request({...values,amount:'0,01',note:'🌐'.repeat(500)}).amountCents,1);
 for(const amount of ['','0','-1','1.400,01','1,293','3e2'])assert.throws(()=>request({...values,amount}));
 for(const note of [' ','x'.repeat(501)])assert.throws(()=>request({...values,note}));
 for(const name of ['Yabancı','Boş','Bekliyor'])assert.throws(()=>request({...values,channel:name}));
 assert.throws(()=>entryRequest(report,0)(values));
});

test('History uses the selected channel and Istanbul timestamps, escapes notes and checks the server total',()=>{
 const html=entryHistory(report,entries,channel);
 assert.match(html,/600,00/);
 assert.match(html,/01:05:00/);
 assert.match(html,/İkinci kayıt.*&lt;img onerror=x&gt;/s);
 assert.doesNotMatch(html,/İlgisiz|<img /);
 assert.doesNotMatch(entryHistory(report,entries.slice(1),channel),/İkinci kayıt/);
});

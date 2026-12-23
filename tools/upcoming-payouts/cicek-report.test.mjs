import test from 'node:test';
import assert from 'node:assert/strict';
import {parseReport} from './cicek-report.mjs';

const today='2026-12-23';
const headers=['Sipariş No','Alt Sipariş No','Tip','Bayi Toplam Hak Ediş','Satış Tarihi','Ekstre Tarihi','Planlanan Ödeme Tarihi'];
const sample=['a','b','Satış','1.234,56 TL','10.01.2027','12.01.2027','25.12.2026'];
const run=(rows,overrides={})=>parseReport({today,headers,rows,...overrides});

test('projects signed, date-grouped credits including today from planned payments only',()=>{
 const data=[
  sample,['a','b','İade','−₺ 10,35','','','25/12/2026'],
  ['a','c','Satış','₺0,02','','','25 Aralık 2026'],
  ['c','b','Satış','20,5 TRY','','',today],
  ['d','e','Satış','100','','','22.12.2026'],
  ['e','a','İade','-80,00','','','26.12.2026'],
  ['f','a','Satış','10,00','','','27.12.2026'],
  ['f','a','İade','-10,00','','','27.12.2026']
 ];
 assert.deepEqual(run(data),[{date:today,amountCents:2050},{date:'2026-12-25',amountCents:122423}]);
 assert.deepEqual(run([]),[]);
 assert.deepEqual(run([sample.toReversed()],{headers:headers.map(h=>' '+h.toLocaleUpperCase('tr-TR')+' ').reverse()}),
  [{date:'2026-12-25',amountCents:123456}]);
});

test('no date fallback, no duplicate or missing required header, no malformed date',()=>{
 for(const i of [0,1,2,3,6]){
  assert.throws(()=>run([],{headers:headers.filter((_,n)=>n!==i)}),/column/);
  assert.throws(()=>run([],{headers:[...headers,headers[i]]}),/column/);
 }
 for(const date of ['','31.02.2027','29/02/2026','12.23.26','2026-13-25','23/12.2026']){
  assert.throws(()=>run([sample.with(6,date)]),/date/);
 }
 assert.throws(()=>run([],{today:'2026-02-30'}),/date/);
 assert.throws(()=>run([sample.slice(0,-1)]),/row/);
});

test('does not silently accept contradictory credit signs or ambiguous values',()=>{
 for(const amount of ['','₺','1.345','1,234.56','10,123','1.01','4.2,03','--10,00','₺20 TL','0,2 EUR','1e2',null]){
  assert.throws(()=>run([sample.with(3,amount)]));
 }
 for(const type of ['İade','IADE','Sipariş İadesi','İptal'])assert.throws(()=>run([sample.with(2,type)]),/refund/);
});

test('duplicate order and suborder within a type fails even with different dates',()=>{
 assert.throws(()=>run([sample,sample.with(6,today).with(2,' SATIŞ ')]),/duplicate/);
 for(const i of [0,1,2])assert.throws(()=>run([sample.with(i,' ')]),/missing-key/);
});

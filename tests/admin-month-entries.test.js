import test from 'node:test';
import assert from 'node:assert/strict';
import {entryRequest,deleteEntryRequest,entryHistory,manualPeriod} from '../public/admin-month-entries.js';
import {closingDocument} from '../public/admin-month-closing.js';

const channel='Örnek & Mağaza';
const rows=[{channel,orders:3,gross:200000,returned:0,customer:0,panel:60000,revenue:200000,unclassified:0},
 {channel:'Bekliyor',revenue:null},{channel:'Boş',revenue:0}];
const entries=[{channel,orderNumber:'ORDER-0001',amountCents:25000,note:'<img onerror=x>',createdAt:'2026-12-31T22:05:00Z'},
 {channel,orderNumber:'ORDER-0002',amountCents:35000,note:'İkinci kayıt',createdAt:'2027-01-01T10:01:00Z'},
 {channel:'Diğer',amountCents:900,note:'İlgisiz',createdAt:'2027-01-01T10:02:00Z'}];
const report={admin:true,month:'2027-01',from:'2027-01-01',to:'2027-01-31',store:'Test',rows,stats:rows[0],manualEntries:entries};
const values={channel,orderNumber:'  AB-12_3.4/5  ',amount:'1.234,56',note:'  İlk kayıt  '};
const records=entries.map((entry,i)=>({...entry,entryId:'367e503c-19f6-48f2-8cd6-ad99d398c31'+i,revision:i+1,month:report.month}));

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

test('Versioned rows have edit and delete actions only in the manager history',()=>{
 const html=entryHistory(report,records,channel);
 assert.equal((html.match(/data-close-edit/g)||[]).length,2);
 assert.equal((html.match(/data-close-delete/g)||[]).length,2);
 assert.doesNotMatch(entryHistory(report,entries,channel),/data-close-edit|data-close-delete/);
 assert.doesNotMatch(closingDocument({...report,manualEntries:records}),/data-entry-id|data-close-edit|data-close-delete/);
 assert.equal(entryHistory({...report,admin:false},records,channel),'');
});

test('Updates retain the month and revision, skip the original row and reject another matching order',()=>{
 const original=records[1];
 const other='Başka kanal';
 const data={...report,rows:[...rows,{...rows[0],channel:other}]};
 const update=entryRequest(data,11,records,original);
 const own={...values,orderNumber:original.orderNumber,month:'2027-03',revision:100,createdAt:'2027-03-01'};
 const body=update(own);
 assert.deepEqual(body,{companyId:11,month:report.month,action:'update',entryId:original.entryId,revision:2,
  channel,amountCents:123456,orderNumber:original.orderNumber,note:'İlk kayıt',requestId:body.requestId});
 assert.equal(update(own).requestId,body.requestId);
 assert.throws(()=>update({...values,orderNumber:'order-0001'}),/zaten kayıt var/);
 const changed=update({...values,channel:other});
 assert.equal(changed.channel,other);
 assert.equal(changed.entryId,body.entryId);
 assert.notEqual(changed.requestId,body.requestId);
 const legacy={...original,orderNumber:undefined};
 assert.equal(entryRequest(data,11,[legacy],legacy)(values).orderNumber,'AB-12_3.4/5');
 for(const change of [{revision:0},{entryId:'invalid'},{month:'2027-03'}]){
  const modified={...original,...change};
  assert.throws(()=>entryRequest(data,11,[modified],modified)(values));
 }
});

test('Delete confirmation identifies the entry, defaults to cancel and rechecks the workspace',async()=>{
 const entry=records[0];
 const remove=deleteEntryRequest(report,11,records,entry);
 const current=()=>true;
 assert.equal(await remove(current,async(message,options)=>{
  assert.ok(options.scope.includes(report.store)&&options.scope.includes('01.2027')&&options.scope.includes(channel));
  assert.ok(message.includes(entry.orderNumber)&&message.includes('250,00'));
  assert.equal(options.focusApprove,false);
  assert.equal(options.approveLabel,'Sil');
  return false;
 }),null);
 let valid=true;
 assert.equal(await remove(()=>valid,async()=>{valid=false;return true;}),null);
 const accept=async()=>true;
 const body=await remove(current,accept);
 assert.deepEqual(body,{companyId:11,month:report.month,action:'delete',entryId:entry.entryId,revision:1,requestId:body.requestId,confirmed:true});
 assert.equal((await remove(current,accept)).requestId,body.requestId);
 assert.equal(await remove(current,async()=>false),null);
 assert.equal(await deleteEntryRequest({...report,admin:false},11,records,entry)(current,accept),null);
 assert.equal(await deleteEntryRequest({...report,month:'2026-12'},11,records,entry)(current,accept),null);
 await assert.rejects(deleteEntryRequest(report,11,[],entry)(current,accept));
});

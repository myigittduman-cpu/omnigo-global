import assert from 'node:assert/strict';
import test from 'node:test';
import { sessionReader, ReportError, readWithRetry } from './payout-session.mjs';

const request={identity:'123'};
const observedAt=Math.floor(Date.now()/1000);
const row={date:'2030-01-01',amountCents:12550};
const report={rows:[row],observedAt};

test('Only a single positive decimal seller identity reaches the reader',async()=>{
  const calls=[];
  const read=sessionReader(async identity=>{calls.push(identity);return report;});
  for (const input of [undefined,null,123,'123',{},[],[request],{...request,store:'other'},
    ...[null,123,true,['123'],'','0','0123','-1','+1','1.1',' 123','123\n','9'.repeat(33)].map(identity=>({identity}))]) {
    assert.deepEqual(await read(input),{ok:false});
  }
  assert.deepEqual(calls,[]);
  const valid=['1',request.identity,'9'.repeat(32)];
  for (const identity of valid) assert.deepEqual(await read({identity}),{ok:true,...report});
  assert.deepEqual(calls,valid);
});

test('Only the timestamp and dated amounts leave the session, including an empty report',async()=>{
  const reports=[{rows:[{...row,private:'hidden'}],observedAt,secret:'hidden'},{rows:[],observedAt}];
  const read=sessionReader(async()=>reports.shift());
  assert.deepEqual(await read(request),{ok:true,...report});
  assert.deepEqual(await read(request),{ok:true,rows:[],observedAt});
});

test('Concurrent requests are refused without opening another seller page',async()=>{
  let finish,calls=0;
  const pending=new Promise(resolve=>{finish=resolve;});
  const read=sessionReader(async()=>++calls===1?pending:report);
  const first=read(request);
  assert.deepEqual(await read({identity:'456'}),{ok:false});
  assert.equal(calls,1);
  finish(report);
  assert.deepEqual(await first,{ok:true,...report});
  assert.deepEqual(await read(request),{ok:true,...report});
  assert.equal(calls,2);
});

test('Reader errors do not expose private data or leave the session locked',async()=>{
  let attempts=0;
  const read=sessionReader(async()=>{
    if (++attempts===1) throw new Error('private seller details');
    return report;
  });
  assert.deepEqual(await read(request),{ok:false});
  assert.deepEqual(await read(request),{ok:true,...report});
});

test('Malformed timestamps, rows or partial reports are rejected in full',async()=>{
  for (const invalid of [null,{},'hidden',{...report,observedAt:String(observedAt)},
    {...report,observedAt:1.5},{...report,rows:row},{...report,rows:null},
    ...[null,{},{...row,date:20300101},{...row,date:'invalid'},{...row,amountCents:'12550'},
      {...row,amountCents:1.5},{...row,amountCents:Number.MAX_SAFE_INTEGER+1}]
      .map(bad=>({rows:[row,bad],observedAt}))]) {
    const read=sessionReader(async()=>invalid);
    assert.deepEqual(await read(request),{ok:false});
  }
});

test('only allowlisted report codes cross the session boundary',async()=>{
 for(const reason of ['seller-login','wrong-seller','seller-401','seller-403','seller-429','seller-5xx','seller-network','seller-timeout','invalid-report','panel-route']){
  const read=sessionReader(async()=>{throw new ReportError(reason);});
  assert.deepEqual(await read(request),{ok:false,reason});
 }
 const read=sessionReader(async()=>{throw new ReportError('secret');});
 assert.deepEqual(await read(request),{ok:false,reason:'panel-unavailable'});
});
test('one retry for a transient read, no retries for authentication or invalid data',async()=>{
 let calls=0;
 assert.equal(await readWithRetry(async()=>{
  if(!calls++)throw new ReportError('seller-network');
  return report;
 }),report);
 assert.equal(calls,2);
 for(const reason of ['wrong-seller','seller-login','seller-401','seller-403','seller-429','invalid-report','panel-route']){
  let attempts=0;
  await assert.rejects(readWithRetry(async()=>{attempts++;throw new ReportError(reason);}),{message:reason});
  assert.equal(attempts,1);
 }
});
test('second transient failure does not trigger more reads, hanging read is bounded',async()=>{
 let calls=0;
 await assert.rejects(readWithRetry(async()=>{calls++;throw new ReportError('seller-5xx');}),{message:'seller-5xx'});
 assert.equal(calls,2);
 await assert.rejects(readWithRetry(()=>new Promise(()=>{}),10),{message:'seller-timeout'});
});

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

test('Portal retry is bounded, renews the abort signal and never repeats a submission',async()=>{
 const {requestPortal}=await import('./payout-session.mjs');
 for(const [failure,retry] of [[502,true],[503,true],[504,true],[401,false],[403,false],[429,false],[400,false],
  [new DOMException('','TimeoutError'),true],[new Error('socket',{cause:{code:'ECONNRESET'}}),true],[new Error('unknown'),false]]){
  for(const payload of [{mode:'config'},{rows:[]},{mode:'config',rows:[]}]){
   const signals=[];
   let pauses=0;
   const send=async(_,options)=>{
    signals.push(options.signal);
    assert.deepEqual(JSON.parse(options.body),payload);
    if(failure instanceof Error)throw failure;
    return new Response('',{status:failure});
   };
   const result=requestPortal(send,'test',payload,{},async()=>{pauses++;});
   if(failure instanceof Error)await assert.rejects(result,failure);
   else assert.equal((await result).status,failure);
   const expected=retry&&!payload.rows?2:1;
   assert.equal(signals.length,expected);
   assert.equal(new Set(signals).size,expected);
   assert.equal(pauses,expected-1);
  }
 }
 const guarded=new Response('',{status:503,headers:{'Retry-After':'60'}});
 assert.equal(await requestPortal(async()=>guarded,'test',{mode:'config'},{},()=>assert.fail()),guarded);
 let calls=0;
 assert.equal((await requestPortal(async()=>new Response('',{status:++calls===1?502:200}),'test',{mode:'config'},{},async()=>{})).status,200);
});

test('A temporary seller 401 permits one verified read within the original budget',async()=>{
 const {recoverPanelRead}=await import('./payout-session.mjs');
 let clock=0;
 const calls=[];
 const result=await recoverPanelRead(async timeout=>{
  calls.push(timeout);
  if(calls.length===1){clock+=3000;throw new ReportError('seller-401');}
  return report;
 },async ms=>{clock+=ms;},()=>clock);
 assert.deepEqual(calls,[130000,121000]);
 assert.equal(result,report);
 for(const reason of ['seller-401','seller-login','seller-403','wrong-seller','seller-429','invalid-report']){
  let reads=0;
  await assert.rejects(recoverPanelRead(async()=>{reads++;throw new ReportError(reason);},async()=>{}),{message:reason});
  assert.equal(reads,reason==='seller-401'?2:1);
 }
 await assert.rejects(recoverPanelRead(async()=>{clock+=100000;throw new ReportError('seller-401');},async()=>assert.fail(),()=>clock),/seller-401/);
});

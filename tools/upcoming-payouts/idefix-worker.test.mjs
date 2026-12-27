import test from 'node:test';
import assert from 'node:assert/strict';
import {synchronize,workerApi,readPanel,scheduleDelay,receiptWindow} from './idefix-worker.mjs';

const date=n=>new Date(Date.now()+n*86400000).toISOString().slice(0,10);
const row={date:date(2),amountCents:500};
const source={store:'fiesta',identity:'123',connection:'77:5'};
const result={ok:true,rows:[row],observedAt:Math.floor(Date.now()/1000)};

test('scheduled calls are staggered and bounded; ambiguous receipts never replay',async()=>{
 assert.deepEqual(['fiesta','terzioglu','vizyona'].map(scheduleDelay),[0,7000,14000]);
 assert.throws(()=>scheduleDelay('unknown'),/store/);
 assert.deepEqual([0,62000,85001,140000,175000,200000].map(receiptWindow),[90000,90000,89999,35000,0,0]);
 const calls=[];
 const send=async(url,o)=>{calls.push(o.body);throw new DOMException('private','TimeoutError');};
 const payload={store:'vizyona',rows:[row]};
 await assert.rejects(workerApi('a'.repeat(64),send,()=>20000)(payload),{message:'portal-receipt-timeout'});
 await assert.rejects(workerApi('a'.repeat(64),send,()=>173000)(payload),{message:'portal'});
 assert.deepEqual(calls,[JSON.stringify(payload)]);
});

test('one read per store, no extra fields, zero entries omitted',async()=>{
 for(const store of ['fiesta','terzioglu','vizyona']){
  const calls=[];
  let reads=0;
  const api=async body=>{calls.push(body);return body.mode?{...source,store}:{accepted:true,count:1};};
  const read=async id=>{reads++;assert.equal(id,source.identity);return {...result,rows:[{...row,extra:1},{date:date(3),amountCents:0}]};};
  assert.deepEqual(await synchronize(store,api,read),{status:'updated',count:1});
  assert.equal(reads,1);
  assert.deepEqual(calls,[{mode:'config'},{...source,store,rows:[row],observedAt:result.observedAt}]);
 }
});

test('check mode does not submit and refuses an empty panel',async()=>{
 const api=async body=>{assert.deepEqual(body,{mode:'config'});return source;};
 assert.deepEqual(await synchronize('fiesta',api,async()=>result,true),{status:'checked',count:1});
 for(const patch of [{ok:false},{observedAt:0},{rows:[]},{rows:[row,row]},{rows:[{...row,amountCents:0}]},
  {rows:[{...row,date:date(-2)}]},{rows:[{...row,date:date(183)}]},{rows:[{...row,amountCents:-5}]},{rows:[null]}]){
  await assert.rejects(synchronize('fiesta',api,async()=>({...result,...patch})),/unverified/);
 }
});

test('wrong seller, store, route or receipt fails closed',async()=>{
 await assert.rejects(synchronize('other',async()=>source),/store/);
 await assert.rejects(synchronize('vizyona',async()=>source),/scope/);
 await assert.rejects(synchronize('fiesta',async()=>source,async()=>result),/receipt/);
 await assert.rejects(readPanel({goto:async()=>({ok:()=>true}),url:()=> 'https://satici.idefix.com/login'},'123'),/seller-login/);
 const evaluate=async (fn,id)=>typeof fn==='string'?null:String(fn).includes('omnigoReadPayouts')?result:false;
 await assert.rejects(readPanel({goto:async()=>({ok:()=>true}),url:()=> 'https://satici.idefix.com/finance/future-estimated-payments',evaluate},'123'),/wrong-seller/);
});

test('scoped request, no redirects, no leaked response',async()=>{
 assert.throws(()=>workerApi('test'),/credential/);
 const key='b'.repeat(64);
 let seen;
 const api=workerApi(key,async(url,options)=>{seen={url,...options};throw Error('private');});
 await assert.rejects(api({mode:'config'}),{message:'portal'});
 assert.equal(seen.url,'https://yonetim.omnigoglobal.com/api/idefix-panel-worker');
 assert.equal(seen.headers['X-Omnigo-Idefix'],key);
 assert.equal(seen.redirect,'error');
 assert.equal(seen.method,'POST');
});

test('seller auth, network and seller page states remain distinct and sanitized',async()=>{
 const page={
  url:()=> 'https://satici.idefix.com/finance/future-estimated-payments',
  goto:async()=>({ok:()=>true,status:()=>200}),
  evaluate:async fn=>String(fn).includes('omnigoReadPayouts')?{ok:false,message:'private seller information'}:true
 };
 await assert.rejects(readPanel(page,'123'),{message:'invalid-report'});
 const locator=()=>({first:()=>({isVisible:async()=>true})});
 await assert.rejects(readPanel({...page,locator},'123'),{message:'seller-login'});
 for(const [status,code] of [[401,'401'],[403,'403'],[429,'429'],[504,'5xx']]){
  await assert.rejects(readPanel({...page,goto:async()=>({status:()=>status})},'123'),{message:'seller-'+code});
 }
 await assert.rejects(readPanel({...page,goto:async()=>{throw Error('net::ERR_CONNECTION_RESET private');}},'123'),{message:'seller-network'});
 await assert.rejects(readPanel({...page,url:()=> 'https://satici.idefix.com/reports'},'123'),{message:'panel-route'});
});

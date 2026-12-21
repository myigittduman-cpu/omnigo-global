import test from 'node:test';
import assert from 'node:assert/strict';
import {setImmediate as flush} from 'node:timers/promises';
import {mountProductStockField} from '../public/product-stock-field.js';
import {stockRequest,storeSaleCommand} from '../public/stock-request-recovery.js';
import {stockReceiptId} from '../public/marketplace-stock-list-action.js';
import {uncertainApiOutcome} from '../public/api-response.js';

function setup(t,reply,{offline=false}={}){
 const calls=[],delays=[],events=new EventTarget();
 const network={onLine:!offline};
 for(const [key,value] of Object.entries({navigator:network,addEventListener:events.addEventListener.bind(events),removeEventListener:events.removeEventListener.bind(events)})){
  const original=Object.getOwnPropertyDescriptor(globalThis,key);
  Object.defineProperty(globalThis,key,{value,configurable:true});
  t.after(()=>original?Object.defineProperty(globalThis,key,original):delete globalThis[key]);
 }
 t.mock.method(globalThis,'setTimeout',(fn,delay)=>{delays.push(delay);queueMicrotask(fn);return 0;});
 t.mock.method(globalThis,'fetch',async(url,{method,body,signal})=>{
  const params=new URL(url,'https://local.invalid').searchParams;
  const payload=body?JSON.parse(body):null;
  const id=payload?.requestId??params.get('requestId');
  calls.push({method,id,company:params.get('company'),payload,signal});
  return reply(method,id,calls.length);
 });
 const input={setCustomValidity(){},addEventListener(){}},controls={};
 const form={isConnected:true,elements:{stockQuantity:input},querySelector:key=>controls[key]??={},closest:()=>null};
 const item={key:'card',quantity:5,version:4,sourceVersion:'source'};
 const saved=[];
 let current=true;
 globalThis.document={createElement:()=>form};
 const field=mountProductStockField({replaceChildren(){}},item,{company:2,settings:{mode:'horoz'},
  current:()=>current,onSaved:(...args)=>saved.push(args)});
 delete globalThis.document;
 input.value='7';
 const submit=()=>form.onsubmit({preventDefault(){}});
 const online=()=>{network.onLine=true;events.dispatchEvent(new Event('online'));};
 return {calls,delays,submit,online,field,form,input,saved,item,switchCompany:()=>{current=false;}};
}

const done=(requestId,extra={})=>Response.json({requestId,state:'done',stock:{quantity:7,version:5},...extra});
for(const status of [200,201,202])test('Truncated '+status+' resolves via one read of the original stock receipt',async t=>{
 const transfer={requestId:'transfer',done:false,lines:[]};
 const f=setup(t,(method,id)=>method==='POST'?new Response('{"state":',{status}):done(id,{marketplaceTransfer:transfer}));
 assert.equal(await f.submit(),true);
 assert.deepEqual(f.calls.map(c=>c.method),['POST','GET']);
 assert.ok(f.calls[0].id);
 assert.ok(f.calls.every(c=>c.id===f.calls[0].id&&c.company==='2'));
 assert.equal(f.field.dirty(),false);
 assert.deepEqual(f.saved,[[{quantity:7,version:5},transfer]]);
});

test('Offline interruption, duplicate online events and a pending receipt never duplicate a write',async t=>{
 const f=setup(t,(method,id,n)=>{
  if(method==='POST')throw new TypeError('Offline');
  if(n===2)return Response.json({requestId:id,state:'pending'});
  if(n===3)return new Response('',{status:503});
  return done(id);
 },{offline:true});
 const result=f.submit();await flush();
 assert.equal(f.calls.length,1);
 assert.equal(await f.submit(),false);
 f.online();f.online();
 assert.equal(await result,true);
 assert.deepEqual(f.calls.map(c=>c.method),['POST','GET','GET','GET']);
 assert.equal(new Set(f.calls.map(c=>c.id)).size,1);
 assert.equal(f.saved.length,1);
});

for(const change of ['dispose','tenant','unmount'])test('No recovery in a stale form after '+change,async t=>{
 const f=setup(t,()=>{throw new TypeError('Offline');},{offline:true});
 const result=f.submit();await flush();
 if(change==='dispose')f.field.dispose();
 if(change==='tenant')f.switchCompany();
 if(change==='unmount')f.form.isConnected=false;
 f.online();
 assert.equal(await result,false);
 assert.equal(f.calls.length,1);
 assert.equal(f.saved.length,0);
 assert.equal(f.item.quantity,5);
});

test('A rejected write is final. A different receipt or repeated unreadable responses preserve the frozen request',async t=>{
 const f=setup(t,(method,id,n)=>{
  if(n===1)return Response.json({error:'Conflict'},{status:409});
  if(n===2)return new Response('{"requestId":');
  if(method==='GET'&&n<7)return done('unrelated-id');
  return done(id);
 });
 assert.equal(await f.submit(),false);
 assert.equal(f.calls.length,1);
 assert.equal(f.input.disabled,false);
 assert.equal(await f.submit(),false);
 assert.equal(f.calls.length,6);
 assert.equal(f.input.disabled,true);
 assert.equal(f.saved.length,0);
 assert.equal(await f.submit(),true);
 assert.notEqual(f.calls[0].id,f.calls[1].id);
 assert.equal(f.calls[6].method,'GET');
 assert.equal(f.calls[1].id,f.calls[6].id);
});

test('A WAN outage with navigator still online backs off to 30 seconds until the receipt is readable',async t=>{
 const f=setup(t,(method,id,n)=>{
  if(n<11)throw new TypeError('Failed to fetch');
  return done(id);
 });
 assert.equal(await f.submit(),true);
 assert.deepEqual(f.delays,[500,1000,2000,4000,8000,16000,30000,30000,30000,30000]);
 assert.equal(f.calls.filter(c=>c.method==='POST').length,1);
 assert.equal(new Set(f.calls.map(c=>c.id)).size,1);
});

test('A permanently missing receipt stops after four reads. Checking again never resubmits',async t=>{
 const f=setup(t,method=>method==='POST'?new Response(''):Response.json({error:'Not found'},{status:404}));
 assert.equal(await f.submit(),false);
 assert.equal(f.calls.length,5);
 assert.equal(await f.submit(),false);
 assert.equal(f.calls.length,6);
 assert.equal(f.calls.filter(c=>c.method==='POST').length,1);
 assert.equal(f.saved.length,0);
});

test('The legacy deferred transfer continues only when explicitly required by the server',async t=>{
 const f=setup(t,(method,id,n)=>{
  if(n===1)return Response.json({requestId:id,state:'pending'});
  if(method==='GET')return done(id,{marketplaceTransferRequired:true});
  return done(id,{marketplaceTransfer:{requestId:'one-transfer'}});
 });
 assert.equal(await f.submit(),true);
 assert.deepEqual(f.calls.map(c=>c.method),['POST','GET','POST']);
 assert.deepEqual(f.calls[0].payload,f.calls[2].payload);
 assert.equal(f.saved.length,1);
});

test('Permission loss stops recovery immediately. Cancellation never starts a lookup.',async t=>{
 const f=setup(t,(method,id)=>method==='GET'?Response.json({error:'Denied'},{status:403}):new Response('',{status:202}));
 const path='/inventory/active-marketplace-stock?company=2';
 await assert.rejects(stockRequest({path,body:{requestId:'id'},confirmed:true,statusPath:path+'&transfer=card&requestId=id',
  valid:r=>r.requestId==='id',alive:()=>true,signal:new AbortController().signal}),e=>e.status===403&&uncertainApiOutcome(e));
 assert.deepEqual(f.calls.map(c=>c.method),['POST','GET']);
 assert.equal(uncertainApiOutcome({cancelled:true}),false);
});

test('Stock receipt lookup uses the server channel identity for each supported provider',()=>{
 for(const [code,label] of Object.entries({hepsiburada:'Hepsiburada',n11:'n11',pttavm:'PTT AVM',idefix:'idefix',koctas:'Koçtaş',
  trendyol:'Trendyol',pazarama:'Pazarama',teknosa:'Teknosa',mediamarkt:'MediaMarkt Türkiye',amazontr:'Amazon Türkiye',ciceksepeti:'Çiçeksepeti'})){
  assert.equal(stockReceiptId(label,'original-id'),'pilot:'+code+':original-id');
 }
 assert.equal(stockReceiptId('Shopify','original-id'),null);
});

for(const mode of ['store_sale','store_return'])test(mode+' keeps the original command through a lost receipt and manual check',async t=>{
 const f=setup(t,(method,id,n)=>{
  if(n===1)return new Response('{"state":"done"');
  if(n<=5)return Response.json({error:'Not found'},{status:404});
  if(n===6)return Response.json({state:'pending',result:null});
  return Response.json({state:'done',result:{quantity:3}});
 });
 const requestId='original-store-command';
 const command=storeSaleCommand({requestId,alive:()=>true,signal:new AbortController().signal,checking:()=>{},
  endpoint:path=>'/inventory'+path+(path.includes('?')?'&':'?')+'company=2'});
 await assert.rejects(command.send({requestId,mode,amount:1}),e=>e.status===404);
 assert.equal(command.readOnly(),true);
 assert.equal((await command.send({requestId,mode,amount:2})).state,'pending');
 assert.equal((await command.send()).state,'done');
 assert.ok(f.calls.every(call=>call.company==='2'&&call.id===requestId));
 assert.equal(f.calls.filter(call=>call.method==='POST').length,1);
 assert.equal(f.calls[0].payload.amount,1);
});

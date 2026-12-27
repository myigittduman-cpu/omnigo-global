import test from 'node:test';
import assert from 'node:assert/strict';
import {api} from '../public/api.js';
import {invalidateTransferPages,pageSnapshot,clearPageSnapshots} from '../public/workspace-page-cache.js';
import {startWorkspaceSync} from '../public/workspace-sync.js';

test('Transfer invalidation preserves navigation and does not evict another store',()=>{
 for(const view of ['orders','returns','delivery','payments','analytics','inbox','shopify-orders']){
  const cached=company=>pageSnapshot({user:{id:9,role:'client'},company},view,['page','data','report','inboxData']);
  for(const id of [2,4])cached(id).save({page:3,data:[id],report:{id},inboxData:[id]});
  invalidateTransferPages(2);
  const a={},b={};cached(2).restore(a);cached(4).restore(b);
  assert.deepEqual(a,{page:3});assert.deepEqual(b.data,[4]);
 }
 clearPageSnapshots();
});

test('Late GET is re-read after a commit, never replay a write',async t=>{
 let calls=0;
 t.mock.method(globalThis,'fetch',async()=>{
  calls++;
  if(calls===1)invalidateTransferPages(4);
  return Response.json({value:calls});
 });
 assert.equal((await api('/orders?company=4')).value,2);
 assert.equal((await api('/orders?company=4','POST',{}, {confirmed:true})).value,3);
 assert.equal(calls,3);
});

test('A changed transfer alone refreshes after the user finishes editing',async t=>{
 let tick,stamp=1,editing=false,reads=0,time=10000;
 t.mock.method(Date,'now',()=>time);
 const state={company:4,user:{id:9},view:'orders'};
 const mocks={document:{hidden:false,addEventListener(){},querySelector:()=>editing?{}:null},window:{addEventListener(){}},navigator:{onLine:true},setTimeout:fn=>{tick=fn;return 1;},clearTimeout(){},fetch:async()=>Response.json({revision:1,transferRevision:stamp})};
 for(const [key,value] of Object.entries(mocks)){
  const old=Object.getOwnPropertyDescriptor(globalThis,key);
  Object.defineProperty(globalThis,key,{value,configurable:true});
  t.after(()=>old?Object.defineProperty(globalThis,key,old):delete globalThis[key]);
 }
 const stop=startWorkspaceSync({state,isSignedIn:()=>true,refresh:async()=>{reads++;}});
 await tick();assert.equal(reads,1);
 stamp++;time+=6500;editing=true;await tick();assert.equal(reads,1);
 editing=false;await tick();assert.equal(reads,2);
 await tick();assert.equal(reads,2);stop();
});

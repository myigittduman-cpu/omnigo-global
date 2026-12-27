import test from 'node:test';
import assert from 'node:assert/strict';
import {bindReturns} from '../public/returns.js';
import {bindDelivery} from '../public/delivery.js';
import {pageSnapshot} from '../public/workspace-page-cache.js';

const flush=()=>new Promise(resolve=>setImmediate(resolve));
const response=(status,body={error:'Liste alınamadı'})=>({status,ok:status===200,json:async()=>body});
function fixture(t,view,company,fetch){
 const state={company,user:{role:'admin',id:10},view,data:{storeMarketplaces:['n11','Trendyol']}};
 const root={isConnected:true,innerHTML:'',querySelector:()=>null,querySelectorAll:()=>[],
  addEventListener(){},setAttribute(){},removeAttribute(){}};
 const globals={document:{activeElement:null,querySelector:()=>null,addEventListener(){},createElement:()=>({}),head:{append(){}}},
  window:{addEventListener(){},dispatchEvent(){}},MutationObserver:class{observe(){}disconnect(){}},fetch,setTimeout:()=>0};
 for(const [name,value] of Object.entries(globals)){
  const old=Object.getOwnPropertyDescriptor(globalThis,name);
  Object.defineProperty(globalThis,name,{value,configurable:true});
  t.after(()=>{if(old)Object.defineProperty(globalThis,name,old);else delete globalThis[name];});
 }
 return {state,root,app:{querySelector:()=>root}};
}

for(const status of [401,403,404])test('returns remove cached rows after HTTP '+status,async t=>{
 const {state,root,app}=fixture(t,'returns',status,async()=>response(status));
 const cache=pageSnapshot(state,'returns',['data']);
 cache.save({data:{items:[{provider:'n11',type:'return',orderNumber:'PREVIOUS'}],total:1}});
 bindReturns(app,state);
 assert.match(root.innerHTML,/PREVIOUS/);
 await flush();
 assert.doesNotMatch(root.innerHTML,/PREVIOUS/);
 const saved={};cache.restore(saved);
 assert.equal(saved.data,null);
});

test('failed delivery scope retry cannot cache or render rows from the old city',async t=>{
 const requests=[];
 const {state,root,app}=fixture(t,'deliveries',16,async url=>{
  requests.push(url);
  return requests.length===1?response(200,{cities:[{name:'Bursa',count:1}],items:[{orderNumber:'OLD-CITY'}]}):response(500);
 });
 bindDelivery(app,state);await flush();
 assert.equal(requests.length,2);
 assert.match(requests[1],/city=Bursa/);
 assert.doesNotMatch(root.innerHTML,/OLD-CITY/);
 const saved={};pageSnapshot(state,'delivery',[]).restore(saved);
 assert.equal(saved.city,'Bursa');
 assert.equal(saved.data,null);
});

test('question list survives same-filter network errors but never crosses provider filters',async t=>{
 let status=200;
 const {state}=fixture(t,'inbox',17,async()=>status===200?
  response(200,{available:true,items:[{id:9,provider:'n11',question:'OLD-QUESTION'}]}):response(status));
 const {loadInbox,inboxContent}=await import('../public/inbox.js');
 state.inboxProvider='n11';
 await loadInbox(state);
 assert.equal(state.inboxData.items[0].id,9);
 status=500;
 await loadInbox(state);
 assert.equal(state.inboxData.items[0].id,9);
 state.inboxProvider='trendyol';
 await loadInbox(state);
 assert.equal(state.inboxData,null);
 assert.doesNotMatch(inboxContent(state),/OLD-QUESTION/);
});

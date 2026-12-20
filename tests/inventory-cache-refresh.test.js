import test from 'node:test';
import assert from 'node:assert/strict';
import {api} from '../public/api.js';
import {clearPageSnapshots,pageSnapshot,watchStockChanges} from '../public/workspace-page-cache.js';
import {createNavigationPrefetch,navigationRead,takeNavigationRead} from '../public/navigation-prefetch.js';

const workspace=(role='admin')=>({user:{id:3,role},company:4,view:'overview',data:{workspaceAccess:{version:1}}});
const save=()=>api('/inventory/product-stock?company=4','POST',{version:1},{confirmed:true});
function setup(t){
 clearPageSnapshots();
 t.after(()=>clearPageSnapshots());
 t.mock.method(globalThis,'fetch',async()=>Response.json({ok:true}));
}

test('Ürün yazımı öncesi başlayıp sonra dönen stok önizlemesi iki rolde de saklanmaz',async t=>{
 setup(t);
 for(const role of ['admin','client'])for(const view of ['stockCards','inventory']){
  const state=workspace(role),pending=Promise.withResolvers();
  let calls=0;
  const warm=createNavigationPrefetch({state,canOpen:()=>true,request:()=>++calls===1?pending.promise:Promise.resolve({quantity:2})});
  const first=warm(view);
  await save();
  pending.resolve({quantity:6});
  assert.equal(await first,false);
  const cache=pageSnapshot(state,view,['data']);
  assert.equal(cache.available(),false);
  assert.equal(await warm(view),true);
  const model={};
  assert(cache.restore(model));
  assert.equal(model.data.quantity,2);
  await save();
  assert.equal(cache.available(),false);
  assert.equal(await warm(view),true,'Yazım sonrası eski zaman sınırı tekrar okumayı engellemez.');
  clearPageSnapshots();
 }
});

test('Dosya Merkezi eski isteği devralmaz, devraldıysa değişiklikten sonra gelen cevabı yeniler',async t=>{
 setup(t);
 for(const claimed of [false,true]){
  const state=workspace(),pending=Promise.withResolvers();
  const cache=pageSnapshot(state,'fileCenter',['data']);
  const warm=createNavigationPrefetch({state,canOpen:()=>true,request:()=>pending.promise});
  const request=warm('fileCenter'),path=navigationRead(state,'fileCenter').path;
  state.view='fileCenter';
  const calls=[];
  const inFlight=claimed?cache.readCurrent(first=>{
   calls.push(first);
   return first?takeNavigationRead(state,'fileCenter',path):Promise.resolve({quantity:2});
  },()=>true):null;
  await save();
  assert.equal(takeNavigationRead(state,'fileCenter',path),null);
  cache.save({data:{quantity:6}});
  assert.equal(cache.available(),false);
  pending.resolve({quantity:6});
  assert.equal(await request,false);
  if(inFlight){
   assert.equal((await inFlight).quantity,2);
   assert.deepEqual(calls,[true,false]);
   assert.equal(cache.stale(),false);
  }
 }
});

test('Eski şirket veya iptal edilmiş okuma tekrar denenmez, yetki hatası maskelenmez',async t=>{
 setup(t);
 const other=pageSnapshot({...workspace(),company:7},'inventory',['data']);
 const active=pageSnapshot(workspace(),'inventory',['data']);
 let calls=0,alive=true;
 const read=active.readCurrent(async()=>{calls++;await save();alive=false;return {quantity:7};},()=>alive);
 assert.equal(await read,undefined);
 assert.equal(calls,1);
 assert.equal(active.stale(),true);
 assert.equal(other.stale(),false);
 const denied=Object.assign(new Error('Yasak'),{status:403});
 await assert.rejects(active.readCurrent(async()=>{calls++;await save();throw denied;},()=>true),denied);
 assert.equal(calls,2);
});

test('Sadece başarılı ürün yazımları doğru mağazaya tek yenileme sinyali gönderir',async t=>{
 setup(t);
 const previous=globalThis.window;
 globalThis.window=new EventTarget();
 t.after(()=>{if(previous===undefined)delete globalThis.window;else globalThis.window=previous;});
 t.mock.timers.enable({apis:['setTimeout']});
 const calls=[],events=[];
 window.addEventListener('omnigo-inventory-changed',e=>events.push(e.detail));
 const stop=watchStockChanges(4,()=>calls.push(4));
 const stopOther=watchStockChanges(7,()=>calls.push(7));
 await api('/inventory?company=4');
 await api('/notifications/read-all?company=4','POST',{}, {confirmed:true});
 assert.equal(events.length,0);
 await save();
 await api('/inventory/listing-sale?card=1&company=4','POST',{confirmed:true},{confirmed:true});
 assert.deepEqual(events,[{company:4},{company:4}]);
 t.mock.timers.tick(100);
 assert.deepEqual(calls,[4]);
 t.mock.method(globalThis,'fetch',async()=>Response.json({error:'Çakışma'},{status:409}));
 await assert.rejects(save());
 assert.equal(events.length,2);
 clearPageSnapshots('/inventory/commands?company=7');
 stopOther();stop();
 t.mock.timers.tick(100);
 assert.deepEqual(calls,[4]);
});

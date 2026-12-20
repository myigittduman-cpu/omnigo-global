import test from 'node:test';
import assert from 'node:assert/strict';
import {api} from '../public/api.js';
import {clearPageSnapshots,pageSnapshot,watchStockChanges,invalidateStockPages,createPageHistory,watchStockTable} from '../public/workspace-page-cache.js';
import {createNavigationPrefetch,navigationRead,takeNavigationRead} from '../public/navigation-prefetch.js';

const workspace=(role='admin')=>({user:{id:3,role},company:4,view:'overview',data:{workspaceAccess:{version:1}}});
const save=()=>api('/inventory/product-stock?company=4','POST',{version:1},{confirmed:true});

test('Workspace back remembers visited pages, filters and tabs but never crosses a store change',t=>{
 setup(t);
 const state=workspace(),history=createPageHistory(state),any=()=>true;
 state.overviewSections={tab:'top',channel:'n11',company:4};
 const move=(view,returning)=>{
  const from=history.capture(17,20);
  state.view=view;history.commit(from,returning);
 };
 move('fileCenter');
 pageSnapshot(state,'fileCenter',['query','filter','page','data','fileCenterTab']).save({query:'test',page:2,data:['old'],fileCenterTab:'products'});
 move('stockCards');move('stockCards');
 const previous=history.previous(any);
 assert.equal(previous.view,'fileCenter');
 assert.deepEqual(previous.position,{query:'test',page:2,fileCenterTab:'products'});
 assert.equal(history.previous(any),previous);
 move('fileCenter',previous);
 assert.equal(history.previous(any).overview.channel,'n11');
 move('orders');move('stockCards');
 assert.equal(history.previous(page=>page!=='orders').view,'fileCenter');
 state.contextRevision=2;
 assert.equal(history.previous(any),undefined);
 move('inventory');state.company=9;
 assert.equal(history.previous(any),undefined);
});

test('Remote stock checkpoints invalidate only this store, keep filters and force an in-flight read to retry',async t=>{
 setup(t);
 for(const view of ['inventory','fileCenter','stockCards','financeProfitability']){
  const fields=['page','data','report','fileCenterTab'];
  const state=workspace(),cache=pageSnapshot(state,view,fields),other=pageSnapshot({...state,company:2},view,fields);
  const row={page:4,data:[{quantity:3}],report:{cost:45},fileCenterTab:'products'};
  cache.save(row);other.save(row);
  const read=cache.readCurrent(async first=>{if(first)invalidateStockPages(4);return first?3:2;},()=>true);
  const fresh={},untouched={};cache.restore(fresh);other.restore(untouched);
  assert.deepEqual(fresh,{page:4,fileCenterTab:'products'});
  assert.deepEqual(untouched,row);
  assert.equal(await read,2);
 }
});

test('Protected edits defer refresh until safe, and removed tables unsubscribe',t=>{
 setup(t);
 t.mock.timers.enable({apis:['setTimeout']});
 const prior=globalThis.window,observer=globalThis.MutationObserver;
 globalThis.window=new EventTarget();
 let removed,ready=false,reads=0;
 globalThis.MutationObserver=class{constructor(fn){removed=fn;}observe(){}disconnect(){}};
 t.after(()=>{globalThis.window=prior;globalThis.MutationObserver=observer;});
 const root={isConnected:true,ownerDocument:{body:{}}};
 watchStockTable(root,4,{pending:()=>true,ready:()=>ready,refresh:()=>{reads++;}});
 invalidateStockPages(4);t.mock.timers.tick(90);assert.equal(reads,0);
 ready=true;t.mock.timers.tick(500);assert.equal(reads,1);
 invalidateStockPages(4);root.isConnected=false;removed();t.mock.timers.tick(500);assert.equal(reads,1);
});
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

test('Opening the default page from the menu preserves a distinct route back to the menu',()=>{
 for(const role of ['admin','client']){
  const state=workspace(role),history=createPageHistory(state),allowed=()=>true;
  const visit=(view,returning)=>{
   const from=history.capture(30,60);
   state.view=view;history.setFullPage(returning?.fullPage??true);
   history.commit(from,returning);
  };
  assert.equal(history.fullPage(),false);
  visit('overview');
  assert.equal(history.fullPage(),true);
  visit('orders');
  const full=history.previous(allowed);
  assert.equal(full.view,'overview');
  assert.equal(full.fullPage,true);
  visit(full.view,full);
  const menu=history.previous(allowed);
  assert.equal(menu.view,'overview');
  assert.equal(menu.fullPage,false);
  visit(menu.view,menu);
  assert.equal(history.fullPage(),false);
  assert.equal(history.previous(allowed),undefined);
  visit('returns');state.company++;
  assert.equal(history.fullPage(),false);
  assert.equal(history.previous(allowed),undefined);
 }
});

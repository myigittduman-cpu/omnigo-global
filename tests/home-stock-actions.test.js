import test from 'node:test';
import assert from 'node:assert/strict';
import {homeStockActions,openHomeStockAction} from '../public/home-stock-actions.js';
import {inventoryImportDashboardButton} from '../public/inventory-import-dashboard-view.js';
import {stockCardsView} from '../public/stock-cards-view.js';

const workspace=(role='admin')=>({
 company:5,user:{role,id:9,...(role==='client'?{companyId:5}:{})},view:'overview',
 data:{company:{id:5},inventoryLayout:{settings:{mode:'marketplace',marketplaceStockReadOnly:true},newProductWorkflow:true},
  workspaceAccess:{pages:{inventory:'shown'},grants:{inventory:{view:true,viewMovements:true}}}}
});
const ids=state=>homeStockActions(state).map(action=>action.id);
const groups={
 products:['cards','card','product','xml'],
 markets:['status','listing','sale','templates'],
 categories:['categories','category-add','category-products','category-edit'],
 stock:['settings','history','reports']
};
const all=Object.values(groups).flat();

test('Yönetici ana ekranı her stok modelinde stok menüsündeki işlemlerin tümünü birer kez sunar',()=>{
 const state=workspace();
 for(const newProductWorkflow of [true,false]){
  for(const mode of ['store','marketplace','both','horoz']){
   const layout={newProductWorkflow,settings:{mode}};
   state.data.inventoryLayout=layout;
   const menu=stockCardsView({admin:true,section:'menu',layout})+inventoryImportDashboardButton({},true,true);
   const captions=[...menu.matchAll(/<button [^>]*aria-label="([^"]+)"/g)].map(match=>match[1]);
   assert.deepEqual(homeStockActions(state).map(action=>action.label),captions);
  }
 }
});

test('Ana ekran stok işlemleri etkin iş akışı ve stok modeliyle aynı yetkiyi kullanır',()=>{
 const state=workspace();
 const actions=homeStockActions(state);
 assert.deepEqual(ids(state),all);
 assert.equal(new Set(actions.map(action=>action.label)).size,15);
 for(const [group,expected] of Object.entries(groups)){
  assert.deepEqual(actions.filter(action=>action.group===group).map(action=>action.id),expected);
 }
 state.data.inventoryLayout.newProductWorkflow=false;
 assert.deepEqual(ids(state),all.filter(id=>!['product','listing','sale','card'].includes(id)));
 state.data.inventoryLayout.settings={mode:'store'};
 assert.deepEqual(ids(state),all.filter(id=>!['listing','sale'].includes(id)).map(id=>id==='product'?'legacy':id));
 state.data.workspaceAccess.pages.inventory='hidden';
 assert.deepEqual(ids(state),[]);
 state.data.workspaceAccess.pages.inventory='shown';
 state.data.workspaceAccess.grants.inventory.view=false;
 assert.deepEqual(ids(state),[]);
});

test('Müşteride yönetici kısayolları açılmaz ve hareket yetkisi yeniden kontrol edilir',async()=>{
 const state=workspace('client');
 assert.deepEqual(ids(state),['history']);
 const unexpected=()=>assert.fail('An administrator-only section was called');
 for(const id of [...all,'legacy','unknown'].filter(id=>id!=='history')){
  assert.equal(await openHomeStockAction(id,state,()=>true,unexpected),false);
 }
 state.data.workspaceAccess.grants.inventory.viewMovements=false;
 assert.deepEqual(ids(state),[]);
 assert.equal(await openHomeStockAction('history',state),false);
 state.data.workspaceAccess.grants.inventory.viewMovements=true;
 state.user.companyId=2;
 assert.deepEqual(ids(state),[]);
});

test('Stok bölümleri ara menü açmadan yönlendirilir ve yetki değişikliği erişimi durdurur',async t=>{
 const state=workspace(),navigate=t.mock.fn(async section=>section!=='categories');
 t.mock.method(globalThis,'fetch',()=>assert.fail('Section loading belongs to the destination'));
 for(const id of ['cards','categories','settings']){
  assert.equal(await openHomeStockAction(id,state,()=>true,navigate),id!=='categories');
 }
 assert.deepEqual(navigate.mock.calls.map(call=>call.arguments),[['cards'],['categories'],['settings']]);
 state.data.workspaceAccess.grants.inventory.view=false;
 for(const id of all)assert.equal(await openHomeStockAction(id,state,()=>true,navigate),false);
 assert.equal(navigate.mock.callCount(),3);
});

test('Kategori seçimi yalnız etkin mağazadan okunur ve geç kalan yanıt ekrana dönmez',async t=>{
 const state=workspace();
 const read=t.mock.method(globalThis,'fetch',async(path,options)=>{
  const url=new URL(path,'https://example.invalid');
  assert.equal(url.pathname,'/api/inventory/categories');
  assert.equal(url.searchParams.get('company'),'5');
  assert.equal(options.method,'GET');
  assert.equal(options.cache,'no-store');
  state.contextRevision=(state.contextRevision||0)+1;
  return Response.json({items:[{id:'x',path:'X'}]});
 });
 for(const id of ['category-add','category-edit','category-products','templates']){
  assert.equal(await openHomeStockAction(id,state,()=>true,()=>assert.fail('Stale category'),'x'),false);
 }
 assert.equal(read.mock.callCount(),4);
});

test('Başka stok işlemine geçildiğinde önceki kategori seçimi iptal edilir',{timeout:2000},async t=>{
 const state=workspace();
 const start=Promise.withResolvers(),response=Promise.withResolvers();
 t.mock.method(globalThis,'fetch',async()=>{start.resolve();return response.promise;});
 const category=openHomeStockAction('templates',state);
 await start.promise;
 assert.equal(await openHomeStockAction('cards',state,()=>true,async()=>true),true);
 response.resolve(Response.json({items:[{id:'x',path:'X'}]}));
 assert.equal(await category,false);
});

test('Kategori hatası aktarılır ve aynı işlem yeniden denenebilir',async t=>{
 const state=workspace();
 const read=t.mock.method(globalThis,'fetch',async()=>Response.json({error:'Kategori yüklenemedi'},{status:503}));
 for(let i=0;i<2;i++)await assert.rejects(openHomeStockAction('category-add',state),/Kategori yüklenemedi/);
 assert.equal(read.mock.callCount(),2);
});

test('Hesap değişirken önceki mağazanın stok işlemleri gösterilmez',async()=>{
 for(const role of ['admin','client']){
  const state=workspace(role);
  assert.equal(await openHomeStockAction('history',state,()=>false),false);
  state.company=6;
  assert.deepEqual(ids(state),[]);
  assert.equal(await openHomeStockAction('history',state),false);
  state.data=null;
  assert.deepEqual(ids(state),[]);
 }
});

test('Rapor ilk açılışta mağazadan güncel okunur, geç gelen sonuç yeni sayfanın üzerine açılmaz',async t=>{
 const state=workspace();
 const change=[()=>state.contextRevision=1,()=>state.view='orders',()=>state.data.workspaceAccess.pages.inventory='hidden'];
 const read=t.mock.method(globalThis,'fetch',async(path,options)=>{
  const url=new URL(path,'https://example.invalid');
  assert.equal(url.pathname,'/api/inventory');
  assert.equal(url.searchParams.get('company'),'5');
  assert.equal(options.method,'GET');
  assert.equal(options.cache,'no-store');
  change.shift()();
  return Response.json({connectionImports:[]});
 });
 for(let i=0;i<3;i++)assert.equal(await openHomeStockAction('reports',state),false);
 assert.equal(read.mock.callCount(),3);
});

test('Rapor yüklenemediğinde hata iletilir ve aynı kısayol tekrar kullanılabilir',async t=>{
 const state=workspace();
 const read=t.mock.method(globalThis,'fetch',async()=>Response.json({error:'Rapor yüklenemedi'},{status:503}));
 for(let i=0;i<2;i++)await assert.rejects(openHomeStockAction('reports',state),/Rapor yüklenemedi/);
 assert.equal(read.mock.callCount(),2);
});

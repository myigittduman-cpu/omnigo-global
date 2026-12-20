import test from 'node:test';
import assert from 'node:assert/strict';
import {homeStockActions,openHomeStockAction} from '../public/home-stock-actions.js';

const workspace=(role='admin')=>({
 company:5,user:{role,id:9,...(role==='client'?{companyId:5}:{})},view:'overview',
 data:{company:{id:5},inventoryLayout:{settings:{mode:'marketplace',marketplaceStockReadOnly:true},newProductWorkflow:true},
  workspaceAccess:{pages:{inventory:'shown'},grants:{inventory:{view:true,viewMovements:true}}}}
});
const ids=state=>homeStockActions(state).map(action=>action.id);

test('Ana ekran stok işlemleri etkin iş akışı ve stok modeliyle aynı yetkiyi kullanır',()=>{
 const state=workspace();
 assert.deepEqual(ids(state),['status','card','listing','sale','reports','history']);
 state.data.inventoryLayout.newProductWorkflow=false;
 assert.deepEqual(ids(state),['status','reports','history']);
 state.data.inventoryLayout.settings={mode:'store'};
 assert.deepEqual(ids(state),['status','card','reports','history']);
 state.data.workspaceAccess.pages.inventory='hidden';
 assert.deepEqual(ids(state),[]);
 state.data.workspaceAccess.pages.inventory='shown';
 state.data.workspaceAccess.grants.inventory.view=false;
 assert.deepEqual(ids(state),[]);
});

test('Müşteride yönetici kısayolları açılmaz ve hareket yetkisi yeniden kontrol edilir',async()=>{
 const state=workspace('client');
 assert.deepEqual(ids(state),['history']);
 for(const id of ['status','sale','card','listing','reports','unknown'])assert.equal(await openHomeStockAction(id,state),false);
 state.data.workspaceAccess.grants.inventory.viewMovements=false;
 assert.deepEqual(ids(state),[]);
 assert.equal(await openHomeStockAction('history',state),false);
 state.data.workspaceAccess.grants.inventory.viewMovements=true;
 state.user.companyId=2;
 assert.deepEqual(ids(state),[]);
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

import test from 'node:test';
import assert from 'node:assert/strict';
import {customerPageNames,customerModuleEnabled,customerModuleChoices} from '../public/customer-modules.js';
import {portalNavigation} from '../public/portal-navigation.js';
import {workspaceNavigation} from '../public/workspace-navigation.js';
test('Fiesta lojistik menüleri gizlenirken mağaza izinleri ve diğer mağazalar korunur',()=>{
 const names={orders:'Siparişler',shipments:'Kargo Fişleri',deliveries:'Teslimatlar',cityProducts:'Şehir Dışı Ürünler'};
 const active={id:4,name:'FIESTA ANKASTRE'}, other={id:5,name:'TERZİOĞLU SHOP'};
 const snapshot={modules:{deliveries:true,shipments:true},workspaceAccess:{
  pages:{orders:'shown',deliveries:'shown',cityProducts:'shown',shipments:'shown'},
  grants:{orders:{view:true},deliveries:{view:true},cityProducts:{view:true},shipments:{view:true}},
 }};
 for(const role of ['admin','client']){
  const user={id:1,role},state={user,company:active.id,data:{...snapshot,company:active},companies:[active,other]};
  for(const render of [portalNavigation,workspaceNavigation]){
   const fiesta=render(names,state),otherStore=render(names,{...state,company:other.id});
   assert.doesNotMatch(fiesta,/data-nav="(?:deliveries|cityProducts)"/);
   assert.match(fiesta,/data-nav="shipments"/);
   assert.match(otherStore,/data-nav="deliveries"/);
   assert.doesNotMatch(otherStore,/data-nav="cityProducts"/);
  }
  assert.equal(customerModuleEnabled(state,'deliveries'),true);
  assert.equal(customerModuleEnabled(state,'cityProducts'),true);
 }
});

test('City products needs both the selected store capability and the signed-in user grant',()=>{
 const names={cityProducts:'Şehir Dışı Ürünler'};
 for(const role of ['admin','client']){
  const user={role,companyId:role==='client'?1:null};
  const state={company:1,user,data:{company:{id:1},workspaceAccess:{cityProductsAvailable:true,pages:{cityProducts:'shown'},grants:{cityProducts:{view:true}}}}};
  for(const render of [portalNavigation,workspaceNavigation,(names,state)=>workspaceNavigation(names,state,false,true)]){
   assert.match(render(names,state),/data-nav="cityProducts"/);
   const blocked=[
    {...state,company:2},
    {...state,data:{...state.data,workspaceAccess:{...state.data.workspaceAccess,cityProductsAvailable:false}}},
    {...state,data:{...state.data,workspaceAccess:{...state.data.workspaceAccess,grants:{cityProducts:{view:false}}}}}
   ];
   for(const value of blocked)assert.doesNotMatch(render(names,value),/data-nav="cityProducts"/);
  }
 }
});

test('Yeni müşteri bölümleri bağımsızdır; diğer menüler ve mevcut müşteriler korunur',()=>{
 const names={channels:'Pazaryerlerim',orders:'Siparişler',shipments:'Şehir Dışı Sevkiyat',deliveries:'Teslimat Evrakları'};
 assert.deepEqual(customerPageNames(names,{user:{role:'admin'}}),{...names,channels:'Genel bakış'});
 for(const shipments of [true,false])for(const deliveries of [true,false]){
  const state={user:{id:1,role:'admin'},data:{modules:{shipments,deliveries}}};
  assert.equal(customerModuleEnabled(state,'shipments'),shipments);assert.equal(customerModuleEnabled(state,'deliveries'),deliveries);
  assert.equal(customerModuleEnabled(state,'orders'),true);
  const portal=portalNavigation(names,state),directory=workspaceNavigation(names,state);
  for(const [page,enabled] of Object.entries({shipments,deliveries})){
   assert.equal(portal.includes('data-nav="'+page+'"'),enabled);
   const button=directory.match(new RegExp('<button[^>]*data-nav="'+page+'"[^>]*>'))?.[0];
   assert.ok(button);
   assert.equal(/\bdisabled\b/.test(button),!enabled);
  }
  for(const html of [portal,directory])assert.match(html,/data-nav="orders"/);
  const client=workspaceNavigation(names,{...state,user:{id:2,role:'client'}});assert.equal(client.includes('data-nav="shipments"'),shipments);assert.equal(client.includes('data-nav="deliveries"'),deliveries);
 }
 assert.match(customerModuleChoices(),/name="shipmentsEnabled"/);assert.match(customerModuleChoices(),/name="deliveriesEnabled"/);
});

import test from 'node:test';
import assert from 'node:assert/strict';
import {workspaceNavigation} from '../public/workspace-navigation.js';

const state={
 company:2,user:{id:1,role:'admin'},view:'overview',companies:[{id:2,name:'Test'}],
 data:{company:{id:2,name:'Test'},marketplaceQuestionsPending:4,
  workspaceAccess:{pages:{inventory:'shown'},grants:{inventory:{view:true,viewMarketplaceStocks:true}}},
  inventoryLayout:{marketplaceChannels:['n11','Hepsiburada'],newProductWorkflow:true,settings:{mode:'marketplace'}},
  operationShortcuts:{mailboxes:['example@example.test'],marketplaces:[
   {name:'n11',url:'https://so.n11.com/'},{name:'Pazarama',url:'https://example.test/off'}
  ]}
 }
};
const render=value=>workspaceNavigation({},value,false,true);

test('Ana ekranda Siparişler ve Pazaryeri Soruları yalnız Operasyon içinde görünür',()=>{
 const html=render({...state,data:{...state.data,shopifyAvailable:true}});
 const groups=Object.fromEntries([...html.matchAll(/<section class="home-group" data-menu-group="([^"]+)"[\s\S]*?<\/section>/g)]
  .map(([section,id])=>[id,[...section.matchAll(/data-nav="([^"]+)"/g)].map(m=>m[1])]));
 assert.deepEqual(groups.management,['overview','fileCenter','shopify']);
 assert.deepEqual(groups.operations.slice(0,2),['orders','inbox']);
 for(const page of ['orders','inbox'])assert.equal(Object.values(groups).flat().filter(id=>id===page).length,1);
});

test('Home cards include the enabled seller links and the same connected sellers in the product launcher',()=>{
 const result=render(state);
 assert.doesNotMatch(result,/\sstyle\s*=/i,'The production CSP disallows inline styles');
 assert.match(result,/class="home-market-hint"/);
 assert.match(result,/data-menu-group="operations"/);
 assert.match(result,/data-home-stock="status"/);
 assert.match(result,/data-question-count[^>]*>4</);
 assert.match(result,/class="home-arrow" aria-hidden="true"/);
 assert.match(result,/example@example\.test/);
 assert.match(result,/https:\/\/so\.n11\.com/);
 assert.doesNotMatch(result,/Pazarama|example\.test\/off/);
 assert.deepEqual([...result.matchAll(/data-home-market="([^"]+)"/g)].map(m=>m[1]),['Hepsiburada','n11']);
});

test('No seller panel or product logo is rendered without confirmed connections to the selected store',()=>{
 for(const value of [{...state,company:5},{...state,data:{...state.data,inventoryLayout:{}}}]){
  assert.doesNotMatch(render(value),/data-home-market=|home-sellers|home-market-hint|so\.n11\.com|example\.test\/off/);
 }
 assert.equal(render({...state,user:{role:'guest'}}),'');
});

test('Home lists each permitted stock destination once and omits the intermediate admin menu',()=>{
 const markup=render(state);
 assert.doesNotMatch(markup,/data-nav="stockCards"|Stok ve ilan işlemleri/);
 assert.deepEqual([...markup.matchAll(/data-stock-group="([^"]+)"/g)].map(m=>m[1]),['products','markets','categories','stock']);
 const actions=[...markup.matchAll(/data-home-stock="([^"]+)"/g)].map(m=>m[1]);
 assert.deepEqual(actions,[
  'cards','card','product','xml','status','listing','sale','templates',
  'categories','category-add','category-products','category-edit','settings','history','reports'
 ]);
 const restricted={...state,data:{...state.data,workspaceAccess:{pages:{inventory:'hidden'}}}};
 assert.doesNotMatch(render(restricted),/data-home-stock=|data-stock-group=|data-nav="stockCards"/);
});

test('Customer home retains the product list without exposing admin stock tools',()=>{
 const client={...state,user:{id:5,role:'client',companyId:2}};
 const names={overview:'Genel bakış',inventory:'Stok Kartları',returns:'İptal Talepleri'};
 const result=workspaceNavigation(names,client,false,true);
 assert.match(result,/data-nav="inventory"/);
 assert.doesNotMatch(result,/data-home-stock=|data-stock-group=|data-nav="stockCards"/);
 const allowed={...client,data:{...client.data,workspaceAccess:{pages:{inventory:'shown'},grants:{inventory:{view:true,viewMovements:true}}}}};
 const withHistory=workspaceNavigation(names,allowed,false,true);
 assert.deepEqual([...withHistory.matchAll(/data-home-stock="([^"]+)"/g)].map(m=>m[1]),['history']);
});

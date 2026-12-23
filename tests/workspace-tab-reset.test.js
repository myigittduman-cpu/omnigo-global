import test from 'node:test';
import assert from 'node:assert/strict';
import {pageSnapshot,stagePagePosition} from '../public/workspace-page-cache.js';
import {resetClosedPage} from '../public/workspace-tabs.js';

for(const role of ['admin','customer']){
 test('Closing a tab clears only its workspace and view for '+role,()=>{
  const state={user:{id:5,role},company:2,view:'fileCenter'};
  const other={...state,company:3};
  const snapshot=(context,view)=>pageSnapshot(context,view,['query','page','data']);
  const queries=[snapshot(state,'fileCenter'),snapshot(other,'fileCenter'),snapshot(state,'orders')];
  for(const query of queries)query.save({query:'40006120',page:4,data:[]});
  stagePagePosition(state,{query:'old'});
  resetClosedPage(state,'fileCenter');
  assert.equal(queries[0].restore({}),false);
  assert.equal(queries[1].restore({}),true);
  assert.equal(queries[2].restore({}),true);
 });
}
test('Closing a page resets aliases and local controls',()=>{
 const state={user:{id:11,role:'admin'},company:2,healthSearch:'abc',filter:'paid',reportFilters:{channel:2}};
 for(const [view,cache] of [['orders','managementOrders'],['deliveries','delivery'],['shopify','shopify-archive']]){
  const page=pageSnapshot(state,cache,['query']);
  page.save({query:'previous'});
  resetClosedPage(state,view);
  assert.equal(page.available(),false);
 }
 resetClosedPage(state,'connections');
 assert.equal(state.healthSearch,'');
 assert.equal(state.filter,'paid');
 resetClosedPage(state,'payments');
 assert.equal(state.filter,'all');
 resetClosedPage(state,'analytics');
 assert.equal(state.reportFilters,null);
});

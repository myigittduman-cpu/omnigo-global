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

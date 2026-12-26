import test from 'node:test';
import assert from 'node:assert/strict';
import {healthResult} from '../public/connection-health.js';
import {homeDirectory} from '../public/workspace-home.js';
import {marketplaceBrand} from '../public/marketplace-branding.js';

const company={id:1,name:'VİZYONA'};
const report={company,items:[]};
const web=/vizyona-web\.webp/g;
test('pending Vizyona website stays separate from marketplace health and actions',()=>{
 for(const admin of [true,false]){
  const html=healthResult(report,'entegra',{admin});
  assert.equal(html.match(web)?.length,1);
  assert.match(html,/API erişimi bekleniyor/);
  assert.doesNotMatch(html,/eşleşen bağlantı bulunmuyor|data-health-order-channel/);
  assert.doesNotMatch(healthResult(report,'n11',{admin}),web);
  assert.doesNotMatch(healthResult(report,'',{admin,shopify:true}),web);
 }
 for(const other of [{id:4,name:'Fiesta Ankastre'},{id:2,name:'Vizyona'},{id:1,name:'Other'}]){
  assert.doesNotMatch(healthResult({...report,company:other}),web);
 }
});
test('home uses the shared wide logo only with store and catalogue access',()=>{
 assert.equal(marketplaceBrand('Vizyona Web').shape,marketplaceBrand('Pazarama').shape);
 for(const role of ['admin','client']){
  const state={company:1,user:{role,companyId:1},data:{company,workspaceAccess:{pages:{inventory:'shown'},grants:{inventory:{view:true,viewMarketplaceStocks:true}}},inventoryLayout:{marketplaceChannels:['Pazarama','n11']}}};
  const render=s=>homeDirectory(s,[],{},()=> '');
  assert.equal(render(state).match(web)?.length,1);
  assert.doesNotMatch(render({...state,company:2}),web);
  assert.doesNotMatch(render({...state,demo:true}),web);
  assert.doesNotMatch(render({...state,data:{...state.data,inventoryLayout:{marketplaceChannels:[]}}}),web);
 }
});

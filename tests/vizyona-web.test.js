import test from 'node:test';
import assert from 'node:assert/strict';
import {healthResult} from '../public/connection-health.js';
import {homeDirectory} from '../public/workspace-home.js';
import {marketplaceBrand} from '../public/marketplace-branding.js';

const company={id:1,name:'VİZYONA'};
const report={company,items:[],vizyonaWeb:{configured:true,sourceState:'ready',attemptedAt:Date.parse('2026-12-29T09:16:00Z')/1000}};
const web=/vizyona-web\.webp/g;
test('Vizyona XML health stays separate from marketplace health and actions',()=>{
 const render=(input,query='')=>healthResult(input,query,{admin:true});
 const html=render(report,'entegra');
 assert.equal(html.match(web)?.length,1);
 assert.match(html,/XML aktarımı sağlıklı/);
 assert.match(html,/12:16/);
 assert.doesNotMatch(html,/API erişimi bekleniyor|eşleşen bağlantı bulunmuyor|data-health-order-channel/);
 assert.doesNotMatch(render(report,'n11'),web);
 assert.doesNotMatch(healthResult(report,'',{admin:true,shopify:true}),web);
 assert.doesNotMatch(healthResult(report,'',{admin:false}),web);
 assert.doesNotMatch(render({...report,readOnly:true}),web);
 assert.doesNotMatch(render({company,items:[]}),web);
 for(const other of [{id:4,name:'Fiesta Ankastre'},{id:2,name:'Vizyona'},{id:1,name:'Other'}]){
  assert.doesNotMatch(render({...report,company:other}),web);
 }
});
test('XML empty feed, failure and disabled source never claim a successful transfer',()=>{
 const render=fields=>healthResult({...report,vizyonaWeb:{...report.vizyonaWeb,...fields}},'XML',{admin:true});
 assert.match(render({sourceState:'waiting'}),/Sipariş bekleniyor/);
 assert.match(render({sourceState:'unavailable'}),/Güncel XML aktarımı doğrulanamadı/);
 assert.match(render({configured:false}),/XML bağlantısı kurulmadı/);
 assert.doesNotMatch(render({attemptedAt:0}),/XML aktarımı sağlıklı|1970/);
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

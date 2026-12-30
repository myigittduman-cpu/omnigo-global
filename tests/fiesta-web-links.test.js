import test from 'node:test';
import assert from 'node:assert/strict';
import {ordersView} from '../public/orders-view.js';
import {managementOrdersShell,managementOrderRows,managementOrderProviderOptions} from '../public/management-orders-view.js';
import {scopeOrderMarketplaces} from '../public/order-operations.js';
import {bindWebOrderSource,webOrderDetail} from '../public/website-order-links.js';
import {canReadWebOrders,canReadVizyonaWeb,openWebOrders,openVizyonaWebOrders,webOrdersEntry,bindWebOrdersEntry} from '../public/vizyona-web-orders.js';

const workspace=(role='client')=>({
 company:4,view:'orders',user:{role,companyId:4,id:81},
 data:{company:{id:4,name:'FIESTA ANKASTRE'},storeMarketplaces:['n11'],
  workspaceAccess:{pages:{orders:'shown'},grants:{orders:{view:true}}}}
});
const period={from:'2026-12-01',to:'2026-12-31'};
const row={id:'web-1',provider:'Fiesta Web',readOnly:true,createdAt:'2026-12-18',statusLabel:'Onaylandı',
 orderNumbers:['OG-1'],grossCents:12345,products:[{sku:'S&1',title:'<Örnek>',quantity:2}]};

for(const role of ['admin','client']){
 test(role+' sees one scoped Fiesta filter and date range on new and resumed tabs',async()=>{
  const state=workspace(role),root={addEventListener(){}};
  const model={page:3,provider:'n11',status:'shipped',query:'abc',province:'Ankara'};
  const render=role==='admin'?managementOrdersShell:ordersView;
  let reloads=0;
  state.view='analytics';
  assert.ok(canReadWebOrders(state));
  assert.equal(canReadVizyonaWeb(state),false);
  assert.equal(await openVizyonaWebOrders(state,period,()=>true),false);
  assert.match(webOrdersEntry(state),/data-fiesta-web-orders.*fiesta-web\.png.*Fiesta Web/);
  assert.ok(await openWebOrders(state,period,view=>{
   state.view=view;
   scopeOrderMarketplaces(state,model);
   bindWebOrderSource(root,state,model,()=>true,model.provider,()=>reloads++);
   return true;
  }));
  assert.equal(state.webOrderFilter,undefined);
  assert.deepEqual([model.from,model.to,model.provider,model.page,model.query,model.status],
   [period.from,period.to,'website',0,'','all']);
  if(role==='admin'){
   assert.equal(model.province,'all');
   assert.match(render(model),/data-web-clear-range\s*>/);
  }else assert.equal(model.history,false);
  for(const website of ['Fiesta Web','Web sitesi']){
   model.data={items:[row],total:1,directProviders:{website,'vizyona-web':'Vizyona Web'}};
   const markup=render(model);
   assert.equal(markup.match(/<option value="website"/g)?.length,1);
   assert.match(markup,/value="website" selected>Fiesta Web</);
   assert.doesNotMatch(markup,/Web sitesi|Vizyona Web|vizyona-web/);
   if(role==='admin')assert.match(managementOrderProviderOptions(model.data,undefined,['n11'],model.webChannel),/value="website">Fiesta Web</);
  }
  const table=role==='admin'?managementOrderRows([row]):render(model);
  assert.match(table,/data-web-order="web-1"/);
  assert.match(table,/fiesta-web\.png/);
  assert.match(table,/Sipariş tutarı/);
  assert.doesNotMatch(table,/data-order-id|data-order-detail|vizyona-web/);
  const previous=globalThis.document;
  try{
   globalThis.document={querySelector:()=>root};
   state.view='overview';
   assert.ok(await openWebOrders(state,{},view=>{state.view=view;return true;}));
   assert.equal(reloads,1);
   if(role==='admin')assert.match(render(model),/data-web-clear-range hidden/);
   else assert.equal(model.history,true);
  }finally{
   if(previous===undefined)delete globalThis.document;else globalThis.document=previous;
  }
 });
}

test('Fiesta detail preserves the scoped label and a withheld amount, with no marketplace actions',()=>{
 const detail=webOrderDetail({...row,grossCents:null});
 assert.match(detail,/fiesta-web\.png/);
 assert.match(detail,/&lt;Örnek&gt;/);
 assert.doesNotMatch(detail,/Vizyona|Sipariş tutarı|₺|<button|<form|<Örnek>/);
 const native={...row,provider:'Web sitesi',readOnly:false};
 assert.match(managementOrderRows([native]),/data-order-detail="web-1"/);
});

test('Unauthorized and unrelated contexts cannot use Fiesta data, stale filters or cached direct providers',async()=>{
 for(const change of [
  state=>{state.user.companyId=2;},
  state=>{state.user.websiteOnly=true;},
  state=>{state.data.workspaceAccess.grants.orders.view=false;},
  state=>{state.data.company.name='Other';},
  state=>{state.company=2;},
  state=>{state.view='shopify';},
  state=>{state.demo=true;},
  state=>{state.data.publicDemo=true;}
 ]){
  const state=workspace();
  change(state);
  assert.equal(canReadWebOrders(state),false);
  assert.equal(webOrdersEntry(state),'');
  assert.equal(await openWebOrders(state,period,()=>true),false);
  const model={provider:'website',page:1,data:{items:[row],directProviders:{website:'Fiesta Web'}}};
  bindWebOrderSource({},state,model,()=>true);
  assert.equal(model.data,null);
  assert.doesNotMatch(ordersView(model),/Fiesta Web|fiesta-web\.png/);
  model.data={items:[row]};
  bindWebOrderSource({},state,model,()=>true);
  assert.equal(model.data,null);
 }
 const state=workspace('admin');
 assert.equal(await openWebOrders(state,period,view=>{
  state.view=view;
  state.company=1;
  state.data.company={id:1,name:'VİZYONA'};
  const model={provider:'n11'};
  bindWebOrderSource({addEventListener(){}},state,model,()=>true);
  assert.equal(model.provider,'n11');
  return true;
 }),false);
 assert.equal(state.webOrderFilter,undefined);
});

test('Fiesta period summary reads its own history, ignores cancellations and respects turnover visibility',async()=>{
 const state=workspace(),original=globalThis.fetch,calls=[];
 try{
  globalThis.fetch=async url=>{
   calls.push(url);
   return {ok:true,json:async()=>({configured:true,checkedAt:1,sourceState:'ready',rows:[
    {date:'2026-12-12',status:'approved',totalCents:12345},
    {date:'2026-12-13',status:'cancelled',totalCents:30000},
    {date:'2026-11-20',status:'completed',totalCents:10000}
   ]})};
  };
  state.view='overview';
  for(const turnover of [true,false]){
   state.data.sensitiveVisibility={turnover};
   const output={},entry={dataset:{},isConnected:true,querySelector:()=>output};
   bindWebOrdersEntry({querySelectorAll:selector=>selector==='[data-fiesta-web-orders]'?[entry]:[]},state,()=>period);
   await new Promise(resolve=>setImmediate(resolve));
   assert.match(output.textContent,/^1 sipariş/);
   if(turnover)assert.match(output.textContent,/123,45/);
   else assert.doesNotMatch(output.textContent,/₺|123,45/);
  }
  assert.deepEqual(calls,Array(2).fill('/api/fiesta-web/orders?company=4&view=history'));
 }finally{globalThis.fetch=original;}
});

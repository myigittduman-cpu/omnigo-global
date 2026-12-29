import test from 'node:test';
import assert from 'node:assert/strict';
import {canReadVizyonaWeb,openVizyonaWebOrders} from '../public/vizyona-web-orders.js';

const state={
 company:1,user:{role:'client',companyId:1},
 data:{company:{id:1,name:'VİZYONA'},workspaceAccess:{pages:{orders:'shown'},grants:{orders:{view:true}}}}
};
import {bindVizyonaOrderSource,webOrderDetail} from '../public/website-order-links.js';

test('web order access follows selected store, membership and order visibility',()=>{
 assert.ok(canReadVizyonaWeb(state));
 assert.ok(canReadVizyonaWeb({...state,user:{role:'admin'}}));
 for(const override of [{company:4},{demo:true},{user:{role:'client',companyId:2}},{user:{role:'other'}},
  {data:{...state.data,publicDemo:true}},{data:{...state.data,workspaceAccess:{pages:{orders:'hidden'}}}},
  {data:{...state.data,company:{id:1,name:'Other'}}}])assert.equal(canReadVizyonaWeb({...state,...override}),false);
});
test('web detail contains only read-only order fields and escapes external data',()=>{
 const order={externalId:'A<42>',createdAt:'2026-12-29',grossCents:125020,products:[{sku:'S&1',title:'<script>test</script>',quantity:2}]};
 const detail=webOrderDetail(order);
 for(const text of ['A&lt;42&gt;','S&amp;1','&lt;script&gt;','2 adet','1.250,20'])assert.ok(detail.includes(text),text);
 assert.doesNotMatch(detail,/<button|<script|<form/);
 assert.doesNotMatch(webOrderDetail({...order,grossCents:null}),/Sipariş tutarı|1\.250|₺/);
});

for(const role of ['admin','client'])test(role+' navigates to a fresh Orders view and reapplies dates on tab resume',async()=>{
 const context={...state,user:{...state.user,role},view:'analytics'};
 const root={addEventListener(){}},model={provider:'all'};
 let refreshed=0;
 const first=view=>{
  assert.equal(view,'orders');
  context.view=view;
  bindVizyonaOrderSource(root,context,model,()=>true,'all',()=>refreshed++);
  return true;
 };
 assert.ok(await openVizyonaWebOrders(context,{from:'2026-12-01',to:'2026-12-15'},first));
 assert.equal(model.provider,'vizyona-web');
 assert.equal(model.from,'2026-12-01');
 assert.equal(model.to,'2026-12-15');
 assert.equal(context.vizyonaWebFilter,undefined);
 const previous=globalThis.document;
 try{
  globalThis.document={querySelector:()=>root};
  context.view='overview';
  assert.ok(await openVizyonaWebOrders(context,{from:'2026-12-29',to:'2026-12-29'},view=>{context.view=view;return true;}));
  assert.equal(model.from,'2026-12-29');
  assert.equal(model.to,'2026-12-29');
  assert.equal(refreshed,1);
 }finally{if(previous===undefined)delete globalThis.document;else globalThis.document=previous;}
 assert.equal(context.vizyonaWebFilter,undefined);
 assert.equal(await openVizyonaWebOrders(context,{},()=>false),false);
 assert.equal(context.vizyonaWebFilter,undefined);
});

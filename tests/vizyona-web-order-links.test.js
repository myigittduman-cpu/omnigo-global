import test from 'node:test';
import assert from 'node:assert/strict';
import {ordersView} from '../public/orders-view.js';
import {managementOrdersShell,managementOrderProviderOptions,managementOrderRows} from '../public/management-orders-view.js';
import {bindVizyonaOrderSource,webOrderDetail} from '../public/website-order-links.js';

const createState=role=>({
 view:'orders',company:1,user:{companyId:1,role},
 data:{company:{id:1,name:'VİZYONA'},workspaceAccess:{pages:{orders:'shown'},grants:{orders:{view:true}}}}
});
function mount(state){
 const listeners={};
 const root={addEventListener:(type,fn,capture)=>{listeners[type]={fn,capture};}};
 const model={provider:state.view==='shopify'?'shopify':'n11',marketplaces:['n11'],page:2};
 bindVizyonaOrderSource(root,state,model,()=>false);
 const view=state.user.role==='admin'?managementOrdersShell:ordersView;
 return {listeners,model,html:view(model)};
}
for(const role of ['admin','client']){
 test(role+' uses a normal provider option without intercepting marketplace changes',()=>{
  const {listeners,model,html}=mount(createState(role));
  assert.doesNotMatch(html,/data-vizyona-orders/);
  assert.equal(html.match(/<option value="vizyona-web">Vizyona Web/g)?.length,1);
  assert.match(html,/value="n11" selected/);
  assert.equal(listeners.change,undefined);
  assert.equal(model.page,2);
 });
 test(role+' restores requested dates once and renders a read-only web order',()=>{
  const state=createState(role);
  state.vizyonaWebFilter={company:1,from:'2026-11-01',to:'2026-11-30'};
  const {model,html}=mount(state);
  assert.match(html,/value="vizyona-web" selected/);
  assert.equal(model.from,'2026-11-01');
  assert.equal(model.to,'2026-11-30');
  assert.equal(model.page,0);
  assert.equal(state.vizyonaWebFilter,undefined);
  const row={provider:'Vizyona Web',id:'vizyona-web-1',orderNumbers:['1'],statusLabel:'Onaylandı',grossCents:12345,readOnly:true,products:[{title:'<Ürün>',sku:'ABC',quantity:1}]};
  model.data={items:[row],directProviders:{'vizyona-web':'Vizyona Web'}};
  const view=role==='admin'?managementOrderRows([row]):ordersView(model);
  assert.match(view,/data-web-order="vizyona-web-1"/);
  assert.match(view,/vizyona-web.webp/);
  assert.match(view,/Sipariş tutarı/);
  assert.doesNotMatch(view,/data-order-detail|data-order-id/);
  assert.match(webOrderDetail(row),/&lt;Ürün&gt;/);
  assert.doesNotMatch(webOrderDetail({...row,grossCents:null}),/Sipariş tutarı/);
 });
 test(role+' gets no web shortcut for Shopify, public demos or a different store',()=>{
  for(const delta of [{view:'shopify'},{demo:true},{company:4},{company:2,data:{company:{id:2,name:'Vizyona'}}}]){
   const {html,listeners}=mount({...createState(role),...delta});
   assert.doesNotMatch(html,/data-vizyona-orders|vizyona-web/);
   assert.deepEqual(listeners,{});
  }
 });
}
test('revoked customer access and mismatched membership hide both entry points',()=>{
 const state=createState('client');
 state.user.companyId=2;
 assert.doesNotMatch(mount(state).html,/data-vizyona-orders|vizyona-web/);
 state.user.companyId=1;
 state.data.workspaceAccess.grants.orders.view=false;
 assert.doesNotMatch(mount(state).html,/data-vizyona-orders|vizyona-web/);
});
test('administrator refresh retains the shortcut without exposing it in unrelated menus',()=>{
 assert.match(managementOrderProviderOptions({},undefined,['n11'],true),/vizyona-web/);
 assert.doesNotMatch(managementOrderProviderOptions({},undefined,['n11']),/vizyona-web/);
 assert.doesNotMatch(managementOrderProviderOptions({},'shopify',['n11'],true),/vizyona-web/);
});

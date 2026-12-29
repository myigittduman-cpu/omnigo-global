import test from 'node:test';
import assert from 'node:assert/strict';
import {ordersView} from '../public/orders-view.js';
import {managementOrdersShell,managementOrderProviderOptions} from '../public/management-orders-view.js';
import {bindVizyonaOrderSource} from '../public/website-order-links.js';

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
 test(role+' can open web orders separately without overwriting the marketplace selection',()=>{
  const {listeners,model,html}=mount(createState(role));
  assert.equal(html.match(/data-vizyona-orders/g)?.length,1);
  assert.equal(html.match(/<option value="vizyona-web">Vizyona Web/g)?.length,1);
  assert.match(html,/value="n11" selected/);
  assert.ok(listeners.change.capture);
  const target={matches:()=>true,value:'vizyona-web'};
  let stopped=false;
  listeners.change.fn({target,stopPropagation(){stopped=true;}});
  assert.ok(stopped);
  assert.equal(target.value,'n11');
  assert.equal(model.provider,'n11');
  assert.equal(model.page,2);
  listeners.change.fn({target,stopPropagation(){assert.fail('regular providers must remain selectable');}});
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

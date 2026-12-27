import test from 'node:test';
import assert from 'node:assert/strict';
import {workspaceMenuLabelText,workspaceMenuLabelFields} from '../public/workspace-menu-labels.js';
import {shipmentCapabilities} from '../public/shipment-permissions.js';
import {shipmentTable} from '../public/shipments-view.js';

test('Fulfillment follows the selected store, without changing document or export rights',()=>{
 for(const role of ['admin','client']){
  const shipments={view:true,documents:true,export:true};
  const state={user:{role},data:{workspaceAccess:{pages:{shipments:'shown'},grants:{shipments}}}};
  for(const [id,fulfillment] of [[11,'carrier'],[12,'own'],[11,'carrier']]){
   state.company=id;
   state.user.companyId=id;
   state.data.company={id,name:'Example',fulfillment};
   const label=fulfillment==='carrier'?'Kargo Fişleri':'Sevkiyatlar';
   assert.equal(workspaceMenuLabelText(state,'shipments'),label);
   const field=workspaceMenuLabelFields({},state.data.company).flatMap(group=>group.fields).find(item=>item.key==='shipments');
   assert.equal(field.label,label);
   const caps=shipmentCapabilities(state);
   assert.equal(caps.canShare,true);
   const html=shipmentTable({...caps,layout:'invoice',month:'2026-12',provider:'all',city:'all',filters:{},draftChanges:[],selectedIds:new Set(),
    data:{items:[{id:3,provider:'n11',orderNumber:'S3',productCode:'SKU',quantity:1,documents:{invoice:true}}],invoiceGroups:[[3]],total:1,page:0,pageSize:10}});
   assert.equal(html.includes('data-cargo-label="3"'),fulfillment==='carrier');
   assert.match(html,/data-shipment-document="invoice"/);
  }
  if(role==='client'){
   shipments.export=false;
   assert.equal(shipmentCapabilities(state).canPrintLabel,false);
  }
 }
});

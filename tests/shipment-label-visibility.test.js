import test from 'node:test';
import assert from 'node:assert/strict';
import {shipmentTable} from '../public/shipments-view.js';
import {shipmentCapabilities} from '../public/shipment-permissions.js';
import {features} from '../public/feature-visits.js';

test('Label buttons do not receive a new feature badge',()=>{
 const [,selector]=features.find(([id])=>id==='shipping-label');
 assert.doesNotMatch(selector,/data-cargo-label|data-label-print|data-label-batch/);
});

const advertised=features.find(([id])=>id==='shipping-label')[3];
const render=state=>shipmentTable({...shipmentCapabilities(state),layout:'invoice',month:'2026-12',
 provider:'all',city:'all',filters:{},draftChanges:[],selectedIds:new Set(),
 data:{items:[{id:3,provider:'n11',orderNumber:'S3',productCode:'SKU',quantity:1,documents:{invoice:true}}],
  invoiceGroups:[[3]],total:1,page:0,pageSize:10}});

test('Authorized stores including Vizyona show the shipping label in both portals, including after store changes',()=>{
 for(const role of ['admin','client']){
  const shipments={view:true,documents:true,export:true};
  const state={user:{role},data:{workspaceAccess:{pages:{shipments:'shown'},grants:{shipments}}}};
  for(const company of [4,'1',2,1,980]){
   state.company=company;state.user.companyId=company;
   state.data.company={id:company,name:Number(company)===1?'Renamed':'VİZYONA'};
   const html=render(state),show=true;
   assert.equal(html.includes('data-cargo-label="3"'),show);
   assert.equal(advertised(state),show);
   assert.match(html,/class="btn primary" data-cargo-label/);
   assert.doesNotMatch(html,/data-cargo-slip/);
   assert.match(html,/data-cargo-label="3".*M3 6h11v11H3z.*Etiketi yazdır/);
   assert.match(html,/data-shipment-document="invoice"/);
  }
  if(role==='client'){
   shipments.export=false;
   assert.doesNotMatch(render(state),/data-cargo-label|data-cargo-slip/);
   assert.equal(advertised(state),false);
  }
 }
});

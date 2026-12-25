import test from 'node:test';
import assert from 'node:assert/strict';
import {features} from '../public/feature-visits.js';

test('Discovery paths use unique server-safe IDs and explicit success selectors',()=>{
 const ids=new Set();
 for(const [id,path,ready] of features){
  assert.match(id,/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/);
  assert.ok(id.length<=48&&path&&ready&&path!==ready&&!ids.has(id));
  ids.add(id);
 }
});
test('Only eligible workspace menus advertise new actions',()=>{
 const eligible=(id,state)=>features.find(row=>row[0]===id)[3](state);
 const admin={user:{id:1,role:'admin'},company:4};
 const customer={company:1,user:{role:'client',companyId:1},data:{company:{id:1},workspaceAccess:{vizyonaClient:true}}};
 for(const id of ['smart-price','order-expense','invoice-match','set-analysis']){
  assert.equal(eligible(id,admin),true);
  assert.equal(eligible(id,customer),false);
 }
 assert.equal(eligible('shipping-label',admin),true);
 admin.user.preferences={preferences:{shipmentLayouts:{4:'grouped'}}};
 assert.equal(eligible('shipping-label',admin),false);
});

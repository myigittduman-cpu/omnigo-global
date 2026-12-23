import test from 'node:test';
import assert from 'node:assert/strict';
import {brandTotals,brandTurnover} from '../public/brand-turnover.js';
const state={view:'analytics',company:2,data:{}};
const report={company:{id:2},products:[{title:'TEKA 45',salesTurnoverCents:500},{title:'Teka 42',salesTurnoverCents:125},{brand:'ABC',salesTurnoverCents:980},{title:'Teka Bosch',salesTurnoverCents:100},{title:'Samsung uyumlu',salesTurnoverCents:200}]};
test('groups only identifiable brands on visible turnover',()=>{
 assert.deepEqual(brandTotals(report),{rows:[['ABC',980],['Teka',625]],omitted:2});
 assert.equal(brandTurnover(report,{...state,company:3}),'');
 assert.equal(brandTurnover(report,{...state,data:{workspaceAccess:{storeRole:'accounting_logistics'}}}),'');
 assert.equal(brandTurnover({...report,sensitiveVisibility:{turnover:false}},state),'');
 assert.match(brandTurnover(report,state),/Marka bazında/);
});

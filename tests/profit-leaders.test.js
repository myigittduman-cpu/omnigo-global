import assert from 'node:assert/strict';
import test from 'node:test';
import {profitLeaders,profitLeadersPanel} from '../public/profit-leaders.js';
import {financeReportResult} from '../public/finance-report-view.js';
import {orderMargin} from '../public/profitability-sale-amount.js';

const item={sku:'ST1',title:'<ürün>'};
const order={status:'reconciled',financialStatus:'reconciled',purchaseStatus:'known',currentPurchaseCost:false,
 salesCents:10000,afterDeductionsCents:8000,purchaseCents:6000,products:[item]};
test('aggregates order-level net once and weights margins by total order sales',()=>{
 const {leaders,included}=profitLeaders([order,{...order,salesCents:30000,products:[item,{sku:'st1'}]},
  {...order,products:[{sku:'A'}],purchaseCents:1000}]);
 assert.equal(included,3);
 assert.deepEqual(leaders.map(x=>x.profit),[7000,4000]);
 assert.equal(orderMargin(leaders[1],'tr-TR'),'%10');
});
test('excludes pending, stale, reversed, unknown, mixed and invalid rows',()=>{
 const rows=[...['financials_pending','statement_stale','cancelled','returned'].map(status=>({status})),
 {currentPurchaseCost:true},{purchaseStatus:'pending'},{financialStatus:null},{products:[item,{sku:'b'}]},
 {products:[item,{sku:''}]},{afterDeductionsCents:null,reportedPayoutCents:5000},{purchaseCents:null},
 {salesCents:0},{products:[]},{afterDeductionsCents:Number.MAX_SAFE_INTEGER+1}].map(x=>({...order,...x}));
 assert.deepEqual(profitLeaders(rows),{included:0,excluded:rows.length,leaders:[]});
 assert.equal(profitLeaders([{...order,purchaseCents:9000}]).leaders.length,0);
 assert.equal(profitLeaders(Array.from({length:15},(_,i)=>({...order,products:[{sku:'a'+i}]}))).leaders.length,10);
});
test('only on profitability, escaped, explicit current-page scope, no loading data',()=>{
 assert.equal(profitLeadersPanel(null),'');
 const model={page:1,pageSize:10},report={rows:[order],total:30};
 const view=financeReportResult('financeProfitability',report,model);
 assert.match(view,/data-profit-leaders/);
 assert.match(view,/Bu sayfada 1 \/ 1/);
 assert.ok(view.includes('&lt;ürün&gt;'));
 assert.doesNotMatch(financeReportResult('financeRefunds',report,model),/data-profit-leaders/);
});

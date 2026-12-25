import test from 'node:test';
import assert from 'node:assert/strict';
import {expenseLines,expenseSummary} from '../public/order-expenses.js';
test('Supplemental invoice totals stay separate from automatic payments',()=>{
 const order={status:'cancelled',expenses:[{kind:'cancel',doc:'<script>',amount:30000,date:'2026-12-12'}]};
 assert.match(expenseSummary({cancel:30000}),/Net gider/);
 assert.match(expenseLines(order,2),/12\/12\/2026/);
 assert.doesNotMatch(expenseLines(order,2),/<script>|data-expense/);
 assert.match(expenseLines({...order,expenseTarget:{}},2),/data-expense="2"/);
});

import {deductionInvoices} from '../public/order-expenses.js';
test('Invoices can have a valid charge without an order number',()=>{
 const rendered=deductionInvoices({checkedAt:1797397323,first:'2026-12-01',last:'2026-12-24',penalties:30000,items:[
  {date:'2026-12-16',type:'Tedarik Edememe',doc:'<a>',order:'',amount:30000}]});
 assert.match(rendered,/Sipariş eşleşmedi/);
 assert.doesNotMatch(rendered,/<a>/);
 assert.match(rendered,/Tedarik Edememe/);
 assert.equal(deductionInvoices(undefined),'');
});
test('Linked invoices are informative and never double-subtracted',()=>{
 const row={profitCents:8500,linkedInvoices:[{type:'Tedarik Edememe',amount:30000}]};
 assert.match(expenseLines(row,0),/Tedarik Edememe/);
 assert.doesNotMatch(expenseLines(row,0),/Ek gider sonrası|data-expense/);
});

test('Only a scoped invoice target offers manual assignment',async()=>{
 const {deductionInvoices}=await import('../public/order-expenses.js');
 const row={date:'2026-12-16',type:'Tedarik Edememe',amount:30000,order:''};
 const render=item=>deductionInvoices({items:[item],first:row.date,last:row.date,penalties:30000,checkedAt:1798144560});
 assert.doesNotMatch(render(row),/data-link-invoice/);
 assert.match(render({...row,target:{version:1}}),/data-link-invoice="0"/);
});

test('Financial forms use the external stylesheet under strict style policies',async()=>{
 const {recordExpense,linkInvoice}=await import('../public/order-expenses.js');
 for(const open of [recordExpense,linkInvoice]){
  const dialog={setAttribute(){},addEventListener(){},showModal(){},querySelector(){return {}}};
  open({createElement:()=>dialog,body:{append(){}}},{orderNumber:'<a>',order:'123',type:'Fee',date:'2026-12-16',amount:30000},()=>{});
  assert.equal(dialog.className,'finance-entry');
  assert.doesNotMatch(dialog.innerHTML,/style=|<a>/);
  assert.match(dialog.innerHTML,/<header>.*<strong>.*<footer>.*type="submit"/s);
 }
});

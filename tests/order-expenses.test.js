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

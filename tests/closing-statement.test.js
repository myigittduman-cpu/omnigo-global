import test from 'node:test';
import assert from 'node:assert/strict';
import {closingCounts} from '../public/closing-statement.js';
import {closingDocument,shareable} from '../public/admin-month-closing.js';
import {createMonthClosingFile} from '../public/admin-month-share.js';

const stats={orders:7,gross:123456,excludedOrders:3,excluded:456,netOrders:4,revenue:123000,
 returned:150,customer:106,panel:200,unclassified:0};
const report={admin:true,partial:false,store:'Örnek',month:'2024-02',from:'2024-02-01',to:'2024-02-29',
 rows:[{channel:'n11',...stats}],stats};

test('The normal report keeps the operator deduction separate, with verified counts',async()=>{
 assert(shareable(report));
 const markup=closingDocument(report);
 assert.match(markup,/3 iptal\/iade · 4 net sipariş/);
 assert.match(markup,/Omnigo iptali/);
 assert.match(markup,/data-panel>2,00/);
 assert.match(markup,/1\.230,00/);
 assert.doesNotMatch(markup,/undefined|NaN|fark|entegra/i);
 const file=await createMonthClosingFile(report);
 assert.doesNotMatch(file.filename,/fark|entegra/i);
 assert(file.blob.size>5000);
});
test('Only complete manager counts can be shared with the operator column',async()=>{
 for(const change of [{excludedOrders:undefined},{netOrders:undefined},{excludedOrders:4},{netOrders:-1}]){
  const invalid={...report,stats:{...stats,...change}};
  assert.equal(closingCounts(invalid),null);
  assert.equal(shareable(invalid),false);
  await assert.rejects(createMonthClosingFile(invalid));
 }
 assert.equal(closingCounts({...report,admin:false}),null);
 assert.equal(closingCounts({stats:{orders:11}}),'');
});

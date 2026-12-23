import test from 'node:test';
import assert from 'node:assert/strict';
import {estimate} from '../public/inventory-profit-estimate.js';

const base={sale:'1000',purchase:'500',desi:'10',rate:'99'};
test('Ten desi includes VAT and uses fixed fee',()=>{
 assert.deepEqual(estimate(base),{auto:true,commission:20000,freight:20000,profit:10000,margin:0.1});
 assert.equal(estimate({...base,desi:'15,25'}).profit,-500);
 assert.equal(estimate({...base,sale:'1000,03'}).commission,20001);
});
test('Manual rates and missing inputs',()=>{
 assert.equal(estimate({...base,desi:'9,5',rate:'12.50'}).freight,11875);
 for(const change of [{purchase:''},{sale:'abc'},{desi:'0'},{desi:'9.99',rate:''},{purchase:'-1'},{sale:'1.00,00'}])
  assert.equal(estimate({...base,...change}).profit,null);
});

test('Turkish currency grouping and sales margin',()=>{
 const row=estimate({...base,purchase:'4.440,00',sale:'5.000,00'});
 assert.equal(row.profit,-64000);
 assert.equal(row.margin,-0.128);
 assert.equal(estimate({...base,sale:'0'}).margin,null);
 assert.equal(estimate({...base,purchase:'4.440',sale:'10.000',desi:'2',rate:'1.000,50'}).profit,155900);
});

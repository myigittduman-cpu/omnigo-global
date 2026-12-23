import test from 'node:test';
import assert from 'node:assert/strict';
import {estimate} from '../public/inventory-profit-estimate.js';

const base={sale:'1000',purchase:'500',desi:'10',rate:'99'};
test('Ten desi includes VAT and uses fixed fee',()=>{
 assert.deepEqual(estimate(base),{auto:true,commission:20000,freight:20000,profit:10000});
 assert.equal(estimate({...base,desi:'15,25'}).profit,-500);
 assert.equal(estimate({...base,sale:'1000,03'}).commission,20001);
});
test('Manual rates and missing inputs',()=>{
 assert.equal(estimate({...base,desi:'9,5',rate:'12.50'}).freight,11875);
 for(const change of [{purchase:''},{sale:'abc'},{desi:'0'},{desi:'9.99',rate:''},{purchase:'-1'},{sale:'1.000,00'}])
  assert.equal(estimate({...base,...change}).profit,null);
});

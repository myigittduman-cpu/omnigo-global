import test from 'node:test';
import assert from 'node:assert/strict';
import {priceFloor,setProjection} from '../public/inventory-set-projection.js';

test('Cost and website percentages use the higher floor, rounded up and without floats',()=>{
 assert.deepEqual(priceFloor(10001,1000,9000,1500),{minimum:11002,target:10350,suggested:11002});
 assert.deepEqual(priceFloor(10000,1000,12500,1500),{minimum:11000,target:14375,suggested:14375});
 assert.deepEqual(priceFloor(10000,0,null,0),{minimum:10000,target:null,suggested:10000});
 assert.equal(priceFloor(null,1000,12500,1500),null);
 assert.equal(priceFloor(200,10001,12500,1500),null);
 assert.equal(priceFloor(100,1000,0,1000),null);
});

const card=(key,quantity,priceCents)=>({key,sku:key,markets:{n11:{quantity,priceCents}}});
test('Set follows its limiting component, recalculates changes and never sums prices across providers',()=>{
 const cards=[card('ocak',10,103),card('fırın',5,204),card('davlumbaz',3,395)];
 assert.deepEqual(setProjection(cards,'n11'),{quantity:3,priceCents:702,limiting:['davlumbaz']});
 cards[0].markets.n11.quantity=0;
 assert.equal(setProjection(cards,'n11').quantity,0);
 assert.equal(setProjection(cards,'idefix').priceCents,null);
 assert.equal(setProjection([cards[1],cards[1]],'n11').quantity,null);
 assert.equal(setProjection([...cards,undefined],'n11').priceCents,null);
});
test('Withheld prices remain unavailable without hiding stock',()=>{
 const cards=[card('A',3),card('B',3,100)];
 assert.deepEqual(setProjection(cards,'n11'),{quantity:3,priceCents:null,limiting:['A','B']});
});
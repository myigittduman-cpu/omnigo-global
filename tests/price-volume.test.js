import test from 'node:test';
import assert from 'node:assert/strict';
import {volumeComparison} from '../public/price-volume.js';
const base={company:{id:1},channel:'all',series:[{channel:'A',available:true,days:[]}]};
const product={channel:'A',sku:'ab',refundsVerified:true,netCents:5000,netQuantity:2};
const prior={...base,from:'2025-01-01',to:'2025-01-07',products:[product]};
const current={...base,from:'2025-01-08',to:'2025-01-14',previousFrom:prior.from,previousTo:prior.to,comparisonAvailable:true,products:[{...product,netQuantity:4}]};
test('compares realized prices and quantities on identical scope only',()=>{
 assert.deepEqual(volumeComparison(current,prior),[{channel:'A',sku:'ab',old:2500,price:1250,previous:2,recent:4}]);
 for(const change of [{company:{id:2}},{channel:'B'},{from:'2025-01-02'},{products:[product,product]},{products:[{...product,refundsVerified:false}]},{products:[{...product,netCents:null}]},{series:[{channel:'A',available:true,days:[{coverageLimited:true}]}]}])
  assert.deepEqual(volumeComparison(current,{...prior,...change}),[]);
});

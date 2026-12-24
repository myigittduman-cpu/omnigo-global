import test from 'node:test';
import assert from 'node:assert/strict';
import {cargoChoices,currentBarcode,trendyolPackages} from '../public/trendyol-cargo.js';

const row={id:2,provider:'Trendyol',orderNumber:'009',shippingLabels:[{packageId:'007',carrier:'Firma',format:'CODE128',value:'003'}]};
const target=trendyolPackages([row])[0];
const choice={name:'Yeni Firma',code:'A'};
const live={orderNumber:'009',packageId:'007',version:2,barcode:'003',carrier:'Firma',canChangeTrendyolCargo:true,pending:false,choices:[choice]};
const admin={user:{role:'admin'}};

test('Only authorised administrators can select an eligible live carrier',()=>{
 assert.deepEqual(cargoChoices(admin,target,live),[choice]);
 for(const state of [{user:{role:'client'}},{...admin,demo:true}])assert.deepEqual(cargoChoices(state,target,live),[]);
 for(const blocked of [{choices:[]},{canChangeTrendyolCargo:false},{pending:true},{version:null},{orderNumber:'9'},{packageId:'7'}]){
  assert.deepEqual(cargoChoices(admin,target,{...live,...blocked}),[]);
 }
});
test('Never print stale, pending, mismatched or ambiguous Trendyol package labels',()=>{
 assert.equal(currentBarcode(target,live),true);
 for(const updated of [{barcode:''},{barcode:'3'},{pending:true},{pending:undefined},{packageId:'7'},{orderNumber:'9'},{carrier:'Firma2'}]){
  assert.equal(currentBarcode(target,{...live,...updated}),false);
 }
 assert.deepEqual(trendyolPackages([row,{...row,id:3}]),[target]);
 assert.deepEqual(trendyolPackages([{provider:'n11'}]),[]);
 for(const patch of [{shippingLabels:[]},{draft:true},{cancelled:true},{customerReadOnly:true},{shippingLabels:[{packageId:'007',value:'New'}]}]){
  assert.throws(()=>trendyolPackages([row,{...row,...patch}]));
 }
});

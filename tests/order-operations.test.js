import test from 'node:test';
import assert from 'node:assert/strict';
import {orderStatusFilter,deadlineView,remainingTime} from '../public/order-operations.js';
import {checkedLabelReceipt,printableLabels} from '../public/shipment-cargo-slip.js';

test('restricted statuses are offered only with their respective server grants',()=>{
 assert.doesNotMatch(orderStatusFilter({}),/cancelled|returned/);
 const select=orderStatusFilter({status:'cancelled',data:{orderStatuses:['all','pending','cancelled']}});
 assert.match(select,/value="cancelled" selected/);
 assert.doesNotMatch(select,/returned/);
});

test('marketplace countdown warns at two hours and never invents a deadline',()=>{
 const now=Date.parse('2026-01-02T10:00:00+03:00');
 assert.equal(remainingTime('2026-01-02T09:00:01Z',now).tone,'normal');
 assert.equal(remainingTime('2026-01-02T09:00:00Z',now).tone,'soon');
 assert.equal(remainingTime('2026-01-02T07:00:00Z',now).tone,'expired');
 assert.equal(deadlineView(undefined),'');
 assert.equal(deadlineView('invalid'),'');
 assert.match(deadlineView('2026-01-02T09:00:00Z',true),/Son sevk/);
});

test('print a single verified carrier label per package and refuse conflicting records',async()=>{
 const code={packageId:'123',carrier:'Test',value:'000123',format:'CODE128'};
 const row={id:1,provider:'n11',orderNumber:'A',recipientName:'Test',deliveryAddress:'Deneme adresi',shippingLabels:[code]};
 assert.equal(printableLabels([row,row]).length,1);
 const data={cargoReceipt:true,companyId:2,company:{id:2},items:[row]};
 assert.equal(checkedLabelReceipt([row],data,2),data);
 for(const change of [{companyId:1},{company:{id:4}},{cargoReceipt:false},{items:[]},{items:[{...row,id:2}]},{items:[{...row,deliveryAddress:'New'}]},{items:[{...row,shippingLabels:[{...code,value:'321'}]}]},{items:[{...row,fulfillmentStatus:'returned'}]}]){
  assert.throws(()=>checkedLabelReceipt([row],{...data,...change},2));
 }
 const missing={...row,shippingLabels:[]},preview={...data,items:[missing]};
 assert.throws(()=>checkedLabelReceipt([missing],preview,2));
 assert.equal(checkedLabelReceipt([missing],preview,2,false),preview);
 for(const change of [{cancelled:true},{deliveryAddress:'Farklı'},{shippingLabels:[]},{shippingLabels:[{...code,carrier:'Diğer'}]},{shippingLabels:[{...code,value:'321'}]}]){
  assert.deepEqual(printableLabels([row,{...row,...change}]),[]);
 }
});

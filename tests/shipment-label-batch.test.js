import test from 'node:test';
import assert from 'node:assert/strict';
import {shipmentTable,shipmentLabelGroups} from '../public/shipments-view.js';
import {checkedBatchReceipt,deliveryLabelSnapshot} from '../public/shipment-cargo-slip.js';

const row=(id,order)=>({id,provider:'n11',orderNumber:order,recipientName:'Test',deliveryAddress:'Adres',quantity:1,
 productCode:'SKU'+id,shippingLabels:[{format:'CODE128',carrier:'Test',packageId:order,value:'000'+order}]});
const items=[row(1,'11'),row(2,'11'),row(3,'22'),row(4,'33')];
const model={layout:'invoice',canPrintLabel:true,canShare:true,canSelect:true,month:'2026-12',city:'all',provider:'all',
 filters:{},draftChanges:[],labelSelection:new Set(['1,2','4']),data:{items,invoiceGroups:[[1,2],[3],[4]],page:0,pageSize:10,total:3}};
const groups=[...shipmentLabelGroups(model)].filter(([key])=>model.labelSelection.has(key)).map(([,rows])=>rows);
const data={companyId:2,company:{id:2},cargoReceipt:true,items:groups.flat().reverse()};

test('Invoice selections use complete groups, independently from classic row actions',()=>{
 const html=shipmentTable(model);
 assert.equal((html.match(/data-label-choice=/g)||[]).length,3);
 assert.match(html,/data-label-choice="1,2"[^>]*checked/);
 assert.match(html,/2 sipariş seçildi/);
 assert.match(shipmentTable({...model,labelSelection:new Set()}),/data-label-batch disabled/);
 for(const flags of [{editMode:true},{canSelect:false},{canShare:false},{canPrintLabel:false},{readOnly:true},{layout:'classic'}]){
  assert.equal(shipmentLabelGroups({...model,...flags}).size,0);
 }
 assert.equal(shipmentLabelGroups({...model,data:{...model.data,items:items.slice(1)}}).has('1,2'),false);
});

test('Only selected orders are printed in display order, even for reversed responses',()=>{
 const result=checkedBatchReceipt(groups,data,2);
 assert.deepEqual(result.items.map(r=>r.id),[1,2,4]);
 assert.deepEqual(result.labelGroups.map(g=>g.length),[2,1]);
 for(const bad of [items,data.items.slice(1),[items[0],items[0],items[3]],[],[...data.items.slice(1),items[2]]]){
  assert.throws(()=>checkedBatchReceipt(groups,{...data,items:bad},2));
 }
 assert.throws(()=>checkedBatchReceipt([],data,2));
 assert.throws(()=>checkedBatchReceipt(groups,data,1));
 for(const flags of [{shippingLabels:[]},{recipientName:'Changed'},{cancelled:true},{draft:true},{customerReadOnly:true}]){
  assert.throws(()=>checkedBatchReceipt(groups,{...data,items:[{...data.items[0],...flags},...data.items.slice(1)]},2));
 }
});

test('Vizyona delivery documents keep every selected product without requiring carrier barcodes',()=>{
 const own=groups.map(group=>group.map(r=>({...r,shippingLabels:[]})));
 const raw={companyId:1,company:{id:1},cargoReceipt:true,items:own.flat()};
 const {orders}=deliveryLabelSnapshot(checkedBatchReceipt(own,raw,1));
 assert.deepEqual(orders.map(o=>o.orderNumber),['11','33']);
 assert.deepEqual(orders[0].products.map(p=>p.sku),['SKU1','SKU2']);
 assert.throws(()=>checkedBatchReceipt(own,{...raw,companyId:4,company:{id:4}},4));
});

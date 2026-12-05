import {deliverySummary} from './export-summary.js';

export const deliverySelectionKey=order=>order.selectionKey??order.id;
export function deliverySelectionEntries(items,selected){
 const entries=new Map();
 for(const order of items){
  if(!selected.has(deliverySelectionKey(order)))continue;
  for(const record of order.selectionRecords??[order])entries.set(record.id,{id:record.id,version:record.version});
 }
 return [...entries.values()];
}
// The list supplied here contains only exportable orders.
export function selectPageDeliveries(items,checked){
 return new Set(checked?items.map(deliverySelectionKey):[]);
}

/** All pages share the server's compact projection of the current eligible orders. */
export function deliverySelectionSummary(items,selected){
 const visible=items.filter(order=>selected.has(deliverySelectionKey(order)));
 if(!visible.length||!Object.hasOwn(visible[0],'identity'))return deliverySummary(visible);
 return {orderCount:new Set(visible.map(order=>order.identity)).size,
  productCount:visible.reduce((total,order)=>total+order.productCount,0)};
}

export function deliveryOutputSelection(model){
 return {city:model.city,...(model.cities?{cities:[...model.cities]}:{}),deliveryDate:model.date,
  orders:deliverySelectionEntries(model.selectable,model.selected)};
}

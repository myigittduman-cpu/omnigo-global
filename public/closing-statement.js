// The counts describe fully excluded orders only. Never infer quantities from money.
export function closingCounts(report){
 const {stats}=report;
 if(!stats||(!Object.hasOwn(stats,'excludedOrders')&&!Object.hasOwn(stats,'netOrders')))return '';
 const {orders,excludedOrders,netOrders}=stats;
 if(!report.admin||![orders,excludedOrders,netOrders].every(value=>Number.isSafeInteger(value)&&value>=0)
   ||orders-excludedOrders!==netOrders)return null;
 return excludedOrders.toLocaleString('tr-TR')+' iptal/iade · '+netOrders.toLocaleString('tr-TR')+' net sipariş';
}

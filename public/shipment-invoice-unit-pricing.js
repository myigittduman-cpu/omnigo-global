import {shipmentTableAmountCents} from './table-amounts.js';

export const hasMultipleShipmentUnits=items=>items.length>1||items.some(item=>Number.isSafeInteger(item.quantity)&&item.quantity>1);

// Faturanın satır tutarı kullanılır; sipariş toplamı veya farklı fiyatların ortalaması kullanılmaz.
export function shipmentInvoiceUnitAmounts(items){
 const groups=new Map();
 for(const item of items){
  const amount=shipmentTableAmountCents(item),quantity=item.quantity;
  const valid=Number.isSafeInteger(amount)&&amount>=0&&Number.isSafeInteger(quantity)&&quantity>0;
  const unit=valid&&amount%quantity===0?amount/quantity:null;
  const key=!valid?'unknown':unit===null?`${amount}/${quantity}`:`unit:${unit}`;
  if(!groups.has(key))groups.set(key,{unitCents:unit,lineCents:valid?amount:null,lineQuantity:valid?quantity:null,quantity:0});
  const group=groups.get(key);
  group.quantity=group.quantity===null||!Number.isSafeInteger(quantity)||quantity<1||!Number.isSafeInteger(group.quantity+quantity)?null:group.quantity+quantity;
 }
 return [...groups.values()];
}

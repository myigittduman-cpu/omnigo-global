import {t as i18nT,text as i18nText,html as i18nHtml} from './i18n.js';
import {cancellationState} from './order-cancellation.js';
import {orderAmountView} from './order-pricing.js';
import {shipmentRowStatus} from './shipment-status.js';
import {esc,money} from './ui.js';

export function amazonCancellationAmountView(order){
 if(order.provider!=='Amazon Türkiye'||order.state!=='CANCELED'||order.amazonRemainingCents!==0)return '';
 const lines=(order.products||[]).filter(product=>Number.isSafeInteger(product.unitPriceCents));
 const prices=lines.map(product=>{
  const identifier=lines.length>1?(product.sku||product.title):'';
  return '<small>'+esc(i18nT('Siparişteki birim fiyat'))+(identifier?' ('+esc(identifier)+')':'')+' · '+money(product.unitPriceCents)+'</small>';
 });
 return '<strong>'+money(order.amazonRemainingCents)+'</strong><small>'+esc(i18nT('İptal sonrası tutar'))+'</small>'+prices.join('');
}

// Display-only projections. Never overwrite stored amounts or feed report totals.
export function orderTableAmountView(order){
 const cancelledAmazon=amazonCancellationAmountView(order);
 if(cancelledAmazon)return cancelledAmazon;
 if(order.provider==='Amazon Türkiye'&&!Number.isSafeInteger(order.grossCents))return '—';
 const cancellation=cancellationState(order);
 if(cancellation&&(!cancellation.partial||cancellation.operationalOnly))return '—';
 const partial=!!cancellation?.partial;
 const amount=order.grossCents-order.cancelCents;
 const net=amount-order.returnCents;
 const primary=partial?i18nHtml`<strong>${money(amount)}</strong><small>İptal sonrası tutar</small>`:orderAmountView(order);
 return `${primary}${order.returnCents?i18nHtml`<small>İade: ${money(order.returnCents)}</small>`:''}${order.returnCents?i18nHtml`<small>Kalan: ${money(net)}</small>`:''}`;
}

export function shipmentAmountHidden(row){
 const cancellation=cancellationState(row);
 return shipmentRowStatus(row)==='cancelled'||!!(cancellation&&!cancellation.partial);
}
export function shipmentTableAmountCents(row){
 if(shipmentAmountHidden(row))return null;
 return Number.isSafeInteger(row.invoiceCents)?row.invoiceCents:null;
}

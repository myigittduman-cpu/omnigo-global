import {escapeWebsite as esc} from './website-format.js';

export const storefrontPaymentLabels=Object.freeze({bankTransfer:'Havale/EFT',cashOnDelivery:'Kapıda Ödeme'});
export const enabledStorefrontPayments=shop=>Object.keys(storefrontPaymentLabels).filter(method=>shop?.paymentMethods?.[method]===true);
export const storefrontPaymentLabel=method=>Object.hasOwn(storefrontPaymentLabels,method)?storefrontPaymentLabels[method]:'';

export function storefrontPaymentFields(shop,{name='paymentMethod',selected=''}={}){
 const methods=enabledStorefrontPayments(shop);
 if(!methods.length)return '';
 const active=methods.includes(selected)?selected:methods[0];
 return `<fieldset class="site-payment-options"><legend>Ödeme yöntemi</legend>${methods.map(method=>`<label><input type="radio" name="${esc(name)}" value="${method}" required ${method===active?'checked':''}>${storefrontPaymentLabels[method]}</label>`).join('')}</fieldset>`;
}

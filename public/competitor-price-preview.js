import {html,t} from './i18n.js';
import {money} from './ui.js';

const maximum=100000000000;
const valid=value=>Number.isSafeInteger(value)&&value>0&&value<=maximum;
function hundredths(value){
 if(typeof value!=='string'||!/^\d{1,10}(?:[.,]\d{1,2})?$/.test(value.trim()))return null;
 const [whole,part='']=value.trim().split(/[.,]/);
 return Number(whole)*100+Number(part.padEnd(2,'0'));
}

/** All amounts are cents. Rates are basis points of the final sale price. */
export function pricePreview(competitorCents,{cost,commission,expense,margin,floor}){
 const base=hundredths(cost),fees=hundredths(commission),extra=hundredths(expense);
 const target=hundredths(margin),limit=hundredths(floor);
 if(!valid(competitorCents)||!valid(base)||[fees,extra,target,limit].includes(null)||
    base+extra>maximum||limit>maximum||fees+target>=10000)return null;
 const protectedCents=Math.ceil((base+extra)*10000/(10000-fees-target));
 const suggested=Math.max(competitorCents,limit,protectedCents);
 if(!valid(suggested))return null;
 const profit=suggested-base-extra-Math.ceil(suggested*fees/10000);
 return {suggested,profit};
}

export function previewControl(row,offer){
 if(!valid(offer?.price)||!valid(row.priceCents)||typeof row.listingKey!=='string'||!/^[a-f0-9]{64}$/.test(row.listingKey))return '';
 return html`<details data-price-preview="${row.listingKey}" data-offer="${offer.price}" data-observed="${Date.parse(offer.at)}">
  <summary>Fiyat önerisi</summary></details>`;
}

function update(control,current){
 const output=control.querySelector('output');
 if(!output)return;
 const age=Date.now()-Number(control.dataset.observed);
 if(!current()||!(age>=0&&age<=21600000)){
  output.textContent=t('Güncel rakip fiyatı için yenileyin.');
  return;
 }
 const values=Object.fromEntries([...control.querySelectorAll('input')].map(input=>[input.dataset.amount,input.value]));
 const result=pricePreview(Number(control.dataset.offer),values);
 output.textContent=result
  ?t('Önerilen fiyat')+' · '+money(result.suggested)+' / '+t('Tahmini kâr')+' · '+money(result.profit)
  :t('Tüm alanları doldurun. Komisyon ve marj toplamı %100’den az olmalı.');
}

// Inputs live only inside the open page, outside any form. No storage or remote calls.
export function bindPricePreview(frame,current){
 frame.addEventListener('toggle',event=>{
  const control=event.target;
  if(!control.matches('details[data-price-preview]')||!control.open||!current())return;
  if(!control.querySelector('output')){
   const fields=[['cost','Maliyet (KDV dahil, TL)'],['commission','Komisyon (%)'],['expense','Ek gider (TL)'],
    ['margin','Asgari marj (%)'],['floor','Alt limit (TL)']];
   control.insertAdjacentHTML('beforeend',html`<div class="competitor-calculator">
    <small>Rakip fiyatı, marjı koruyan fiyat ve alt limit arasından en yükseği önerilir. Girdiler kaydedilmez.</small>
    ${fields.map(([key,label])=>`<label>${t(label)}<input data-amount="${key}" inputmode="decimal" autocomplete="off" maxlength="13" placeholder="0,00"></label>`).join('')}
    <output aria-live="polite"></output></div>`);
  }
  update(control,current);
 },true);
 frame.addEventListener('input',event=>{
  const control=event.target.closest('details[data-price-preview]');
  if(control)update(control,current);
 });
}

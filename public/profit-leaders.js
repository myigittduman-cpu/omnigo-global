import {currentLocale,html,t} from './i18n.js';
import {money,esc} from './ui.js';
import {orderMargin} from './profitability-sale-amount.js';
import {stockCodeGroups} from './stock-code-groups.js';

const cents=Number.isSafeInteger;
function eligible(order){
 if(order?.status!=='reconciled'||order.financialStatus!=='reconciled'||order.purchaseStatus!=='known'||
    order.currentPurchaseCost!==false||!cents(order.salesCents)||order.salesCents<=0||
    !cents(order.afterDeductionsCents)||!cents(order.purchaseCents)||order.purchaseCents<=0||
    !Array.isArray(order.products)||!order.products.length||
    order.products.some(p=>typeof p?.sku!=='string'||!p.sku.trim()||p.currentPurchaseCost))return null;
 const groups=stockCodeGroups(order.products,p=>p.sku);
 return groups.length===1?groups[0].code:null;
}

// Order-level fees cannot be allocated reliably across different stock codes.
export function profitLeaders(rows){
 const groups=new Map();
 for(const order of rows){
  const sku=eligible(order);
  if(!sku)continue;
  const key=sku.toUpperCase();
  const group=groups.get(key)??{sku,title:order.products[0].title,count:0,status:'reconciled',salesCents:0,purchaseCents:0,afterDeductionsCents:0};
  for(const field of ['salesCents','purchaseCents','afterDeductionsCents'])group[field]+=order[field];
  group.count++;
  group.profit=group.afterDeductionsCents-group.purchaseCents;
  if(![group.profit,group.salesCents,group.purchaseCents,group.afterDeductionsCents].every(cents))group.overflow=true;
  groups.set(key,group);
 }
 const safe=[...groups.values()].filter(item=>!item.overflow);
 const included=safe.reduce((sum,item)=>sum+item.count,0);
 const leaders=safe.filter(item=>item.profit>0).sort((a,b)=>b.profit-a.profit||a.sku.localeCompare(b.sku,currentLocale())).slice(0,10);
 return {included,excluded:rows.length-included,leaders};
}

export function profitLeadersPanel(report){
 if(!Array.isArray(report?.rows)||!report.rows.length)return '';
 const {included,excluded,leaders}=profitLeaders(report.rows);
 return html`<details class="report-panel finance-report-panel" data-profit-leaders>
  <summary><strong>En kârlı ürünler</strong> · Bu sayfada ${included} / ${report.rows.length} sipariş değerlendirildi</summary>
  <p class="report-note">Yalnızca bu sayfadaki tek stok kodlu, sipariş maliyeti ve ekstre hakedişi doğrulanmış siparişler kullanılır. ${excluded} sipariş kapsam dışında. Hakediş banka tahsilatı anlamına gelmez.</p>
  ${leaders.length?html`<div tabindex="0" class="corporate-table-viewport" aria-label="Kâra göre ilk 10 ürün">
   <table class="corporate-table"><thead><tr><th scope="col">Stok kodu</th><th scope="col">Ürün</th><th scope="col">Sipariş</th><th scope="col">Kâr</th><th scope="col">Marj</th></tr></thead>
   <tbody>${leaders.map(item=>html`<tr><th scope="row">${esc(item.sku)}</th><td>${esc(item.title||'—')}</td>
    <td class="finance-number">${item.count}</td><td class="finance-number">${money(item.profit)}</td>
    <td class="finance-number">${esc(orderMargin(item,currentLocale()))}</td></tr>`).join('')}</tbody></table></div>`
   :html`<p class="report-empty">${t('Bu sayfada doğrulanmış pozitif kâr yok.')}</p>`}
 </details>`;
}

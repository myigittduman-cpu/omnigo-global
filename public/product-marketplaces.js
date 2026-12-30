import {marketplaceLogo} from './marketplace-branding.js';
import {esc} from './ui.js';

export function marketplaceStockRows(listings){
 return Array.isArray(listings)?listings:listings&&typeof listings==='object'?Object.values(listings):[];
}

const labels={open:'Satışa açık',closed:'Satışa kapalı',empty:'Stok yok',unknown:'Doğrulama bekliyor'};
const priority={open:3,unknown:2,empty:1,closed:0};
function offerState(stock){
 if(stock.catalogPresent===false||(stock.health&&stock.health!=='current'))return 'unknown';
 if(stock.saleState==='depleted')return 'empty';
 if(stock.saleActive===false)return 'closed';
 if(stock.quantity===0)return 'empty';
 return stock.saleActive===true&&Number.isSafeInteger(stock.quantity)&&stock.quantity>0?'open':'unknown';
}

export const stockSaleLabel=stock=>labels[offerState(stock)];

export function productMarketplaces(providers=[],listings){
 const statuses=new Map();
 for(const listing of marketplaceStockRows(listings)){
  if(listing.catalogPresent===false)continue;
  const previous=statuses.get(listing.provider);
  const current=offerState(listing);
  if(!previous||priority[current]>priority[previous])statuses.set(listing.provider,current);
 }
 const visible=listings?providers.filter(provider=>statuses.has(provider)):providers;
 if(!visible.length)return '';
 return `<span class="product-marketplaces" role="list" aria-label="Ürünün bağlı olduğu pazaryerleri">${visible.map(provider=>{
  const state=statuses.get(provider);
  const label=state?provider+' · '+labels[state]:provider;
  const closed=state==='closed'||state==='empty';
  return `<span role="listitem"${closed?' class="listing-sale-closed"':''} title="${esc(label)}" aria-label="${esc(label)}">${marketplaceLogo(provider,label)}${closed?'<span class="marketplace-sale-closed-mark" aria-hidden="true">×</span>':''}</span>`;
 }).join('')}</span>`;
}

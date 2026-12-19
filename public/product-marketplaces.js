import {marketplaceLogo} from './marketplace-branding.js';
import {esc} from './ui.js';

export function marketplaceStockRows(listings){
 return Array.isArray(listings)?listings:listings&&typeof listings==='object'?Object.values(listings):[];
}

export function productMarketplaces(providers=[],listings){
 const statuses=new Map();
 for(const listing of marketplaceStockRows(listings)){
  if(listing.catalogPresent===false)continue;
  const previous=statuses.get(listing.provider);
  const current=listing.saleActive===true?'open':listing.saleActive===false?'closed':'unknown';
  if(!previous||current==='open'||previous==='closed')statuses.set(listing.provider,current);
 }
 const visible=listings?providers.filter(provider=>statuses.has(provider)):providers;
 if(!visible.length)return '';
 const labels={open:'Satışa açık',closed:'Satışa kapalı',unknown:'Doğrulama bekliyor'};
 return `<span class="product-marketplaces" role="list" aria-label="Ürünün bağlı olduğu pazaryerleri">${visible.map(provider=>{
  const state=statuses.get(provider);
  const label=state?provider+' · '+labels[state]:provider;
  const closed=state==='closed';
  return `<span role="listitem"${closed?' class="listing-sale-closed"':''} title="${esc(label)}" aria-label="${esc(label)}">${marketplaceLogo(provider,label)}${closed?'<span class="marketplace-sale-closed-mark" aria-hidden="true">×</span>':''}</span>`;
 }).join('')}</span>`;
}

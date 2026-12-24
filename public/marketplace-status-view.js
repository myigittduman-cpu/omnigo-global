import {esc,money} from './ui.js';
import {html,t,currentLocale} from './i18n.js';
import {marketplaceLogo} from './marketplace-branding.js';
import {tableSizeControl} from './table-size.js';
import {paginationButtons} from './pagination-controls.js';
import {productIdentifiers} from './product-identifiers.js';

const statuses={
 active:'Satışa açık',closed:'Satışa kapalı',out_of_stock:'Stok yok',not_found:'İlan yok',
 unknown:'Doğrulanamadı',conflict:'Eşleşme belirsiz',unmatched:'Eşleşme bekliyor',
};
const presenceLabels={present:'Var',missing:'Yok',review:'Kontrol',unknown:'Veri yok'};
const count=value=>Number.isSafeInteger(value)?value.toLocaleString(currentLocale()):'—';
const price=value=>Number.isSafeInteger(value)?money(value):'—';
const nameOf=item=>item.name||item.sku||item.barcode||t('Ürün');
const codes=item=>[item.sku,item.barcode!==item.sku&&item.barcode].filter(Boolean).join(' · ');
const channels=data=>data.providers.filter(p=>p.name!=='Shopify');
const checked=p=>{
 const date=new Date(p.checkedAt);
 return p.checkedAt&&Number.isFinite(date.valueOf())?date.toLocaleString(currentLocale(),{timeZone:'Europe/Istanbul',dateStyle:'short',timeStyle:'short'}):'—';
};
function channelCount(p,presence){
 if(presence)return p.listingCount==null?t('Veri bekleniyor'):html`${count(p.listingCount)} ürün`;
 return p.ready&&p.activeCount!=null?html`${count(p.activeCount)} aktif · ${count(p.totalQuantity)} adet`:t('Veri bekleniyor');
}

export function marketplaceSummary(data){
 const all=html`<button type="button" class="comparison-channel comparison-all" data-channel="" aria-pressed="${!data.provider}">
  <span>Tüm pazaryerleri</span><strong>${count(data.cardCount)} stok kartı</strong></button>`;
 return all+channels(data).map(p=>html`<button type="button" class="comparison-channel" data-channel="${esc(p.name)}" aria-pressed="${p.name===data.provider}"
  title="Son kontrol · ${esc(checked(p))}">${marketplaceLogo(p.name,'')}<span>${esc(p.name)}</span>
  <strong>${channelCount(p,data.presence)}</strong>
  ${p.ready&&!p.complete?'<small>'+t('Kısmi katalog')+'</small>':''}
  ${data.presence?html`<small class="comparison-checked">Son kontrol · ${esc(checked(p))}</small>`:''}</button>`).join('');
}

function indicator(status){
 const key=Object.hasOwn(statuses,status)?status:'unknown';
 return `<span class="comparison-state" data-state="${key}">${esc(t(statuses[key]))}</span>`;
}
function facts(market,showPrices){
 if(!market||market.status==='not_found'||(market.quantity==null&&market.priceCents==null))return '';
 return html`<span class="comparison-values"><span>${count(market.quantity)} adet</span>${showPrices?'<span>'+price(market.priceCents)+'</span>':''}</span>`;
}
function offerCodes(offer){
 const values=[codes(offer),offer.catalogId].filter(Boolean);
 return values.length?`<small><bdi dir="ltr" translate="no">${esc(values.join(' · '))}</bdi></small>`:'';
}
function otherOfferDetails(offers,showPrices){
 if(!offers?.length)return '';
 return html`<details><summary>Diğer ilan kayıtları (${count(offers.length)})</summary>
  ${offers.map(offer=>`<div>${indicator(offer.status)}${offerCodes(offer)}${facts(offer,showPrices)}</div>`).join('')}
 </details>`;
}
function cell(market,showPrices,comparePresence){
 const many=market?.offers?.length>1;
 const presence=Object.hasOwn(presenceLabels,market?.presence)?market.presence:'unknown';
 const opening=comparePresence
  ?`<td data-presence="${presence}"><strong class="comparison-presence">${esc(t(presenceLabels[presence]))}</strong>`
  :'<td>';
 const sale=!comparePresence||presence==='present'?indicator(market?.status):'';
 return `${opening}${sale}${facts(market,showPrices)}
  ${many?html`<small>${count(market.offers.length)} ilan</small>`:''}</td>`;
}

export function marketplaceMatrix(data){
 if(!data.items.length)return html`<p class="comparison-empty">Bu seçimle eşleşen ürün bulunamadı.</p>`;
 const providers=channels(data);
 const priority=p=>p.name===data.provider?0:data.presence&&p.name===data.target?1:2;
 const ordered=providers.sort((a,b)=>priority(a)-priority(b));
 const heading=p=>`<th scope="col">${marketplaceLogo(p.name,'')}${esc(p.name)}</th>`;
 const row=item=>`<tr data-comparison-row="${esc(item.key)}">
  <th scope="row"><button type="button" class="comparison-product" data-comparison-product="${esc(item.key)}">
   <strong>${esc(nameOf(item))}</strong><small>${esc(codes(item))}</small></button></th>
  ${ordered.map(p=>cell(item.markets?.[p.name],data.showPrices!==false,data.presence)).join('')}</tr>`;
 return html`<div class="comparison-scroll" tabindex="0" role="region" aria-label="Pazaryeri karşılaştırması">
  <table class="comparison-table"><thead><tr><th scope="col">Ürün / Stok kodu</th>${ordered.map(heading).join('')}</tr></thead>
  <tbody>${data.items.map(row).join('')}</tbody></table></div>`;
}

export function marketplacePages(data){
 const pages=Math.ceil(data.total/data.pageSize);
 return tableSizeControl(data.pageSize,10)+(pages>1?paginationButtons({page:data.page,count:pages,attribute:'data-comparison-page'}):'');
}

export function listingSources(data,item){
 const names=channels(data).filter(p=>{
  const market=item.markets?.[p.name];
  return p.ready&&p.code&&market?.status==='active'&&!market.otherOffers?.length&&
   market.offers?.filter(offer=>offer.status==='active').length===1;
 }).map(p=>p.name);
 const preferred=[data.provider,'Hepsiburada'].find(name=>names.includes(name));
 return preferred?[preferred,...names.filter(n=>n!==preferred)]:names;
}

export function marketplaceDetail(data,item,allowCreate){
 const sources=listingSources(data,item);
 const showPrices=data.showPrices!==false;
 const missingAt=p=>{
  const market=item.markets?.[p.name];
  return Boolean(p.code&&p.ready&&p.complete&&market?.status==='not_found'&&!market.offers?.length&&!market.otherOffers?.length);
 };
 const hasTarget=allowCreate&&showPrices&&channels(data).some(missingAt);
 const canCreate=hasTarget&&sources.length>0;
 const options=sources.map(name=>`<option value="${esc(name)}">${esc(name)}</option>`).join('');
 const rows=channels(data).map(p=>{
  const market=item.markets?.[p.name];
  const missing=missingAt(p);
  const others=market?.otherOffers;
  const entries=market?.offers?.length&&(market.offers.length>1||others?.length)?market.offers:[market];
  return entries.map((offer,i)=>html`<tr>
   ${i===0?`<th scope="rowgroup" rowspan="${entries.length}"><div class="comparison-identity">${marketplaceLogo(p.name,'')}<span>${esc(p.name)}<small>${esc(checked(p))}</small></span></div></th>`:''}
   <td>${indicator(offer?.status)}${entries.length>1||others?.length?offerCodes(offer):''}
    ${i===0?otherOfferDetails(others,showPrices):''}</td>
   <td>${count(offer?.quantity)}</td>${showPrices?`<td>${price(offer?.priceCents)}</td>`:''}
   ${canCreate?`<td>${missing?html`<button type="button" class="btn" data-create-market="${esc(p.name)}">Ürünü bu pazaryerine aç</button>`:'—'}</td>`:''}</tr>`).join('');
 }).join('');
 return html`<div class="comparison-heading">
  <div><h3>${esc(nameOf(item))}</h3><small>${esc(codes(item))}</small></div>
  ${canCreate?html`<label>İlan bilgisi kaynağı<select data-comparison-source>${options}</select></label>`:''}
 </div>
 ${hasTarget&&!sources.length?html`<p class="form-help">Ön doldurma için tek bir ilana bağlı, satışa açık bir kaynak gerekli.</p>`:''}
 <div class="comparison-scroll" tabindex="0" role="region" aria-label="Ürün Bazında Pazaryeri Analizi">
  <table class="comparison-table comparison-details"><thead><tr><th scope="col">Pazaryeri / Son kontrol</th>
  <th scope="col">Satış durumu</th><th scope="col">Stok adedi</th>${showPrices?html`<th scope="col">Satış fiyatı</th>`:''}${canCreate?html`<th scope="col">İşlem</th>`:''}
  </tr></thead><tbody>${rows}</tbody></table></div>${productIdentifiers(item)}`;
}

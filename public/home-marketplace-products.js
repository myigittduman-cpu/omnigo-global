import {usesVizyonaInventory} from './customer-workspace-standard.js';
import {tableSizeControl} from './table-size.js';
import {api} from './api.js';
import {esc,money,toast} from './ui.js';
import {currentLocale,html,t} from './i18n.js';
import {contentError,loadingState} from './content-state.js';
import {showDesktopDialog} from './desktop-dialog.js';
import {inventoryCapabilities} from './inventory-capabilities.js';
import {latestPageRead} from './latest-page-read.js';
import {marketplaceLogo} from './marketplace-branding.js';
import {marketplaceVisible} from './marketplace-visibility.js';
import {paginationButtons} from './pagination-controls.js';
import {bindIdentifierCopy} from './product-identifiers.js';
import {configureSearchInput} from './search-input.js';
import {tableCopyButton,tableCopyLine} from './table-copy-button.js';
import {preserveTablePosition,scrollTableStart} from './table-page-scroll.js';
import {sameWorkspace,workspaceToken} from './workspace-context.js';
import {watchStockChanges} from './workspace-page-cache.js';

if(typeof document!=='undefined'){
 const style=document.createElement('link');
 style.rel='stylesheet';style.href=new URL('home-marketplace-products.css',import.meta.url).href;
 document.head.append(style);
}

const order=['Hepsiburada','n11','idefix','PTT AVM','Pazarama','Koçtaş','Trendyol','Amazon Türkiye','Çiçeksepeti','MediaMarkt Türkiye','Teknosa'];
// Seller-site shortcuts and historical sales are not evidence of a current catalogue connection.
export function homeMarketplaceChannels(state){
 const company=Number(state.company),channels=state.data?.inventoryLayout?.marketplaceChannels;
 if(!Array.isArray(channels)||state.demo||!['admin','client'].includes(state.user?.role)||
    !Number.isSafeInteger(company)||company<1||Number(state.data.company?.id)!==company||
    (state.user.role==='client'&&state.user.companyId!=null&&Number(state.user.companyId)!==company))return [];
 const rights=inventoryCapabilities(state);
 return rights.view&&(rights.viewMarketplaceStocks||usesVizyonaInventory(state))?order.filter(name=>channels.includes(name)&&(marketplaceVisible(name)||name==='Teknosa')):[];
}

const count=n=>n.toLocaleString(currentLocale());
function stamp(value){
 const date=new Date(value);
 return value&&Number.isFinite(date.valueOf())?date.toLocaleString(currentLocale(),{timeZone:'Europe/Istanbul',dateStyle:'short',timeStyle:'short'}):'—';
}
function code(value,label){
 return value?tableCopyLine(`<bdi dir="ltr" translate="no">${esc(value)}</bdi>`,tableCopyButton({label:t(label),data:{'product-code-copy':value}})):'—';
}
export function homeMarketplacePrices(state,data){
 return !usesVizyonaInventory(state)&&data.showPrices===true&&inventoryCapabilities(state).viewSales;
}
const sourceChannels=['n11','idefix','PTT AVM','Pazarama','Çiçeksepeti'];
export const offerChannels=Object.freeze(['Trendyol','Amazon Türkiye','Hepsiburada','Koçtaş','MediaMarkt Türkiye','Teknosa',...sourceChannels]);
export function offerSourceReady(data){
 return offerChannels.includes(data.provider)&&(!sourceChannels.includes(data.provider)||data.competitorSource==='ready');
}
export function canOpenMarketAnalysis(state,data){
 return data.ready===true&&data.filter==='active'&&offerSourceReady(data)&&homeMarketplacePrices(state,data)
  &&homeMarketplaceChannels(state).includes(data.provider);
}
export function productTable(data,hasSearch,prices){
 if(!data.ready)return contentError(t('Güncel katalog henüz doğrulanamadı. Son aktarımdan sonra yenileyin.'));
 const unknown=data.filter==='unknown';
 if(!data.items.length){
  if(!unknown&&data.unverifiedCount)return html`<p>Stoklu ilanların satış durumu doğrulanamadı. Bu kayıtları ayrı olarak inceleyebilirsiniz.</p>`;
  if(!data.complete)return html`<p>Aktarım henüz tamamlanmadı. Bu seçim için doğrulanmış kayıt bulunamadı.</p>`;
  if(hasSearch)return html`<p>Aramanızla eşleşen ürün bulunamadı.</p>`;
  return unknown?html`<p>Doğrulama bekleyen ürün bulunamadı.</p>`:html`<p>Bu pazaryerinde satışa açık ve stoklu ürün bulunamadı.</p>`;
 }
 const label=unknown?t('Doğrulanamadı'):t('Satışa açık');
 return html`<table><thead><tr><th scope="col">Ürün</th><th scope="col">Marka</th><th scope="col">Stok kodu</th>
  <th scope="col">Barkod</th><th scope="col" class="market-number">Stok</th>
  ${prices?html`<th scope="col" class="market-number">Satış fiyatı</th>`:''}<th scope="col">İlan durumu</th></tr></thead><tbody>
  ${data.items.map(row=>html`<tr data-listing-key="${esc(row.listingKey)}">
   <td><strong>${esc(row.name||row.sku||'—')}</strong></td><td>${esc(row.brand||'—')}</td>
   <td>${code(row.sku,'Stok kodunu kopyala')}</td><td>${code(row.barcode,'Barkodu kopyala')}</td>
   <td class="market-number" data-quantity="${row.quantity}">${count(row.quantity)} adet</td>
   ${prices?`<td class="market-number" data-price-cents="${Number.isSafeInteger(row.priceCents)?row.priceCents:''}">${Number.isSafeInteger(row.priceCents)?money(row.priceCents):esc(t('Doğrulanamadı'))}</td>`:''}
   <td><span class="market-product-status" data-status="${data.filter}">${esc(label)}</span></td></tr>`).join('')}
 </tbody></table>`;
}

export function openMarketplaceProducts(channel,state){
 if(!homeMarketplaceChannels(state).includes(channel)){toast(t('Pazaryeri bağlantısı veya görüntüleme izni bulunamadı.'));return null;}
 const token=workspaceToken(state);
 const dialog=document.createElement('dialog');
 dialog.className='inventory-dialog home-marketplace-products';
 dialog.dataset.marketChannel=channel;
 dialog.setAttribute('aria-labelledby','market-products-heading');
 dialog.innerHTML=html`<div class="dialog-head"><h2 id="market-products-heading"></h2>
  <button type="button" class="btn close">Geri</button></div>
  <div class="dialog-body" data-page-scope>
   <form role="search" class="market-product-filters">
    ${marketplaceLogo(channel,'')}
    <input type="search" name="query" aria-label="Ürün ara" placeholder="Ürün, marka, stok kodu veya barkod" maxlength="120">
    <button class="btn" type="submit">Ara</button>
    <button class="btn" type="button" data-market-reload>Yenile</button>
   </form>
   <div class="market-product-summary"><span role="status" aria-live="polite"></span>
    <button class="btn" type="button" data-market-analysis hidden>Rakip Fiyat Analizi</button>
    <button class="btn" type="button" data-market-switch hidden></button>
   </div>
   <div class="market-product-scroll" data-page-frame tabindex="0" role="region" aria-label="Pazaryeri ürünleri">${loadingState('Ürünler yükleniyor…')}</div>
   <nav data-page-height="content" aria-label="Ürün sayfaları"></nav>
  </div>`;
 document.body.append(dialog);
 const heading=dialog.querySelector('h2'),form=dialog.querySelector('form'),input=form.elements.query;
 const caption=dialog.querySelector('[role="status"]'),switcher=dialog.querySelector('[data-market-switch]');
 const frame=dialog.querySelector('[data-page-frame]'),nav=dialog.querySelector('nav');
 const analysis=dialog.querySelector('[data-market-analysis]');
 const current=()=>dialog.open&&dialog.isConnected&&sameWorkspace(state,token)&&homeMarketplaceChannels(state).includes(channel);
 const model={query:'',page:0,filter:'active'},reads=latestPageRead(model,current);
 let pending=false,markup='',pageButtons='';
 const title=()=>channel+' · '+t(model.filter==='active'?'Satışa açık ürünler':'Satış durumu doğrulanamayan ürünler');
 async function load(change={},move=false){
  if(!current()){if(dialog.open)dialog.close();return;}
  Object.assign(model,change);
  const {page,filter,query}=model;
  const read=reads.begin();
  pending=false;
  frame.setAttribute('aria-busy','true');
  if(heading.textContent!==title()){
   heading.textContent=title();
   caption.textContent='';switcher.hidden=true;analysis.hidden=true;
   frame.innerHTML=loadingState('Ürünler yükleniyor…');nav.replaceChildren();markup=pageButtons='';
  }
  try{
   const params=new URLSearchParams({company:token.company,provider:channel,query,filter,page,pageSize:model.pageSize||20});
   const data=await api('/inventory/marketplace-products?'+params,'GET',undefined,{signal:read.signal});
   if(!read.active())return;
   if(data?.provider!==channel||data.filter!==filter||!Array.isArray(data.items)||!Number.isSafeInteger(data.total)||
      !Number.isSafeInteger(data.page)||!Number.isSafeInteger(data.pageSize)||data.pageSize<1||
      data.items.some(item=>item?.status!==filter||!Number.isSafeInteger(item.quantity)||item.quantity<1))
    throw new Error(t('Pazaryeri verileri doğrulanamadı.'));
   model.page=data.page;
   analysis.hidden=!canOpenMarketAnalysis(state,data);
   switcher.hidden=filter==='active'&&!data.unverifiedCount;
   switcher.textContent=filter==='unknown'?t('Satışa açık ürünleri göster'):t('Satış durumu doğrulanamayanlar')+' ('+count(data.unverifiedCount||0)+')';
   const countText=data.ready&&(data.total||data.complete&&!data.unverifiedCount)?count(data.total)+' '+t('ilan'):'';
   caption.textContent=[countText,data.ready&&!data.complete?t('Kısmi katalog'):'',t('Son kontrol')+' · '+stamp(data.checkedAt)].filter(Boolean).join(' · ');
   const view=productTable(data,Boolean(query),homeMarketplacePrices(state,data));
   const pages=Math.ceil(data.total/data.pageSize);
   const controls=data.total>20?tableSizeControl(data.pageSize)+paginationButtons({page:data.page,count:pages,attribute:'data-market-page'}):'';
   if(view!==markup){
    const restore=preserveTablePosition(frame);
    frame.innerHTML=markup=view;
    restore();
   }
   if(controls!==pageButtons){
    nav.innerHTML=pageButtons=controls;
    for(const button of nav.querySelectorAll('button'))button.dataset.pageControl='';
   }
   if(move)scrollTableStart(dialog,'[data-page-frame]');
  }catch(error){
   if(!read.active())return;
   markup=pageButtons='';nav.replaceChildren();caption.textContent='';switcher.hidden=true;analysis.hidden=true;
   frame.innerHTML=contentError(error.message);
  }finally{
   if(read.finish()){
    frame.removeAttribute('aria-busy');
    if(pending)refresh();
   }
  }
 }
 function refresh(){
  if(!current()){if(dialog.open)dialog.close();return;}
  if(document.hidden||model.loading){pending=true;return;}
  void load();
 }
 configureSearchInput(input);
 bindIdentifierCopy(dialog,current);
 dialog.querySelector('.close').onclick=()=>dialog.close();
 form.onsubmit=event=>{event.preventDefault();void load({query:input.value.trim(),page:0});};
 form.querySelector('[data-market-reload]').onclick=()=>void load();
 analysis.onclick=async()=>{
  if(!current()||analysis.hidden||analysis.disabled)return;
  analysis.disabled=true;
  try{
   const {openCompetitorAnalysis}=await import('./competitor-analysis.js');
   if(current()&&!analysis.hidden)openCompetitorAnalysis(state,{provider:channel,query:model.query});
  }catch{if(current())toast(t('Rakip Fiyat Analizi açılamadı. Yeniden deneyin.'));}
  finally{analysis.disabled=false;}
 };
 switcher.onclick=()=>void load({page:0,filter:model.filter==='active'?'unknown':'active'});
 nav.onchange=event=>void load({pageSize:Number(event.target.value),page:0},true);
 nav.onclick=event=>{
  const button=event.target.closest('[data-market-page]');
  if(button)void load({page:Number(button.dataset.marketPage)},true);
 };
 const unsubscribe=watchStockChanges(token.company,refresh);
 const timer=setInterval(refresh,60000);
 document.addEventListener('visibilitychange',refresh);
 dialog.addEventListener('close',()=>{
  reads.cancel();unsubscribe();clearInterval(timer);document.removeEventListener('visibilitychange',refresh);dialog.remove();
 },{once:true});
 showDesktopDialog(dialog);void load();
 return dialog;
}

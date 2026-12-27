import {homeMarketplaceChannels,homeMarketplacePrices,offerChannels as channels,offerSourceReady} from './home-marketplace-products.js';
import {api} from './api.js';
import {bindOfferTabs} from './competitor-tabs.js';
import {previewControl} from './competitor-price-preview.js';
import {esc,money,toast} from './ui.js';
import {currentLocale,html,t} from './i18n.js';
import {contentError,loadingState} from './content-state.js';
import {showDesktopDialog} from './desktop-dialog.js';
import {latestPageRead} from './latest-page-read.js';
import {watchStockTable} from './workspace-page-cache.js';
import {marketplaceLogo} from './marketplace-branding.js';
import {paginationButtons} from './pagination-controls.js';
import {configureSearchInput} from './search-input.js';
import {bindIdentifierCopy} from './product-identifiers.js';
import {tableCopyButton,tableCopyLine} from './table-copy-button.js';
import {preserveTablePosition,scrollTableStart} from './table-page-scroll.js';
import {sameWorkspace,workspaceToken} from './workspace-context.js';

if(typeof document!=='undefined'){
 const style=document.createElement('link');
 style.rel='stylesheet';
 style.href=new URL('competitor-analysis.css',import.meta.url).href;
 document.head.append(style);
}

const pageSize=100;
const positive=n=>Number.isSafeInteger(n)&&n>0;
const amount=n=>positive(n)?money(n):'—';
const comparison=(text,sign)=>sign?`<span class="comparison-${sign>0?'positive':'negative'}">${text}</span>`:text;

export function competitorChannels(state){
 if(state.demo||state.user?.role==='client'&&state.data?.workspaceAccess?.vizyonaClient===true)return [];
 const connected=homeMarketplaceChannels(state);
 return connected.length&&homeMarketplacePrices(state,{showPrices:true})?channels.filter(name=>connected.includes(name)):[];
}

function fresh(value,now,limit=21600000){
 if(typeof value!=='string'||!/^\d{4}-\d\d-\d\dT(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d+)?(?:Z|[+-]\d\d:\d\d)$/.test(value))return false;
 const ms=Date.parse(value),day=value.slice(0,10);
 return ms<=now&&now-ms<=limit&&new Date(day).toISOString().slice(0,10)===day;
}

function priceHistory(row,now){
 const points=row.competitorHistory;
 if(!Array.isArray(points)||!points.length||points.length>30)return [];
 const day=ms=>Math.floor((ms+10800000)/86400000);
 let previous=day(now)-30;
 for(const point of points){
  if(!fresh(point?.at,now,30*86400000)||!positive(point.priceCents)||point.priceCents>100000000000)return [];
  const observed=day(Date.parse(point.at));
  if(observed<=previous)return [];
  previous=observed;
 }
 const recent=points.at(-1);
 return recent.at===row.competitorAt&&recent.priceCents===row.competitorCents?points:[];
}

function quote(row,now){
 if(!fresh(row.competitorAt,now)||typeof row.sku!=='string'||!row.sku.trim()||
    typeof row.listingKey!=='string'||!/^[a-f0-9]{64}$/.test(row.listingKey))return null;
 const price=positive(row.competitorCents)&&row.competitorCents<=100000000000?row.competitorCents:null;
 const rank=positive(row.ownOfferRank)?row.ownOfferRank:null;
 const won=typeof row.buyboxWon==='boolean'?row.buyboxWon:null;
 const solo=row.singleSeller===true&&row.competitorCents==null&&(rank===1||row.ownOfferRank==null)&&won!==false;
 if(!price&&!rank&&won===null&&!solo)return null;
 const change=won!==null&&row.buyboxChange===(won?'won':'lost')&&fresh(row.buyboxChangedAt,now)
  &&Date.parse(row.buyboxChangedAt)<=Date.parse(row.competitorAt)?row.buyboxChange:null;
 const seller=price&&typeof row.competitorSellerName==='string'&&row.competitorSellerName.length<=180
  &&/^[\p{L}\p{M}\p{N} .,&’'()_+-]+$/u.test(row.competitorSellerName)?row.competitorSellerName.trim():'';
 return {price,rank,won,solo,at:row.competitorAt,seller,change,history:price?priceHistory(row,now):[]};
}

const missingPrice=offer=>esc(t(offer?.solo?'Tek satıcı sizsiniz':'Veri alınamadı'));
function competitorPrice(row,offer,clock){
 if(!offer?.price)return html`<small>${missingPrice(offer)}</small>`;
 const name=offer.seller?`<small class="competitor-seller">${esc(offer.seller)}</small>`:'';
 if(!offer.history.length)return amount(offer.price)+name;
 return html`${amount(offer.price)}<template data-observations><div data-price-history>
  <strong>Fiyat geçmişi (${offer.history.length})</strong>
  <small>Son 30 gün · Günün son gözlemi</small>
  <ol>${offer.history.slice().reverse().map(point=>`<li><time datetime="${esc(point.at)}">${clock.format(Date.parse(point.at))}</time> <strong>${money(point.priceCents)}</strong></li>`).join('')}</ol>
 </div></template>${name}`;
}

function priceMovement(row,offer){
 const delta=row.competitorDeltaCents;
 if(!offer?.price||!Number.isSafeInteger(delta)||!positive(offer.price-delta))return '';
 if(!delta)return t('Rakip fiyatı sabit');
 return t('Rakip fiyatı')+' '+money(Math.abs(delta))+' '+t(delta>0?'arttı':'düştü');
}

function productRow({row,offer},clock){
 const sku=typeof row.sku==='string'?row.sku.trim():'';
 const code=sku?tableCopyLine(`<bdi translate="no">${esc(sku)}</bdi>`,tableCopyButton({label:t('Stok kodunu kopyala'),data:{'product-code-copy':sku}})):'—';
 const diff=offer?.price&&positive(row.priceCents)?row.priceCents-offer.price:null;
 const suspicious=diff!==null&&Math.max(row.priceCents,offer.price)>3*Math.min(row.priceCents,offer.price);
 const warning=suspicious?html`<strong class="competitor-event" data-price-warning>Yüksek fiyat farkı · Ürün ve varyant eşleşmesini kontrol edin</strong>`:'';
 const gap=diff===null?'—':(diff>0?'+':diff<0?'−':'')+money(Math.abs(diff));
 const status=offer?.won==null?'—':esc(t(offer.won?'Sizde':'Sizde değil'));
 const alert=offer?.change?`<strong class="competitor-event" data-buybox-change="${offer.change}">${esc(t(offer.won?'Buybox kazanıldı':'Buybox kaybedildi'))}</strong><time datetime="${esc(row.buyboxChangedAt)}">${clock.format(Date.parse(row.buyboxChangedAt))}</time>`:'';
 const prices=[t('Satış fiyatı')+' · '+amount(row.priceCents),t('En düşük rakip')+' · '+
  (offer?.price?amount(offer.price):t(offer?.solo?'Tek satıcı sizsiniz':'Veri alınamadı')),priceMovement(row,offer)].filter(Boolean).join(' / ');
 const preview=previewControl(row,offer),label=esc(row.name||sku||'—');
 const product=/^[a-f0-9]{64}$/.test(row.listingKey)?html`<button type="button" data-open-price="${row.listingKey}" data-sku="${esc(sku)}" data-prices="${esc(prices)}" title="Fiyat önerisi ve geçmişi">${label}</button><template>${preview}</template>`:`<strong>${label}</strong>`;
 return html`<tr>
  <td>${product}</td><td>${code}</td>
  <td>${comparison(amount(row.priceCents),-diff)}</td><td>${competitorPrice(row,offer,clock)}</td><td>${comparison(gap,diff)}${warning}</td>
  <td>${offer?.rank??'—'}</td><td>${comparison(status,offer?.won==null?0:offer.won?1:-1)}${alert}</td>
  <td>${offer?`<time datetime="${esc(offer.at)}">${clock.format(Date.parse(offer.at))}</time>`:'—'}</td>
 </tr>`;
}

function validPage(state,provider,data){
 const belongs=row=>row.companyId===undefined||Number(row.companyId)===Number(state.company);
 if(!competitorChannels(state).includes(provider)||data?.provider!==provider||!belongs(data)||
    data.filter!=='active'||!homeMarketplacePrices(state,data)||data.ready!==true||
    !Number.isSafeInteger(data.total)||data.total<0||data.pageSize!==pageSize||
    !Number.isSafeInteger(data.page)||data.page<0||data.page>Math.max(0,Math.ceil(data.total/pageSize)-1)||
    !Array.isArray(data.items)||data.items.length>pageSize||data.items.length>data.total||
    data.items.some(row=>row?.status!=='active'||!positive(row.quantity)||!belongs(row)))return false;
 return true;
}

// Only compare confirmed observations on consecutive reads of this dialog's page.
export function buyboxChanges(state){
 const token=workspaceToken(state);
 let previous=new Map(),channel,page;
 return (provider,data,reset=false,now=Date.now())=>{
  if(!sameWorkspace(state,token)||!validPage(state,provider,data)||!offerSourceReady(data)){
   previous.clear();
   return '';
  }
  if(reset||channel!==provider||page!==data.page)previous.clear();
  channel=provider;
  page=data.page;
  const next=new Map();
  let wins=0,losses=0;
  for(const row of data.items){
   const offer=quote(row,now);
   if(offer?.won==null)continue;
   const key=row.listingKey;
   if(next.has(key)){previous.clear();return '';}
   const old=previous.get(key),at=Date.parse(offer.at);
   next.set(key,old&&at<=old.at?old:{at,won:offer.won});
   if(!old||!offer.change||offer.won===old.won||Date.parse(row.buyboxChangedAt)<=old.at)continue;
   if(offer.won)wins++;else losses++;
  }
  previous=next;
  return [wins&&wins+' '+t('Buybox kazanıldı'),losses&&losses+' '+t('Buybox kaybedildi')].filter(Boolean).join(' · ');
 };
}

export function competitorTable(state,provider,data,now=Date.now(),filter='all'){
 if(!validPage(state,provider,data))return null;
 if(!offerSourceReady(data))return data.competitorSource==='waiting'
  ?html`<p role="status">Doğrulanmış veri kaynağı bekleniyor. Otomatik fiyat değişikliği kapalı.</p>`:null;
 if(!data.items.length)return html`<p>Satışa açık ve stoklu ürün bulunamadı.</p>`;
 const rows=data.items.map(row=>{
  const offer=quote(row,now);
  if(provider==='Hepsiburada'&&offer?.rank&&offer.won===null)offer.won=offer.rank===1;
  return {row,offer};
 }).filter(({offer})=>
  filter==='all'||filter==='priced'&&offer?.price||filter==='missing'&&!offer?.price||
  filter==='mine'&&offer?.won===true||filter==='other'&&offer?.won===false||offer?.change===filter);
 if(!rows.length)return html`<p>Bu sayfada filtreye uyan ürün yok.</p>`;
 const priority=offer=>(offer?.price?4:0)+(offer?.change?2:offer?1:0);
 rows.sort((a,b)=>priority(b.offer)-priority(a.offer));
 const clock=new Intl.DateTimeFormat(currentLocale(),{timeZone:'Europe/Istanbul',dateStyle:'short',timeStyle:'short'});
 return html`<table><thead><tr>
  <th scope="col">Ürün</th><th scope="col">Stok kodu</th><th scope="col">Satış fiyatı</th><th scope="col">En düşük rakip</th>
  <th scope="col">Fark</th><th scope="col">Sıra</th><th scope="col">Buybox</th><th scope="col">Son kontrol</th>
 </tr></thead><tbody>${rows.map(row=>productRow(row,clock)).join('')}</tbody></table>`;
}

export function openCompetitorAnalysis(state,{provider,query=''}={}){
 const options=competitorChannels(state);
 const initial=provider??options[0];
 if(!options.includes(initial)){toast(t('Pazaryeri bağlantısı veya görüntüleme izni bulunamadı.'));return null;}
 const token=workspaceToken(state),dialog=document.createElement('dialog');
 dialog.className='inventory-dialog competitor-analysis';
 dialog.setAttribute('aria-labelledby','competitor-heading');
 dialog.innerHTML=html`<div class="dialog-head"><h2 id="competitor-heading">Rakip Fiyat Analizi</h2>
   <button type="button" class="btn close">Geri</button></div>
  <div class="dialog-body" data-page-scope>
   <div class="competitor-channels" role="group" aria-label="Pazaryeri">
    ${options.map(name=>`<button type="button" class="btn" data-competitor-channel="${esc(name)}" aria-pressed="${name===initial}">${marketplaceLogo(name,'')}<span>${esc(name)}</span></button>`).join('')}
   </div>
   <form role="search"><input type="search" name="query" aria-label="Ürün veya stok kodu ara" placeholder="Ürün veya stok kodu ara" maxlength="120">
    <button class="btn" type="submit">Ara</button><button class="btn" type="button" data-competitor-reload>Yenile</button>
   </form>
   <div class="competitor-filters" role="group" aria-label="Bu sayfada filtrele">
    <strong>Bu sayfada</strong>
    ${[['all','Tümü'],['won','Buybox kazanıldı'],['lost','Buybox kaybedildi'],['mine','Sizde'],['other','Sizde değil'],['priced','Rakip fiyatı var'],['missing','Rakip fiyatı yok']].map(([key,label])=>`<button class="btn" type="button" data-competitor-filter="${key}" aria-pressed="${key==='all'}">${esc(t(label))}</button>`).join('')}
   </div>
   <div class="competitor-info"><strong role="status"></strong>
    ${state.user?.role==='admin'&&!state.user.websiteOnly&&!state.data?.publicDemo?html`<button type="button" class="btn" data-smart-prices>Akıllı Fiyat Yönetimi</button>`:''}
    <span>Kargo hariç · Fark = satış fiyatı − en düşük rakip. Fiyatlarınız değişmez.</span>
    <span>Son 6 saatte rakip fiyatı doğrulananlar sayfada önce gösterilir. Saatler Türkiye saatidir.</span>
   </div>
   <div class="competitor-scroll" data-page-frame tabindex="0" role="region" aria-label="Rakip fiyatları"></div>
   <nav data-page-height="content" aria-label="Ürün sayfaları"></nav>
  </div>`;
 document.body.append(dialog);
 const form=dialog.querySelector('form'),input=form.elements.query,nav=dialog.querySelector('nav');
 const frame=dialog.querySelector('[data-page-frame]'),caption=dialog.querySelector('[role=status]');
 input.value=query;
 const model={provider:initial,query,page:0};
 const allowed=()=>sameWorkspace(state,token)&&competitorChannels(state).includes(model.provider);
 const visible=()=>dialog.open&&dialog.getRootNode()===document&&!document.hidden;
 const current=()=>visible()&&allowed();
 const reads=latestPageRead(model,current);
 const changes=buyboxChanges(state);
 let markup='',buttons='',lastPage,filter='all';
 function render(view,summary='',controls=''){
  if(view!==markup){
   const restore=preserveTablePosition(frame);
   frame.innerHTML=markup=view;
   syncTabs();
   restore();
  }
  if(summary!==caption.textContent)caption.textContent=summary;
  if(controls!==buttons)nav.innerHTML=buttons=controls;
 }
 function paint(data){
  const view=competitorTable(state,model.provider,data,Date.now(),filter);
  if(!view)throw new Error(t('Pazaryeri verileri doğrulanamadı.'));
  model.page=data.page;
  const priced=data.items.filter(row=>quote(row,Date.now())?.price).length;
  const summary=[model.provider,data.total.toLocaleString(currentLocale())+' '+t('ilan'),offerSourceReady(data)&&t('Bu sayfada')+' '+priced+'/'+data.items.length+' '+t('Rakip fiyatı var'),!data.complete&&t('Kısmi katalog')].filter(Boolean).join(' · ');
  const count=offerSourceReady(data)?Math.ceil(data.total/pageSize):0;
  render(view,summary,count>1?paginationButtons({page:data.page,count,attribute:'data-competitor-page'}):'');
 }
 async function load(change,move=false){
  if(change)Object.assign(model,change);
  if(!allowed()){if(dialog.open)dialog.close();return;}
  if(!visible())return;
  const read=reads.begin();
  frame.setAttribute('aria-busy','true');
  try{
   if(change){
    lastPage=null;
    render(loadingState('Ürünler yükleniyor…'));
   }else if(lastPage)paint(lastPage);
   const {provider,page,query}=model;
   const params=new URLSearchParams({company:token.company,provider,query,filter:'active',page,pageSize});
   const data=await api('/inventory/marketplace-products?'+params,'GET',undefined,{signal:read.signal});
   if(!read.active())return;
   paint(data);
   const notice=changes(provider,data,!lastPage);
   lastPage=data;
   dialog.dispatchEvent(new Event('omnigo-competitor-updated'));
   if(notice&&read.active())toast(notice);
   if(move)scrollTableStart(dialog,'[data-page-frame]');
  }catch{
   if(!read.active())return;
   lastPage=null;
   render(contentError(t('Güncel katalog doğrulanamadı. Yeniden deneyin.')));
  }finally{
   if(read.finish())frame.removeAttribute('aria-busy');
   if(dialog.open&&!allowed())dialog.close();
  }
 }
 function refresh(){
  if(!allowed()||!visible()){reads.cancel();if(dialog.open&&!allowed())dialog.close();return;}
  if(!model.loading)void load();
 }
 configureSearchInput(input);
 const smart=dialog.querySelector('[data-smart-prices]');
 if(smart)smart.onclick=async()=>{
  if(!current()||state.user?.role!=='admin')return;
  smart.disabled=true;
  try{
   const {openSmartPrices}=await import('./smart-price.js');
   if(!current())return;
   const provider=model.provider;
   const rows=()=>lastPage&&validPage(state,provider,lastPage)&&offerSourceReady(lastPage)?lastPage.items:[];
   openSmartPrices(state,dialog,provider,rows,()=>allowed()&&model.provider===provider);
  }catch{if(current())toast(t('Simülasyon ekranı açılamadı. Yeniden deneyin.'));}
  finally{smart.disabled=false;}
 };
 const syncTabs=bindOfferTabs(dialog,frame,current,()=>model.provider);
 bindIdentifierCopy(dialog,current);
 dialog.querySelector('.close').onclick=()=>dialog.close();
 const filters=dialog.querySelectorAll('[data-competitor-filter]');
 for(const button of filters)button.onclick=()=>{
  if(!current())return;
  filter=button.dataset.competitorFilter;
  for(const item of filters)item.setAttribute('aria-pressed',String(item===button));
  if(lastPage)paint(lastPage);
 };
 const selectors=dialog.querySelectorAll('[data-competitor-channel]');
 for(const button of selectors)button.onclick=()=>{
  for(const item of selectors)item.setAttribute('aria-pressed',String(item===button));
  void load({provider:button.dataset.competitorChannel,page:0});
 };
 form.onsubmit=event=>{event.preventDefault();void load({query:input.value.trim(),page:0});};
 form.querySelector('[data-competitor-reload]').onclick=()=>void load();
 nav.onclick=event=>{
  const button=event.target.closest('[data-competitor-page]');
  if(button)void load({page:Number(button.dataset.competitorPage)},true);
 };
 showDesktopDialog(dialog);
 const observer=new MutationObserver(refresh);
 observer.observe(dialog,{attributes:true,attributeFilter:['data-workspace-page']});
 const timer=setInterval(refresh,60000);
 const stopWatching=watchStockTable(dialog,token.company,{
  pending:()=>dialog.open&&allowed(),ready:()=>visible()&&!model.loading,refresh
 });
 document.addEventListener('visibilitychange',refresh);
 dialog.addEventListener('close',()=>{
  stopWatching();reads.cancel();observer.disconnect();clearInterval(timer);
  document.removeEventListener('visibilitychange',refresh);dialog.remove();
 },{once:true});
 void load({});
 return dialog;
}

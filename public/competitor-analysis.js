import {homeMarketplaceChannels,homeMarketplacePrices,offerChannels as channels} from './home-marketplace-products.js';
import {api} from './api.js';
import {esc,money,toast} from './ui.js';
import {currentLocale,html,t} from './i18n.js';
import {contentError,loadingState} from './content-state.js';
import {showDesktopDialog} from './desktop-dialog.js';
import {latestPageRead} from './latest-page-read.js';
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

export function competitorChannels(state){
 if(state.demo||state.user?.role==='client'&&state.data?.workspaceAccess?.vizyonaClient===true)return [];
 const connected=homeMarketplaceChannels(state);
 return connected.length&&homeMarketplacePrices(state,{showPrices:true})?channels.filter(name=>connected.includes(name)):[];
}

function fresh(value,now){
 if(typeof value!=='string'||!/^\d{4}-\d\d-\d\dT(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d+)?(?:Z|[+-]\d\d:\d\d)$/.test(value))return false;
 const ms=Date.parse(value),day=value.slice(0,10);
 return ms<=now&&now-ms<=21600000&&new Date(day).toISOString().slice(0,10)===day;
}

function quote(row,now){
 if(!fresh(row.competitorAt,now)||typeof row.sku!=='string'||!row.sku.trim()||
    typeof row.listingKey!=='string'||!/^[a-f0-9]{64}$/.test(row.listingKey))return null;
 const price=positive(row.competitorCents)?row.competitorCents:null;
 const rank=positive(row.ownOfferRank)?row.ownOfferRank:null;
 const won=typeof row.buyboxWon==='boolean'?row.buyboxWon:null;
 return price||rank||won!==null?{price,rank,won,at:row.competitorAt}:null;
}

function productRow({row,offer},clock){
 const sku=typeof row.sku==='string'?row.sku.trim():'';
 const code=sku?tableCopyLine(`<bdi translate="no">${esc(sku)}</bdi>`,tableCopyButton({label:t('Stok kodunu kopyala'),data:{'product-code-copy':sku}})):'—';
 const diff=offer?.price&&positive(row.priceCents)?row.priceCents-offer.price:null;
 const gap=diff===null?'—':(diff>0?'+':diff<0?'−':'')+money(Math.abs(diff));
 const status=offer?.won==null?'—':esc(t(offer.won?'Sizde':'Sizde değil'));
 return html`<tr>
  <td><strong>${esc(row.name||sku||'—')}</strong></td><td>${code}</td>
  <td>${amount(row.priceCents)}</td><td>${amount(offer?.price)}</td><td>${gap}</td>
  <td>${offer?.rank??'—'}</td><td>${status}</td>
  <td>${offer?`<time datetime="${esc(offer.at)}">${clock.format(Date.parse(offer.at))}</time>`:'—'}</td>
 </tr>`;
}

export function competitorTable(state,provider,data,now=Date.now()){
 const belongs=row=>row.companyId===undefined||Number(row.companyId)===Number(state.company);
 if(!competitorChannels(state).includes(provider)||data?.provider!==provider||!belongs(data)||
    data.filter!=='active'||!homeMarketplacePrices(state,data)||data.ready!==true||
    !Number.isSafeInteger(data.total)||data.total<0||data.pageSize!==pageSize||
    !Number.isSafeInteger(data.page)||data.page<0||data.page>Math.max(0,Math.ceil(data.total/pageSize)-1)||
    !Array.isArray(data.items)||data.items.length>pageSize||data.items.length>data.total||
    data.items.some(row=>row?.status!=='active'||!positive(row.quantity)||!belongs(row)))return null;
 if(!data.items.length)return html`<p>Satışa açık ve stoklu ürün bulunamadı.</p>`;
 const rows=data.items.map(row=>({row,offer:quote(row,now)}));
 rows.sort((a,b)=>Number(Boolean(b.offer))-Number(Boolean(a.offer)));
 const clock=new Intl.DateTimeFormat(currentLocale(),{timeZone:'Europe/Istanbul',dateStyle:'short',timeStyle:'short'});
 return html`<table><thead><tr>
  <th scope="col">Ürün</th><th scope="col">Stok kodu</th><th scope="col">Satış fiyatı</th><th scope="col">En düşük rakip</th>
  <th scope="col">Fark</th><th scope="col">Sıra</th><th scope="col">Buybox</th><th scope="col">Son kontrol</th>
 </tr></thead><tbody>${rows.map(row=>productRow(row,clock)).join('')}</tbody></table>`;
}

export function openCompetitorAnalysis(state){
 const options=competitorChannels(state);
 if(!options.length){toast(t('Pazaryeri bağlantısı veya görüntüleme izni bulunamadı.'));return null;}
 const token=workspaceToken(state),dialog=document.createElement('dialog');
 dialog.className='inventory-dialog competitor-analysis';
 dialog.setAttribute('aria-labelledby','competitor-heading');
 dialog.innerHTML=html`<div class="dialog-head"><h2 id="competitor-heading">Rakip Fiyat Analizi</h2>
   <button type="button" class="btn close">Geri</button></div>
  <div class="dialog-body" data-page-scope>
   <div class="competitor-channels" role="group" aria-label="Pazaryeri">
    ${options.map((name,index)=>`<button type="button" class="btn" data-competitor-channel="${esc(name)}" aria-pressed="${index===0}">${marketplaceLogo(name,'')}<span>${esc(name)}</span></button>`).join('')}
   </div>
   <form role="search"><input type="search" name="query" aria-label="Ürün veya stok kodu ara" placeholder="Ürün veya stok kodu ara" maxlength="120">
    <button class="btn" type="submit">Ara</button><button class="btn" type="button" data-competitor-reload>Yenile</button>
   </form>
   <div class="competitor-info"><strong role="status"></strong>
    <span>Kargo hariç · Fark = satış fiyatı − en düşük rakip. Fiyatlarınız değişmez.</span>
    <span>Her sayfada son 6 saatte verisi olanlar önce gösterilir. — Veri yok. Saatler Türkiye saatidir.</span>
   </div>
   <div class="competitor-scroll" data-page-frame tabindex="0" role="region" aria-label="Rakip fiyatları"></div>
   <nav data-page-height="content" aria-label="Ürün sayfaları"></nav>
  </div>`;
 document.body.append(dialog);
 const form=dialog.querySelector('form'),input=form.elements.query,nav=dialog.querySelector('nav');
 const frame=dialog.querySelector('[data-page-frame]'),caption=dialog.querySelector('[role=status]');
 const model={provider:options[0],query:'',page:0};
 const allowed=()=>sameWorkspace(state,token)&&competitorChannels(state).includes(model.provider);
 const visible=()=>dialog.open&&dialog.getRootNode()===document&&!document.hidden;
 const current=()=>visible()&&allowed();
 const reads=latestPageRead(model,current);
 let markup='',buttons='',lastPage;
 function render(view,summary='',controls=''){
  if(view!==markup){
   const restore=preserveTablePosition(frame);
   frame.innerHTML=markup=view;
   restore();
  }
  if(summary!==caption.textContent)caption.textContent=summary;
  if(controls!==buttons)nav.innerHTML=buttons=controls;
 }
 function paint(data){
  const view=competitorTable(state,model.provider,data);
  if(!view)throw new Error(t('Pazaryeri verileri doğrulanamadı.'));
  model.page=data.page;
  const summary=[model.provider,data.total.toLocaleString(currentLocale())+' '+t('ilan'),!data.complete&&t('Kısmi katalog')].filter(Boolean).join(' · ');
  const count=Math.ceil(data.total/pageSize);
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
   lastPage=data;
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
 bindIdentifierCopy(dialog,current);
 dialog.querySelector('.close').onclick=()=>dialog.close();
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
 document.addEventListener('visibilitychange',refresh);
 dialog.addEventListener('close',()=>{
  reads.cancel();observer.disconnect();clearInterval(timer);
  document.removeEventListener('visibilitychange',refresh);dialog.remove();
 },{once:true});
 void load({});
 return dialog;
}

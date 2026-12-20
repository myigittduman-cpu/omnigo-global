import {esc,icon,toast} from './ui.js';
import {marketplaceLogo} from './marketplace-branding.js';
import {tableCopyButton,tableCopyLine,copyTableText} from './table-copy-button.js';
import {openManagementScreen} from './management-screen.js';
import {api} from './api.js';
import {latestPageRead} from './latest-page-read.js';
import {watchStockChanges} from './workspace-page-cache.js';
import {contentError} from './content-state.js';

/** Coalesce changes and recheck the draft guard after the read as well as before it. */
export function watchProductReads({company,current,ready=()=>true,read,apply,fail}){
 const requests=latestPageRead({},current);
 let timer,pending=false,stopped=false;
 function defer(){
  pending=true;
  clearTimeout(timer);
  if(!document.hidden)timer=setTimeout(refresh,750);
 }
 async function refresh(){
  clearTimeout(timer);
  if(stopped||!current())return;
  requests.cancel();
  if(document.hidden||!ready()){defer();return;}
  pending=false;
  const request=requests.begin();
  try{
   const result=await read(request.signal);
   if(!request.active())return;
   if(!ready()){defer();return;}
   apply(result);
  }catch(error){if(request.active())fail(error);}
  finally{request.finish();}
 }
 const resume=()=>{if(pending&&!document.hidden)void refresh();};
 const stop=watchStockChanges(company,refresh);
 document.addEventListener('visibilitychange',resume);
 return {refresh,dispose(){
  stopped=true;clearTimeout(timer);requests.cancel();stop();
  document.removeEventListener('visibilitychange',resume);
 }};
}

export function productIdentity(item){
 return `<header class="product-workspace-identity"><div class="product-workspace-image">${item.imageUrl?`<img src="${esc(item.imageUrl)}" alt="${esc(item.title)}">`:icon('inventory')}</div><div><h3>${esc(item.title||'Ürün')}</h3><p>Stok kodu: <strong>${esc(item.sku||'—')}</strong></p></div></header>`;
}

const identifier=value=>typeof value==='string'&&value.trim()?value:'';
function codeLine(provider,field,value,prefix=''){
 const raw=identifier(value);
 if(!raw)return '—';
 const content=`${prefix}<bdi dir="ltr" translate="no">${esc(raw)}</bdi>`;
 return tableCopyLine(content,tableCopyButton({label:provider+' · '+field+' kopyala',data:{'product-code-copy':raw}}));
}
function barcodes(row){
 const codes=new Map();
 for(const [key,label] of [['barcode','Barkod'],['ean','EAN'],['gtin','GTIN']]){
  const raw=identifier(row[key]);
  if(raw&&!codes.has(raw))codes.set(raw,label);
 }
 return [...codes].map(([raw,label])=>codeLine(row.provider,label,raw,label==='Barkod'?'':`<span class="muted">${label} </span>`)).join('')||'—';
}
export function productIdentifiers(item){
 const rows=Array.isArray(item.marketplaceIdentifiers)?item.marketplaceIdentifiers.filter(row=>identifier(row?.provider)):[];
 if(!rows.length)return '';
 const catalog=rows.some(row=>identifier(row.catalogId));
 return `<section class="product-identifiers">
  <h4>Pazaryeri barkodları ve stok kodları</h4>
  <div class="product-workspace-table" tabindex="0" role="region" aria-label="Pazaryerlerindeki orijinal barkod ve stok kodları">
   <table class="corporate-table"><thead><tr><th scope="col">Pazaryeri</th><th scope="col">Stok kodu (SKU)</th><th scope="col">Barkod</th>${catalog?'<th scope="col">Katalog kodu</th>':''}</tr></thead>
   <tbody>${rows.map(row=>`<tr><th scope="row"><span class="product-code-provider">${marketplaceLogo(row.provider,'')}${esc(row.provider)}</span></th><td>${codeLine(row.provider,'SKU',row.sku)}</td><td>${barcodes(row)}</td>${catalog?`<td>${codeLine(row.provider,'Katalog kodu',row.catalogId)}</td>`:''}</tr>`).join('')}</tbody>
  </table>
  </div></section>`;
}

export function bindIdentifierCopy(dialog,current){
 const body=dialog.querySelector('.dialog-body');
 body.addEventListener('click',async event=>{
  const button=event.target.closest('[data-product-code-copy]');
  if(!button||!current()||!dialog.open)return;
  try{
   await copyTableText(button.dataset.productCodeCopy);
   if(current()&&dialog.open&&body.isConnected)toast('Kod kopyalandı.');
  }catch{
   if(current()&&dialog.open&&body.isConnected)toast('Kod kopyalanamadı. Pano iznini kontrol edin.');
  }
 });
}

export function openProductIdentifiers(item,{company,source='inventory',current,onClose=()=>{}}){
 const identifiers=productIdentifiers(item);
 if(!current()||!identifiers)return null;
 const dialog=openManagementScreen({},'Ürün kartı',productIdentity(item)+identifiers,{className:'inventory-dialog product-workspace-dialog product-identifiers-only'});
 const body=dialog.querySelector('.dialog-body');
 const alive=()=>current()&&dialog.open&&dialog.contains(body);
 bindIdentifierCopy(dialog,alive);
 let markup=productIdentity(item)+identifiers;
 function paint(html){
  if(markup===html)return;
  const table=body.querySelector('.product-workspace-table');
  const left=table?.scrollLeft||0,top=body.scrollTop;
  body.innerHTML=markup=html;
  const next=body.querySelector('.product-workspace-table');
  if(next)next.scrollLeft=left;
  body.scrollTop=top;
 }
 // The full product endpoint is admin-only. Re-read the same permitted list and verify the exact card key.
 const watcher=watchProductReads({company,current:alive,
  read:signal=>{
   const params=new URLSearchParams({company,query:item.sku||item.barcode||'',page:0});
   const path=source==='fileCenter'?'/file-center/products?'+params+'&availability=all':'/inventory?'+params+'&filter=all&pageSize=50';
   return api(path,'GET',undefined,{signal});
  },
  apply:data=>{
   const next=data.items.find(row=>row.key===item.key);
   const codes=next&&productIdentifiers(next);
   paint(codes?productIdentity({...next,title:next.title||next.name})+codes:contentError('Güncel ürün kodları doğrulanamadı. Ürünü listeden yeniden seçin.'));
  },
  fail:error=>{if([401,403,404].includes(error.status))paint(contentError(error.message));}
 });
 dialog.addEventListener('close',()=>{watcher.dispose();onClose();},{once:true});
 return dialog;
}

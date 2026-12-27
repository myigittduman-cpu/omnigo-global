import {api} from './api.js';
import {html,t,currentLocale} from './i18n.js';
import {esc,toast} from './ui.js';
import {customerCan} from './customer-access.js';
import {contentError,loadingState} from './content-state.js';
import {fileCenterRecorder} from './file-center-archive.js';
import {workspaceToken} from './workspace-context.js';
import {latestPageRead} from './latest-page-read.js';
import {watchStockTable} from './workspace-page-cache.js';
import {preserveTablePosition} from './table-page-scroll.js';
import {downloadStatus,prepareReportSave,saveReportFile} from './report-download.js';

const columns=['Ürün','SKU','Barkod','Stok','Fiyat','Durum'];
const statusLabel=value=>t(({ACTIVE:'Aktif',DRAFT:'Taslak',ARCHIVED:'Arşivde',UNLISTED:'Listelenmiyor'})[value]||'—');

export function shopifyProducts(){
 return html`<section class="report-panel">
  <form role="search" class="shopify-search">
   <label>Shopify ürünleri<input type="search" name="query" maxlength="120" placeholder="Ürün adı, SKU veya barkod"></label>
   <button class="btn" type="submit">Ara</button>
  </form>
  <div data-shopify-products aria-live="polite">${loadingState('Ürünler yükleniyor…')}</div>
 </section>`;
}

export function productsTable(data,page,canExport){
 const currency=new Intl.NumberFormat(currentLocale(),{style:'currency',currency:data.currency});
 const price=value=>value==null||value===''?'—':currency.format(Number(value));
 const rows=data.items.map(item=>html`<tr><th scope="row">${esc(item.name)}</th>
  <td>${esc(item.sku||'—')}</td><td>${esc(item.barcode||'—')}</td><td>${esc(item.quantity??'—')}</td>
  <td>${esc(price(item.price))}</td><td>${esc(statusLabel(item.status))}</td></tr>`).join('');
 return html`${rows?html`<div class="table-wrap"><table><thead><tr>${columns.map(name=>html`<th scope="col">${esc(t(name))}</th>`).join('')}</tr></thead>
  <tbody>${rows}</tbody></table></div>`:html`<p class="report-empty">Ürün bulunamadı.</p>`}
  <div class="shopify-pager">
   ${canExport&&rows?html`<button class="btn" type="button" data-shopify-download>Bu sayfayı indir</button>`:''}
   <button class="btn" type="button" data-step="-1" ${page===1?'disabled':''}>Önceki</button>
   <span>Sayfa ${page}</span>
   <button class="btn" type="button" data-step="1" ${data.next?'':'disabled'}>Sonraki</button>
  </div>`;
}

export function bindShopifyProducts(host,state,current){
 const company=state.company,model={loading:false},reads=latestPageRead(model,current);
 const target=host.querySelector('[data-shopify-products]'),form=host.querySelector('form');
 const archive=fileCenterRecorder(state,workspaceToken(state),'stock');
 const canExport=()=>customerCan(state,'fileCenter','export');
 let history=[null],query='',data=null,exporting=false,background=false,lastMarkup='';
 const ready=()=>!model.loading&&!exporting&&!host.ownerDocument.hidden;
 async function read(term=query,cursors=history,quiet=false){
  if(!current())return;
  const args=new URLSearchParams({company,query:term});
  if(cursors.at(-1))args.set('cursor',cursors.at(-1));
  const request=reads.begin();
  background=quiet;
  target.setAttribute('aria-busy','true');
  try{
   const result=await api('/file-center/shopify?'+args,'GET',undefined,{signal:request.signal});
   if(!request.active())return;
   const markup=productsTable(result,cursors.length,canExport());
   if(quiet&&markup===lastMarkup){data=result;return;}
   const restore=quiet&&preserveTablePosition(target);
   const wrap=quiet&&target.querySelector('.table-wrap');
   const left=wrap?.scrollLeft,top=wrap?.scrollTop;
   const focused=quiet&&target.querySelector('button:focus');
   const selector=focused&&(focused.dataset.step?'[data-step="'+focused.dataset.step+'"]':'[data-shopify-download]');
   data=result;query=term;history=cursors;lastMarkup=markup;
   target.innerHTML=markup;
   if(quiet){
    const next=target.querySelector('.table-wrap');
    if(wrap&&next){next.scrollLeft=left;next.scrollTop=top;}
    if(selector)target.querySelector(selector)?.focus({preventScroll:true});
    restore();
   }
  }catch(error){
   if(request.active()&&(!quiet||!data)){lastMarkup='';target.innerHTML=contentError(error.message);}
  }finally{if(request.finish())target.removeAttribute('aria-busy');}
 }
 form.addEventListener('submit',event=>{event.preventDefault();void read(form.elements.query.value.trim(),[null]);});
 host.addEventListener('click',async event=>{
  const button=event.target.closest('button');
  if(!button||(model.loading&&!background)||!data||!current())return;
  if(button.dataset.step==='-1'&&history.length>1)return read(query,history.slice(0,-1));
  if(button.dataset.step==='1'&&data.next)return read(query,[...history,data.next]);
  if(!button.hasAttribute('data-shopify-download')||!canExport()||exporting)return;
  if(model.loading){reads.cancel();target.removeAttribute('aria-busy');}
  exporting=true;
  const page=data,active=()=>current()&&canExport()&&page===data&&button.isConnected;
  const filename='Shopify-'+company+'-'+history.length+'.xlsx';
  button.disabled=true;
  try{
   const destination=await prepareReportSave(filename);
   if(destination==='cancelled'||!active())return;
   const {productWorkbook}=await import('./shopify-workbook.js');
   if(!active())return;
   const rows=page.items.map(item=>[item.name,item.sku,item.barcode,item.quantity,item.price==null?null:Number(item.price),statusLabel(item.status)]);
   const blob=await productWorkbook(state.data.company.name,columns.map(label=>t(label)),rows,page.currency,history.length);
   if(!active())return;
   const result=await saveReportFile(blob,filename,active,globalThis,destination,{browserDownload:true});
   if(active()){
    if(!['cancelled','stale'].includes(result))archive?.({blob,filename});
    toast(downloadStatus(result));
   }
  }catch(error){if(active())toast(error.message);}
  finally{exporting=false;if(active())button.disabled=false;}
 });
 host.pageRefresh=()=>read(form.elements.query.value.trim(),form.elements.query.value.trim()===query?history:[null]);
 host.shopifyRefresh=()=>{if(ready())return read(query,history,true);};
 watchStockTable(host,company,{pending:current,ready,refresh:host.shopifyRefresh,dispose:reads.cancel});
 void read();
}

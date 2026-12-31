import {html,t,currentLocale} from './i18n.js';
import {esc,icon,money,platform} from './ui.js';
import {tableSizeControl} from './table-size.js';
import {paginationButtons} from './pagination-controls.js';
import {selectionHeader,selectionCell} from './file-center-selection.js';
import {documentOutputActions} from './document-output-actions.js';
import {tableCopyButton,tableCopyLine} from './table-copy-button.js';

const statuses={
 code_matched:'Ürün kodu eşleşti',
 active:'Satışa açık',closed:'Satışa kapalı',not_found:'Pazaryerinde tanımlı değil',
 unmatched:'Ürün eşleşmesi bekliyor',unknown:'Satış durumu doğrulanamadı',
 awaiting:'Katalog aktarımı bekleniyor',out_of_stock:'Stok yok',depleted:'Stok tükendi',unknown_stock:'Stok doğrulanamadı',
};
const categories={shopify:'Shopify',orders:'Sipariş listesi',stock:'Stok çıktısı',finance:'Finans raporu'};
export const statusLabel=value=>t(statuses[value]||statuses.unknown);
export const priceLabel=value=>t(value==='catalogue'?'Güncel katalog fiyatı':'Son satış fiyatı');
const time=value=>{
 const date=new Date(value);
 return value&&!Number.isNaN(date.valueOf())?new Intl.DateTimeFormat(currentLocale(),{
  day:'numeric',month:'short',year:'numeric',hour:'2-digit',minute:'2-digit',timeZone:'Europe/Istanbul',
 }).format(date):'—';
};

function pagination({page,pageSize,total}){
 const count=Math.max(1,Math.ceil(total/pageSize));
 return html`<div class="file-center-pages"><span>${total} kayıt</span>${tableSizeControl(pageSize,10)}<div>
  <button class="btn" type="button" data-file-center-page="${page-1}" ${page===0?'disabled':''}>Önceki</button>
  ${paginationButtons({page,count,attribute:'data-file-center-page'})}
  <button class="btn" type="button" data-file-center-page="${page+1}" ${page>=count-1?'disabled':''}>Sonraki</button>
 </div></div>`;
}

const statusMarks={
 matched:'<path d="M6 10 10 6m-2.5-2 1-1a3 3 0 1 1 4.25 4.25l-1 1m-3.25 3.5-1 1A3 3 0 0 1 3.25 8.5l1-1"/>',
 present:'<path d="M3.5 8 6.5 11 12.5 5"/>',
 missing:'<path d="m4 4 8 8m0-8-8 8"/>',
 closed:'<path d="M8 3.25v6"/><circle cx="8" cy="12.75" r=".8" fill="currentColor" stroke="none"/>',
 unverified:'<path d="M4.5 8h7"/>',
};
const statusMark=(kind,label)=>`<span class="file-market-icon" data-market-icon="${kind}" aria-hidden="true" title="${esc(label)}"><svg viewBox="0 0 16 16" focusable="false">${statusMarks[kind]}</svg></span>`;

function marketCell(value){
 const status=value?.status;
 const listed=value?.listed===true;
 const unavailable=listed&&['closed','depleted','out_of_stock'].includes(status);
 const marker=status==='code_matched'?'matched':listed&&status==='active'?'present':!listed&&status==='not_found'?'missing':'unverified';
 const label=listed||['code_matched','not_found','unmatched','awaiting'].includes(status)?statusLabel(status):t('Katalog kaydı doğrulanmadı');
 const marks=unavailable?statusMark('present',t('Katalogda var'))+statusMark('closed',label):statusMark(marker,label);
 return html`<td class="file-market-cell"><span class="file-market-state" data-listed="${listed}" role="img" aria-label="${esc(label)}" title="${esc(label)}">${marks}</span></td>`;
}

function marketLegend(warehouse){
 const entry=(marks,text)=>html`<span>${marks.map(mark=>statusMark(mark,t(text))).join('')}${esc(t(text))}</span>`;
 if(warehouse)return html`<div class="file-market-legend">
  ${entry(['matched'],'Ürün kodu eşleşti')}${entry(['unverified'],'Ürün eşleşmesi bekliyor')}
  <span>Eşleşme, ilanın satışa açık olduğunu göstermez.</span>
 </div>`;
 return html`<div class="file-market-legend">
  ${entry(['present'],'Stoklu ve satışa açık')}
  ${entry(['present','closed'],'Satışa kapalı veya stok yok')}
  ${entry(['missing'],'İlan yok')}
  ${entry(['unverified'],'Kontrol bekliyor')}
 </div>`;
}

function productCode(item){
 const order=String(item.latestOrderNumber??'').trim();
 const copy=tableCopyButton({
  label:t(order?'Son sipariş numarasını kopyala':'Bu ürün için aktarılmış sipariş bulunamadı'),
  data:{'file-center-copy-order':order},disabled:!order,
 });
 return tableCopyLine(html`<small>${esc(item.sku||item.barcode||'—')}</small>`,copy);
}

function productTitle(item,allowIdentifiers){
 const name=html`<strong>${esc(item.name)}</strong>`;
 if(!allowIdentifiers||!Array.isArray(item.marketplaceIdentifiers)||!item.marketplaceIdentifiers.length)return name;
 return html`<button type="button" data-file-center-codes="${esc(item.key)}" aria-haspopup="dialog" title="Pazaryeri barkod ve stok kodlarını göster">${name}</button>`;
}

export function fileCenterProducts(data,{allowIdentifiers=false}={}){
 const providers=data.providers||[];
 const showPurchasePrice=data.showPurchasePrice===true;
 const warehouse=data.parasut===true;
 const waiting=warehouse?[]:providers.filter(provider=>!provider.ready);
 const notes=waiting.length?html`<p class="file-center-coverage">Katalog kontrolü bekleniyor · ${esc(waiting.map(x=>x.name).join(', '))}</p>`:'';
 const fallback=t(warehouse&&data.aged?'Paraşüt Ana Depo verisi güncel değil.':'Seçili filtrelere uygun ürün bulunamadı.');
 return html`${notes}${providers.length&&data.items.length?marketLegend(warehouse):''}<div class="corporate-table-viewport file-center-table" tabindex="0" aria-label="Pazaryeri ürünleri">
  <table class="corporate-table" data-copyable-table><thead><tr>${selectionHeader()}<th scope="col" class="file-center-product-column">Ürün</th>
   ${showPurchasePrice?html`<th scope="col" class="file-center-purchase-price">${t(warehouse?'Alış fiyatı (Paraşüt)':'Alış fiyatı (KDV dahil)')}</th>`:''}
   ${providers.map(provider=>html`<th scope="col" class="file-market-cell"><span class="file-market-title">${platform(provider.name)}</span></th>`).join('')}
  </tr></thead><tbody>${data.items.map(item=>html`<tr data-file-center-product="${esc(item.key)}">${selectionCell(item.key,item.sku||item.name)}<td>
   <div class="file-product">
    ${item.imageUrl?html`<img src="${esc(item.imageUrl)}" alt="" loading="lazy" decoding="async" fetchpriority="low" width="52" height="52">`:
     html`<span class="file-product-empty-photo" title="Görsel bekleniyor">${icon('inventory')}</span>`}
    <div class="file-product-details">${productTitle(item,allowIdentifiers)}${productCode(item)}
     ${warehouse?html`<small>Ana Depo · Fiziksel stok · ${esc(item.warehouseQuantity??'—')}</small>`:''}
    </div>
   </div>
  </td>${showPurchasePrice?html`<td class="file-center-purchase-price">${item.purchasePriceCents==null?'—':esc(money(item.purchasePriceCents))}</td>`:''}
  ${providers.map(provider=>marketCell(item.markets?.[provider.name])).join('')}</tr>`).join('')||
   html`<tr><td colspan="${providers.length+2+Number(showPurchasePrice)}">${esc(fallback)}</td></tr>`}
  </tbody></table>
 </div>${pagination(data)}`;
}

function archiveActions(file){
 const download={attr:'data-file-center-download',value:file.id};
 if(file.type==='xlsx')return documentOutputActions({excel:download});
 if(file.type!=='pdf')return '';
 const output={pdf:download};
 if(Object.hasOwn(categories,file.category)){
  output.print={attr:'data-archive-print',value:file.id};
  output.share={attr:'data-archive-share',value:file.id};
 }
 return documentOutputActions(output);
}

export function fileCenterArchive(data,{canExport=true}={}){
 return html`<div class="corporate-table-viewport file-center-table" tabindex="0" aria-label="Hazırlanan dosyalar">
  <table class="corporate-table" data-copyable-table>
   <thead><tr>${selectionHeader()}<th scope="col">Dosya</th><th scope="col">Tür</th><th scope="col">Hazırlanma tarihi</th><th scope="col">İşlemler</th></tr></thead>
   <tbody>${data.items.map(file=>html`<tr>${selectionCell(file.id,file.name)}<td class="file-center-filename"><strong>${esc(file.name)}</strong></td>
     <td>${t(categories[file.category])}</td><td>${esc(time(file.createdAt))}</td>
     <td>${canExport?archiveActions(file):''}</td></tr>`).join('')||
    html`<tr><td colspan="5">Bu mağaza için hazırladığınız dosyalar burada görünecek.</td></tr>`}
   </tbody>
  </table>
 </div>${pagination(data)}`;
}

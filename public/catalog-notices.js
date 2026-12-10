import {esc} from './ui.js';
import {currentLocale} from './i18n.js';
const catalogFieldNames={title:'Ürün adı',sku:'Satıcı stok kodu',barcode:'Barkod',quantity:'Stok adedi',offerPriceCents:'Satış fiyatı',saleActive:'Satışa açık',saleState:'Satış durumu',brand:'Marka',model:'Model',imageCandidates:'Görseller',imageBrand:'Görsel markası',invoiceCatalogId:'Fatura katalog kodu',invoiceModel:'Fatura modeli',sourceCatalogId:'Pazaryeri katalog kodu',stockBarcode:'Stok barkodu',stockHasVariants:'Varyantlı stok',stockWriteEligible:'Stok gönderimine uygun'};
function catalogValue(field,value){
 if(value===null||value===undefined||value==='')return '—';
 if(field==='offerPriceCents')return (Number(value)/100).toLocaleString(currentLocale(),{style:'currency',currency:'TRY'});
 if(typeof value==='boolean')return value?'Evet':'Hayır';
 return Array.isArray(value)?value.join(', '):String(value);
}
export function catalogNoticeList(feed){
 if(!feed||(!feed.open.length&&!feed.recent.length))return '';
 const row=item=>`<li><strong>${esc(item.title)}</strong> · ${esc(item.sku)} · İlan ${esc(item.listing)}
 <div>${new Date(item.at).toLocaleString(currentLocale(),{timeZone:'Europe/Istanbul'})} · ${esc(({review:'İncelemeye alındı',resolved:'Eşleşme doğrulandı',changed:'Güncellendi',added:'Yeni ilan'})[item.status])}</div>
 ${item.reason?`<p>${esc(item.reason)}</p>`:''}
 <ul>${Object.entries(item.changes).map(([key,d])=>`<li>${esc(catalogFieldNames[key]||key)}: ${esc(catalogValue(key,d.before))} → ${esc(catalogValue(key,d.after))}</li>`).join('')}</ul></li>`;
 return `${feed.open.length?`<details><summary>İnceleme bekleyen ilanlar (${feed.open.length})</summary><ul>${feed.open.map(row).join('')}</ul></details>`:''}
 <details><summary>Son katalog bildirimleri (${feed.recent.length})</summary><ul>${feed.recent.map(row).join('')}</ul></details>`;
}

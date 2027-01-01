import {tableSizeControl} from './table-size.js';
import {turnoverDescription,salesTurnoverVisible,customerTurnover} from './sales-turnover.js';
import {analysisMeasures,formatSalesMeasure,visibleSalesBreakdown} from './analysis-metrics.js';
import {t as i18nT,text as i18nText,html as i18nHtml} from './i18n.js';
import {currentLocale} from './i18n.js';
import {esc,date} from './ui.js';
import {topProductsView,productImage} from './top-products.js';
import {paginationButtons} from './pagination-controls.js';

export function salesRangeResult(data,{products=true}={}) {
 if(!data.available)return i18nHtml`<div class="sales-blank" role="status">${esc(data.message)}</div>`;
 const visibility=data.sensitiveVisibility||{cancellations:true,returns:true};
 const amounts=salesTurnoverVisible(data),client=customerTurnover(data),unverified=data.refundsVerified===false;
 const fields=visibleSalesBreakdown(data),productFields=visibleSalesBreakdown(data,{orders:false});
 const summary=analysisMeasures(data.totals,data.refundsVerified);
 const amountLabel=i18nT(productFields.find(([field])=>field===(data.closingBreakdown===true?'afterReturns':'turnover'))?.[1]||'Ciro');
 const warnings=[amounts&&unverified&&visibility.returns?i18nT('İade verileri henüz doğrulanmadı. Gösterilen tutarlar kesin net satışı yansıtmayabilir.'):'',data.partialHistory?i18nText`Aktarım ${date(data.coverageFrom)} tarihinde başlıyor. Önceki günler bu toplama dahil değil.`:'',data.missingProductOrders?i18nT('Eski siparişlerin ürün bilgileri aktarılıyor. Ürün listesi henüz eksiksiz değil.'):'',data.unknownQuantities?i18nT('Adedi doğrulanamayan ürünler TOP 10 sıralamasına alınmadı.'):''].filter(Boolean);
 const metrics=fields.map(([key,label,amount])=>[i18nT(label),formatSalesMeasure(summary[key],amount)]);
 const headers=productFields.map(([,label])=>i18nHtml`<th>${i18nT(label)}</th>`).join('');
 const amountCells=p=>{
  const values=analysisMeasures(p,data.refundsVerified);
  return productFields.map(([key,,amount])=>i18nHtml`<td>${formatSalesMeasure(values[key],amount)}</td>`).join('');
 };
 return i18nHtml`<p class="sales-range-caption">${date(data.from)} – ${date(data.to)} · Türkiye saati</p>${warnings.map(text=>i18nHtml`<p class="sales-warning">${esc(text)}</p>`).join('')}<div class="sales-range-stats">${metrics.map(([label,value])=>i18nHtml`<div><span>${label}</span><strong>${esc(value)}</strong></div>`).join('')}</div>${products&&amounts?topProductsView(data.topProducts,amountLabel.toLocaleLowerCase('tr-TR')):''}<section class="sales-products"><h3>Satılan ürünler <small>${data.productCount} ürün</small></h3>${data.products.length?i18nHtml`<div class="table-scroll"><table><thead><tr><th>Ürün</th><th>Satış adedi</th>${headers}</tr></thead><tbody>${data.products.map(p=>i18nHtml`<tr><td><div class="sales-product-name">${productImage(p)}<div><strong>${esc(p.title)}</strong><small>${esc(p.sku)}</small></div></div></td><td>${p.netQuantity===null?'Teyit bekleniyor':esc(p.netQuantity)}</td>${amounts?amountCells(p):''}</tr>`).join('')}</tbody></table></div><div class="sales-pagination">${tableSizeControl(data.pageSize||25,25)}<button type="button" class="btn" data-product-page="${data.page-1}" ${data.page===0?'disabled':''}>Önceki</button>${paginationButtons({page:data.page,count:Math.ceil(data.productCount/(data.pageSize||25)),attribute:'data-product-page'})}<button type="button" class="btn" data-product-page="${data.page+1}" ${!data.hasMore?'disabled':''}>Sonraki</button></div>`:i18nHtml('<p class="sales-blank">Bu aralıkta ürün kaydı bulunmuyor.</p>')}</section><p class="sales-method">${amounts&&!data.hideMarketplaceSalesCancellations?esc(i18nT(turnoverDescription(data)))+' ':''}${client?i18nT(!data.hideMarketplaceSalesCancellations&&data.turnoverDisplayBasis==='after_cancellations'?'İptal sonrası satış adedi gösterilir.':'Net satış adedi gösterilir.'):i18nT('Satış adedinden iptal/iade adetleri düşülür.')}</p><p class="sales-asof">Son aktarım kapsamı: ${esc(new Date(data.asOf).toLocaleString(currentLocale(),{timeZone:'Europe/Istanbul'}))}</p>`;
}

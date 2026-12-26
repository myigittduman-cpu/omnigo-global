import {t as i18nT,text as i18nText} from './i18n.js';
import {deliverySummary,summaryText} from './export-summary.js';
import {deliveryFields,deliveryProducts,deliveryTrackingCode} from './delivery-fields.js';
import {deliveryPackageLabels,printPackageBarcodes} from './delivery-package-barcodes.js';
import {exportCompanyName} from './company-export-brand.js';
import {primaryDeliveryCarrierLogo} from './delivery-carrier-logos.js';
import {deliveryPdfLayout} from './delivery-pdf-layout.js';
import {currentLocale} from './i18n.js';

export function createDeliveryPdf(snapshot,logos){
 if(!snapshot.orders?.length)throw new Error(i18nT('Evrakta sipariş bulunamadı.'));
 const company=exportCompanyName(snapshot.company||snapshot.sender);
 const cargo=Boolean(snapshot.cargoReceipt);
 const label=cargo?i18nT('Kargo Fişleri'):i18nT('Teslimat Evrakı');
 const {doc,table,details,products,heading}=deliveryPdfLayout({title:label+' · '+snapshot.city,company});
 const headers=new Map(),summary=summaryText(deliverySummary(snapshot.orders));
 snapshot.orders.forEach((order,index)=>{
  if(index)doc.addPage();
  const first=doc.getNumberOfPages();
  const carrierLogo=primaryDeliveryCarrierLogo(logos.carriers,order.shippingLabels);
  printPackageBarcodes(doc,table,deliveryPackageLabels(order),35,carrierLogo?null:logos.carriers,logos[order.provider]);
  details(doc.lastAutoTable.finalY+2,deliveryFields(order,snapshot.sender,snapshot.companyId),[2,6]);
  const productHeaders=[i18nT('Ürün Kodu'),i18nT('Ürün Adı'),i18nT('Adet')];
  if(cargo)productHeaders.push(i18nT('Fatura tutarı (TL)'));
  const productRows=deliveryProducts(order).map(product=>[product.sku,product.title,String(product.quantity),
   ...(cargo?[Number.isSafeInteger(product.invoiceCents)?(product.invoiceCents/100).toLocaleString(currentLocale(),{minimumFractionDigits:2,maximumFractionDigits:2}):'—']:[]),
  ]);
  products(doc.lastAutoTable.finalY+5,productHeaders,productRows,
   {0:{cellWidth:43},1:{cellWidth:cargo?180:215},2:{cellWidth:19,halign:'center'},...(cargo?{3:{cellWidth:35,halign:'right'}}:{})});
  for(let page=first;page<=doc.getNumberOfPages();page++)headers.set(page,order);
 });
 for(const [page,order] of headers){
  const code=deliveryTrackingCode(order,snapshot.companyId);
  const marketplaceLogo=logos[order.provider];
  if(!marketplaceLogo)throw new Error('Pazaryeri logosu eksik.');
  heading(page,{logo:logos.sender,marketplaceLogo,carrierLogo:primaryDeliveryCarrierLogo(logos.carriers,order.shippingLabels),subtitle:label+' · '+(snapshot.city||order.provider),
   summary,footer:(i18nText`Sipariş: ${order.orderNumber}`)+(code?' · '+i18nT('Takip Numarası')+': '+code:'')});
 }
 return doc.output('blob');
}

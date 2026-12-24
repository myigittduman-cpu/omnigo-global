import {jsPDF,autoTable} from './vendor/report-pdf-070.js';
import font from './vendor/report-font-070.js';
import {t,html} from './i18n.js';
import {esc,openDialog} from './ui.js';
import {companyExportLogo,drawCompanyPdfLogo,exportCompanyName} from './company-export-brand.js';
import {deliveryMarketplaceLogo,loadDeliveryCarrierLogos} from './delivery-logos.js';
import {deliveryCarrierLogo,primaryDeliveryCarrierLogo} from './delivery-carrier-logos.js';
import {deliveryPackageLabels,missingPackageBarcode} from './delivery-package-barcodes.js';
import {shipmentInvoiceFields} from './shipment-export-fields.js';

const clean=value=>String(value??'').trim();
const values=list=>[...new Set(list.map(clean).filter(Boolean))].join('\n');
const field=(label,value)=>clean(value)?[t(label),clean(value)]:null;

function detailRows(leftTitle,rightTitle,leftFields,rightFields){
 const left=leftFields.filter(Boolean),right=rightFields.filter(Boolean);
 const header=title=>({content:t(title),colSpan:2,styles:{fillColor:[242,242,242]}});
 return [[header(leftTitle),header(rightTitle)],...Array.from({length:Math.max(left.length,right.length)},(_,index)=>[
  ...(left[index]??['','']),...(right[index]??['','']),
 ])];
}

export function shipmentPackageLabels(rows){
 const labels=new Map(),owners=new Map(),carrierConflicts=new Set();
 for(const {shippingLabels=[]} of rows)for(const label of shippingLabels){
  const key=label.packageId?'id:'+label.packageId:'code:'+(label.value??label.carrier??'');
  const previous=labels.get(key);
  if(!previous)labels.set(key,{...label});
  else{
   if(previous.value!==label.value)previous.value=null;
   if(previous.carrier&&label.carrier&&previous.carrier!==label.carrier){
    carrierConflicts.add(key);
    delete previous.carrier;
   }else if(label.carrier&&!carrierConflicts.has(key))previous.carrier=label.carrier;
  }
  if(label.value&&label.packageId){
   if(!owners.has(label.value))owners.set(label.value,new Set());
   owners.get(label.value).add(key);
  }
 }
 for(const keys of owners.values())if(keys.size>1){
  for(const key of keys)labels.get(key).value=null;
 }
 return [...labels.values()];
}

function printPackages(doc,table,rows,logos,marketplaceLogo){
 const labels=deliveryPackageLabels({shippingLabels:shipmentPackageLabels(rows)});
 table({startY:46,theme:'grid',body:labels.map(label=>[
  label.value?'':missingPackageBarcode(),[label.carrier,label.caption].filter(Boolean).join('\n'),
 ]),columnStyles:{0:{cellWidth:115},1:{cellWidth:67}},
  didParseCell:({row,column,cell})=>{
   const label=labels[row.index];
   if(label.value)cell.styles.minCellHeight=24;
   if(column.index===1&&deliveryCarrierLogo(logos,label.carrier)){
    cell.styles.minCellHeight=34;
    cell.styles.halign='center';
    cell.styles.valign='bottom';
   }
  },
  didDrawCell:({row,column,cell})=>{
   const label=labels[row.index];
   if(column.index===1){
    const carrierLogo=deliveryCarrierLogo(logos,label.carrier);
    if(carrierLogo){
     const width=(cell.width-12)/(marketplaceLogo?2:1);
     if(marketplaceLogo)drawCompanyPdfLogo(doc,marketplaceLogo,cell.x+4,cell.y+2,width,18);
     drawCompanyPdfLogo(doc,carrierLogo,cell.x+(marketplaceLogo?8+width:6),cell.y+2,width,18);
    }
    return;
   }
   if(!label.value)return;
   const moduleWidth=Math.min(.38,(cell.width-8)/label.modules);
   const left=cell.x+(cell.width-label.modules*moduleWidth)/2,top=cell.y+(cell.height-17)/2;
   doc.setFillColor(0);
   for(const bar of label.bars)doc.rect(left+bar.start*moduleWidth,top,bar.length*moduleWidth,13,'F');
   doc.setFontSize(9);doc.setTextColor(20);
   doc.text(label.value,cell.x+cell.width/2,top+17,{align:'center'});
  },
 });
}

export function shipmentCargoSlipPdf(rows,company,logos={}){
 const first=rows[0],provider=first.provider;
 const doc=new jsPDF({orientation:'portrait',unit:'mm',format:'a4'});
 doc.addFileToVFS('NotoSans.ttf',font);
 doc.addFont('NotoSans.ttf','NotoSans','normal');
 doc.setFont('NotoSans');
 doc.setProperties({title:t('Kargo fişi'),subject:exportCompanyName(company)});
 const table=options=>autoTable(doc,{
  margin:{left:14,right:14,top:18,bottom:13},theme:'plain',rowPageBreak:'avoid',
  styles:{font:'NotoSans',fontSize:10,cellPadding:3,textColor:24,overflow:'linebreak',lineColor:[130,130,130]},
  headStyles:{fontStyle:'normal',fillColor:[242,242,242],textColor:24},...options,
 });
 const logoTop=7,logoWidth=76,logoHeight=28,logoGap=9;
 const companyX=(doc.internal.pageSize.getWidth()-2*logoWidth-logoGap)/2;
 const marketplaceX=companyX+logoWidth+logoGap;
 const carrierLogo=primaryDeliveryCarrierLogo(logos.carriers,shipmentPackageLabels(rows));
 const marketplaceWidth=carrierLogo?36:logoWidth;
 // The store asset already includes its gold frame.
 if(logos.company)drawCompanyPdfLogo(doc,logos.company,companyX,logoTop,logoWidth,logoHeight);
 else{
  const center=companyX+logoWidth/2;
  doc.setDrawColor(178,145,80);doc.setLineWidth(.55);
  doc.ellipse(center,21,logoWidth/2,11,'S');
  doc.setFontSize(11);doc.setTextColor(24);
  doc.text(exportCompanyName(company),center,22,{align:'center',maxWidth:64});
 }
 if(logos.marketplace)drawCompanyPdfLogo(doc,logos.marketplace,marketplaceX,logoTop,marketplaceWidth,logoHeight);
 else{
  doc.setFontSize(11);doc.setTextColor(24);
  doc.text(provider,marketplaceX+marketplaceWidth/2,22,{align:'center',maxWidth:marketplaceWidth});
 }
 if(carrierLogo)drawCompanyPdfLogo(doc,carrierLogo,marketplaceX+marketplaceWidth+4,logoTop,marketplaceWidth,logoHeight);
 printPackages(doc,table,rows,carrierLogo?null:logos.carriers,logos.marketplace);
 const billing=rows.map(shipmentInvoiceFields);
 const locations=rows.map(row=>[row.district,row.province].map(clean).filter(Boolean).join(' / '));
 const blocks=[
  ...detailRows('Teslimat bilgileri','Fatura bilgileri',[
   field('Teslim alacak kişi',values(rows.map(row=>row.recipientName))),
   field('İlçe / İl',values(locations)),
   field('Teslimat adresi',values(rows.map(row=>row.deliveryAddress))),
  ],[
   field('Müşteri adı',values(rows.map(row=>row.invoiceName))),
   field('Fatura adresi',values(billing.map(item=>item.invoiceAddress))),
   field('Vergi dairesi',values(billing.map(item=>item.taxOffice))),
   field('Vergi numarası',values(billing.map(item=>item.taxNumber))),
  ]),
  ...detailRows('Satıcı bilgileri','Sipariş bilgileri',
   [field('Satıcı adı',company?.title||exportCompanyName(company))],
   [field('Sipariş numarası',values(rows.map(row=>row.orderNumber)))]),
 ];
 table({startY:doc.lastAutoTable.finalY+4,theme:'grid',body:blocks,
  columnStyles:{0:{cellWidth:28},1:{cellWidth:63},2:{cellWidth:28},3:{cellWidth:63}},
 });
 table({startY:doc.lastAutoTable.finalY+5,theme:'grid',head:[[t('SKU'),t('Ürünler'),t('Adet')]],
  body:rows.map(row=>[clean(row.productCode)||'—',clean(row.productName)||'—',String(row.quantity??'—')]),
  columnStyles:{0:{cellWidth:35},1:{cellWidth:130},2:{cellWidth:17,halign:'right'}},
 });
 return doc.output('blob');
}

export async function createShipmentCargoSlip(rows,company){
 const storeName=exportCompanyName(company).trim().toLocaleLowerCase('tr-TR').replaceAll('ı','i');
 const showCarrier=['fiesta ankastre','terzioğlu shop'].includes(storeName);
 const [shop,marketplace,carriers]=await Promise.all([
  companyExportLogo(company).catch(()=>null),
  deliveryMarketplaceLogo(rows[0].provider).catch(()=>null),
  showCarrier?loadDeliveryCarrierLogos(rows):null,
 ]);
 const number=clean(rows[0].orderNumber).replace(/[^\p{L}\p{N}_.-]/gu,'-').slice(0,65);
 return {blob:shipmentCargoSlipPdf(rows,company,{company:shop,marketplace,carriers}),filename:'Kargo-fisi'+(number?'-'+number:'')+'.pdf'};
}


export function printableLabels(rows){
 if(!rows.length||rows.some(row=>!row.shippingLabels?.length||row.draft||row.cancelled||row.customerReadOnly))return [];
 for(const key of ['provider','orderNumber','recipientName','deliveryAddress','district','province']){
  if(new Set(rows.map(row=>clean(row[key]))).size!==1)return [];
 }
 if(!clean(rows[0].orderNumber)||!clean(rows[0].deliveryAddress)||!clean(rows[0].recipientName))return [];
 const labels=deliveryPackageLabels({shippingLabels:shipmentPackageLabels(rows)});
 return labels.every(label=>label.value&&label.carrier&&label.modules*.25<=140)?labels:[];
}

export function shippingLabelPdf(rows){
 const labels=printableLabels(rows);
 if(!labels.length)throw new Error(t('Etiket bilgileri doğrulanamadı.'));
 const row=rows[0];
 const doc=new jsPDF({orientation:'landscape',unit:'mm',format:[150,100]});
 doc.addFileToVFS('NotoSans.ttf',font);
 doc.addFont('NotoSans.ttf','NotoSans','normal');
 doc.setFont('NotoSans');
 labels.forEach((label,index)=>{
  if(index)doc.addPage([150,100],'landscape');
  doc.setFontSize(13);
  const title=doc.splitTextToSize([row.provider,label.carrier].join(' · '),138);
  if(title.length>1)throw new Error(t('Kargo firması adı etikete sığmıyor.'));
  doc.text(title,6,10);
  const width=Math.min(.45,140/label.modules),left=(150-width*label.modules)/2;
  doc.setFillColor(0);
  for(const bar of label.bars)doc.rect(left+bar.start*width,15,bar.length*width,20,'F');
  doc.setFontSize(10);
  doc.text(label.value,75,41,{align:'center'});
  const lines=doc.splitTextToSize([row.orderNumber+' · '+label.caption,row.recipientName,row.deliveryAddress,[row.district,row.province].filter(Boolean).join(' / ')].join('\n'),138);
  if(lines.length>10)throw new Error(t('Adres etikete sığmıyor. Kargo fişini kullanın.'));
  doc.text(lines,6,50,{lineHeightFactor:1.3});
 });
 return doc.output('blob');
}

export async function openShippingLabel(rows,current,print,{state,refresh}={}){
 const labels=printableLabels(rows);
 if(rows.some(row=>row.provider==='Trendyol')){
  const {openTrendyolCargo,verifyTrendyolPrint}=await import('./trendyol-cargo.js');
  if(!current()||!state)return;
  return openTrendyolCargo({state,rows,current,refresh,printable:labels.length>0,
   print:()=>print({current,createFile:async()=>{
    await verifyTrendyolPrint(state,rows);
    if(!current())throw new Error(t('Liste güncellendi. Etiketi yeniden açın.'));
    return {blob:shippingLabelPdf(rows),filename:'Kargo-etiketi.pdf'};
   }})});
 }
 const carriers=values(labels.map(label=>label.carrier));
 const dialog=openDialog(t('Kargo etiketi'),html`
  <p><strong>${esc(rows[0].provider)} · ${esc(rows[0].orderNumber)}</strong></p>
  ${labels.length?html`<p>Kargo firması · ${esc(carriers)}</p>`:html`<p role="alert">Paket barkodu, taşıyıcı veya adres doğrulanamadı. Pazaryerindeki etiketi kontrol edin.</p>`}
  <p>Bu bağlantıda kargo firması değişikliği desteklenmiyor. Değişikliği satıcı panelinden yapıp güncel barkodun aktarılmasını bekleyin.</p>
  ${labels.length?html`<p>Omnigo etiketi · 150 × 100 mm · ${labels.length} paket</p>
   <div class="dialog-actions"><button class="btn primary" type="button" data-label-print>Etiketi yazdır</button></div>`:''}`);
 dialog.querySelector('[data-label-print]')?.addEventListener('click',()=>{
  if(!current()){
   dialog.querySelector('.dialog-actions').textContent=t('Liste güncellendi. Etiketi yeniden açın.');
   return;
  }
  dialog.close();
  print({current,createFile:async()=>({blob:shippingLabelPdf(rows),filename:'Kargo-etiketi.pdf'})});
 });
}

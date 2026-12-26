import {jsPDF,autoTable} from './vendor/report-pdf-070.js';
import font from './vendor/report-font-070.js';
import {t,html} from './i18n.js';
import {esc} from './ui.js';
import {notificationDetailShell} from './notification-detail.js';
import {workspaceToken} from './workspace-context.js';
import {isVizyonaShipmentStore} from './shipment-product-policy.js';
import {activeShipmentExport} from './shipment-export-rows.js';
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


function validRecipient(rows){
 if(!rows.length||rows.some(row=>row.draft||row.cancelled||row.customerReadOnly))return false;
 for(const key of ['provider','orderNumber','recipientName','deliveryAddress','district','province']){
  if(new Set(rows.map(row=>clean(row[key]))).size!==1)return false;
 }
 return Boolean(clean(rows[0].orderNumber)&&clean(rows[0].deliveryAddress)&&clean(rows[0].recipientName));
}

export function printableLabels(rows){
 if(!validRecipient(rows)||rows.some(row=>!row.shippingLabels?.length))return [];
 const labels=deliveryPackageLabels({shippingLabels:shipmentPackageLabels(rows)});
 return labels.every(label=>label.value&&label.carrier&&label.modules*.25<=140)?labels:[];
}

export function checkedLabelReceipt(rows,data,companyId,printable=true){
 const changed=()=>new Error(t('Sipariş veya paket bilgileri değişti. Listeyi yenileyin.'));
 if(!data?.cargoReceipt||Number(data.companyId)!==Number(companyId)||Number(data.company?.id)!==Number(companyId)
  ||!Array.isArray(data.items)||data.items.length!==rows.length||!rows.length||!Number.isSafeInteger(Number(companyId))||Number(companyId)<1||activeShipmentExport(data).items.length!==rows.length
  ||(printable&&[rows,data.items].some(items=>isVizyonaShipmentStore(companyId)?!validRecipient(items):!printableLabels(items).length)))throw changed();
 const byId=new Map(data.items.map(row=>[row.id,row]));
 const packages=row=>JSON.stringify((row.shippingLabels??[]).map(({packageId,value,carrier,format})=>JSON.stringify([packageId,value,carrier,format])).sort());
 const fields=['provider','orderNumber','recipientName','deliveryAddress','district','province'];
 for(const row of rows){
  const fresh=byId.get(row.id);
  if(!fresh||fields.some(key=>clean(row[key])!==clean(fresh[key]))||(printable&&packages(row)!==packages(fresh)))throw changed();
  byId.delete(row.id);
 }
 return data;
}


// Use the delivery document renderer without creating a delivery or changing dispatch status.
export function deliveryLabelSnapshot(data){
 if(data.labelGroups){
  const orders=data.labelGroups.map(items=>deliveryLabelSnapshot({...data,items,labelGroups:null}).orders[0]);
  return {companyId:data.companyId,sender:data.sender,city:data.city==='all'?t('Tüm şehirler'):data.city,provider:data.provider,orders};
 }
 const {items,companyId,sender}=data,first=items[0];
 const codes=[...new Set(items.map(row=>row.deliveryCode).filter(Boolean))];
 const order={provider:first.provider,orderNumber:first.orderNumber,details:first,
  deliveryCode:codes.length===1?codes[0]:'',
  shippingLabels:shipmentPackageLabels(items).map(({packageId,value,format})=>({packageId,value,format})),
  products:items.map(row=>({sku:row.productCode,title:row.productName,quantity:row.quantity}))};
 return {companyId,sender,city:first.province,provider:first.provider,orders:[order]};
}

// Remove paper connected to the page edge, keeping enclosed white logo lettering.
function tintLogoPaper(pixels,width,height){
 const size=width*Math.ceil(height*.13);
 const queue=new Uint32Array(size);
 let head=0,tail=0;
 function visit(index){
  const i=index*4;
  if(pixels[i]<220||pixels[i+1]<220||pixels[i+2]<220)return;
  pixels[i]=32;pixels[i+1]=44;pixels[i+2]=62;
  queue[tail++]=index;
 }
 for(let x=0;x<width;x++)visit(x);
 while(head<tail){
  const index=queue[head++];
  if(index%width)visit(index-1);
  if(index%width!==width-1)visit(index+1);
  if(index>=width)visit(index-width);
  if(index+width<size)visit(index+width);
 }
}

// Tint only the preview canvas. The PDF keeps the original white paper.
function paintReceipt(context,hasLogo){
 const {width,height}=context.canvas;
 const image=context.getImageData(0,0,width,height),pixels=image.data;
 for(let y=0;y<height;y++){
  for(let x=0;x<width;x++){
   if(y<height*0.13&&((hasLogo&&x<width*.195)||x>width*.705))continue;
   const i=(y*width+x)*4;
   if(Math.max(pixels[i],pixels[i+1],pixels[i+2])-Math.min(pixels[i],pixels[i+1],pixels[i+2])>40)continue;
   const a=1-pixels[i]/255;
   pixels[i]=32+214*a;pixels[i+1]=44+204*a;pixels[i+2]=62+192*a;
  }
 }
 tintLogoPaper(pixels,width,height);
 context.putImageData(image,0,0);
}

export function checkedBatchReceipt(groups,data,companyId){
 const changed=()=>new Error(t('Seçilen siparişler değişti. Listeyi yenileyip tekrar seçin.'));
 if(!groups.length||!Array.isArray(data?.items)||data.items.length!==groups.flat().length)throw changed();
 const byId=new Map(data.items.map(row=>[row.id,row]));
 const items=[],labelGroups=[];
 for(const group of groups){
  if(!group.length)throw changed();
  const fresh=group.map(row=>{
   const item=byId.get(row.id);
   if(!item)throw changed();
   byId.delete(row.id);
   return item;
  });
  try{checkedLabelReceipt(group,{...data,items:fresh},companyId);}
  catch{
   const reason=isVizyonaShipmentStore(companyId)?t('Sipariş, alıcı veya adres doğrulanamadı.'):t('Sipariş, adres veya paket barkodu doğrulanamadı.');
   throw new Error([group[0].provider,group[0].orderNumber,reason,t('Bu siparişi kontrol edin veya seçimden çıkarın.')].join(' · '));
  }
  labelGroups.push(fresh);
  items.push(...fresh);
 }
 return {...data,items,labelGroups};
}

export function openBatchLabels(groups,current,print,options){
 if(!groups.length||groups.some(group=>!group.length))throw new Error(t('Etiket için sipariş seçin.'));
 return openShippingLabel(groups.flat(),current,print,{...options,groups});
}

export async function openShippingLabel(rows,current,print,{state,refresh,companyId,loadReceipt,groups}={}){
 const receipt=(data,canPrint)=>groups?checkedBatchReceipt(groups,data,companyId):checkedLabelReceipt(rows,data,companyId,canPrint);
 const ownDelivery=isVizyonaShipmentStore(companyId);
 const labels=groups?[]:printableLabels(rows);
 const changed=()=>new Error(t('Liste güncellendi. Etiketi yeniden açın.'));
 let file,signature;
 const preview=async(shell,canPrint)=>{
  const box=document.createElement('div');
  box.className='shipment-document-preview';
  box.textContent=t('Kargo fişi hazırlanıyor…');
  shell.body.prepend(box);
  const active=()=>shell.active()&&box.isConnected&&current();
  try{
   const [raw,{createShipmentPdf},{renderShipmentDocument}]=await Promise.all([
    loadReceipt(),import('./shipment-export.js'),import('./shipment-document-preview.js')
   ]);
   if(!active())throw changed();
   const data=receipt(raw,canPrint);
   const snapshot=canPrint?data:{...data,items:data.items.map(row=>({...row,shippingLabels:[]}))};
   const blob=ownDelivery
    ?(await (await import('./delivery-export.js')).createDeliveryFile(deliveryLabelSnapshot(snapshot),'pdf',{company:data.company})).blob
    :await createShipmentPdf(snapshot);
   if(!active())throw changed();
   await renderShipmentDocument(box,blob,{current:active,signal:shell.signal,paintPage:ctx=>paintReceipt(ctx,data.company.hasLogo)});
   if(canPrint&&active()&&box.querySelector('canvas')?.width){
    file={blob,filename:'Kargo-etiketi.pdf'};
    signature=JSON.stringify([data.company,data.sender,data.items]);
    const button=shell.body.querySelector('[data-label-print]');
    if(button)button.disabled=false;
   }
  }catch(error){if(shell.active()&&box.isConnected)box.textContent=error.message;}
 };
 const printReceipt=()=>print({current,createFile:async()=>{
  if(!file||!current())throw changed();
  const data=receipt(await loadReceipt(),true);
  if(!current()||JSON.stringify([data.company,data.sender,data.items])!==signature)throw changed();
  if(!ownDelivery&&rows.some(row=>row.provider==='Trendyol')){
   const {verifyTrendyolPrint}=await import('./trendyol-cargo.js');
   await verifyTrendyolPrint(state,data.items);
  }
  if(!current())throw changed();
  return file;
 }});
 if(!groups&&!ownDelivery&&rows.some(row=>row.provider==='Trendyol')){
  const {openTrendyolCargo}=await import('./trendyol-cargo.js');
  if(!current()||!state)return;
  return openTrendyolCargo({state,rows,current,refresh,printable:labels.length>0,print:printReceipt,preview});
 }
 const canPrint=groups?true:ownDelivery?validRecipient(rows):labels.length>0;
 const shell=notificationDetailShell(state,workspaceToken(state),ownDelivery?t('Teslimat evrakı'):t('Kargo etiketi'),'cargo-label-dialog');
 shell.show(groups?html`<div class="dialog-actions"><span>${groups.length} sipariş · A4 yatay</span><button class="btn primary" type="button" data-label-print disabled>Etiketleri yazdır</button></div>`:canPrint?html`<div class="dialog-actions"><span>${ownDelivery?t("Teslimat evrakı · A4 yatay"):html`${esc(values(labels.map(label=>label.carrier)))} · A4 yatay · ${labels.length} paket`}</span>
  <button class="btn primary" type="button" data-label-print disabled>Etiketi yazdır</button></div>`:
  ownDelivery?html`<p role="alert">Sipariş, alıcı veya adres doğrulanamadı.</p>`:html`<p role="alert">Paket barkodu, taşıyıcı veya adres doğrulanamadı. Yazdırmak için pazaryerindeki etiketi kontrol edin.</p>`);
 shell.body.querySelector('[data-label-print]')?.addEventListener('click',()=>{
  if(!current()){shell.body.querySelector('.dialog-actions').textContent=changed().message;return;}
  shell.dialog.close();
  printReceipt();
 });
 await preview(shell,canPrint);
}

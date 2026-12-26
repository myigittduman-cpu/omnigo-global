import {t as i18nT,text as i18nText,html as i18nHtml} from './i18n.js';
import {deliverySummary,summaryText} from './export-summary.js';
import {deliveryCarrierLogo,primaryDeliveryCarrierLogo} from './delivery-carrier-logos.js';
import {Workbook} from './vendor/report-xlsx-070.js';
import {deliveryFields,deliveryProducts} from './delivery-fields.js';
import {deliveryPackageLabels,missingPackageBarcode,workbookBarcodeImage} from './delivery-package-barcodes.js';
import {exportCompanyName} from './company-export-brand.js';
import {configureWorkbook,configureTableSheet,workbookColors,workbookFont,workbookBorders,solidFill,mergedText,styleHeader,workbookBrandHeading,addWorkbookLogo,workbookBlob} from './workbook-theme.js';

export async function createDeliveryWorkbook(snapshot,logos){
 if(!snapshot.orders?.length)throw new Error(i18nT('Evrakta sipariş bulunamadı.'));
 const company=exportCompanyName(snapshot.company||snapshot.sender);
 const cargo=Boolean(snapshot.cargoReceipt),quantityColumn=cargo?5:6,titleEnd=cargo?4:5;
 const workbook=new Workbook();configureWorkbook(workbook,new Date(),company);
 for(const provider of new Set(snapshot.orders.map(order=>order.provider))){
  const sheet=workbook.addWorksheet(provider);
  configureTableSheet(sheet,[29,8,19,30,30,13],{form:true,paperSize:9,company,rightAligned:[6]});
  const summary=summaryText(deliverySummary(snapshot.orders.filter(order=>order.provider===provider)));
  let start=2;mergedText(sheet,1,1,6,summary,{size:12,bold:true,height:28});
  for(const order of snapshot.orders.filter(order=>order.provider===provider)){
   const carrierLogo=primaryDeliveryCarrierLogo(logos.carriers,order.shippingLabels);
   workbookBrandHeading(sheet,{row:start,columns:6,brand:company,title:(cargo?i18nT('Kargo Fişleri'):i18nT('Teslimat Evrakı'))+' · '+(snapshot.city||provider),logo:logos.sender,partnerLogo:logos[provider],carrierLogo});
   start++;
   for(const label of deliveryPackageLabels(order)){
    start++;
    const logo=carrierLogo?null:deliveryCarrierLogo(logos.carriers,label.carrier);
    const height=label.value||logo?65:27;
    mergedText(sheet,start,1,2,label.caption,{size:10,bold:true,height});
    if(label.value){
     const image=workbookBarcodeImage(label,label.carrier?89:161);
     const id=workbook.addImage({base64:image.base64,extension:'png'});
     sheet.addImage(id,{tl:{col:2,row:start-1+.06},ext:{width:image.width,height:image.height},editAs:'oneCell'});
    }else mergedText(sheet,start,3,label.carrier?4:6,missingPackageBarcode(),{size:10,height});
    if(label.carrier){
     const cell=mergedText(sheet,start,5,6,label.carrier,{size:10,height});
     cell.alignment={wrapText:true,vertical:logo?'bottom':'middle',horizontal:'center'};
     if(logo){
      const fifthColumnPixels=sheet.getColumn(5).width*7+5;
      const regionPixels=fifthColumnPixels+sheet.getColumn(6).width*7+5;
      const pair=[logos[provider],logo].filter(Boolean);
      const slot=regionPixels/pair.length;
      pair.forEach((asset,index)=>{
       const scale=Math.min(106/asset.width,(slot-12)/asset.width,48/asset.height);
       const width=asset.width*scale;
       const x=index*slot+(slot-width)/2;
       const column=x<=fifthColumnPixels?4+x/fifthColumnPixels:5+(x-fifthColumnPixels)/(regionPixels-fifthColumnPixels);
       addWorkbookLogo(workbook,sheet,asset,{column,row:start-1+.06,width,height:asset.height*scale});
      });
     }
    }
   }
   for(const [label,value,link] of deliveryFields(order,snapshot.sender,snapshot.companyId)){
    const row=sheet.getRow(++start);sheet.mergeCells(start,1,start,2);sheet.mergeCells(start,3,start,6);
    row.getCell(1).value=label;row.getCell(3).value=link?{text:value,hyperlink:link}:value||'—';row.getCell(3).numFmt='@';
    const lines=Math.max(1,...String(value||'').split(/\r?\n/).map(line=>Math.ceil(line.length/86)));
    row.height=Math.max(27,lines*16+10);
    for(const column of [1,3]){
     const cell=row.getCell(column);cell.font=workbookFont({bold:column===1});
     cell.fill=solidFill(workbookColors.white);
     cell.alignment={wrapText:true,vertical:'middle',horizontal:'left'};
     cell.border=workbookBorders();
    }
   }
   start++;sheet.mergeCells(start,1,start,2);sheet.mergeCells(start,3,start,titleEnd);
   const header=sheet.getRow(start);styleHeader(header,6);
   for(const [column,label] of [[1,i18nT('Ürün Kodu')],[3,i18nT('Ürün Adı')],[quantityColumn,i18nT('Adet')]])header.getCell(column).value=label;
   if(cargo)header.getCell(6).value=i18nT('Fatura tutarı (TL)');
   for(const product of deliveryProducts(order)){
    const row=sheet.getRow(++start);sheet.mergeCells(start,1,start,2);sheet.mergeCells(start,3,start,titleEnd);
    row.getCell(1).value=product.sku;row.getCell(1).numFmt='@';row.getCell(3).value=product.title;row.getCell(quantityColumn).value=product.quantity;
    if(cargo){row.getCell(6).value=Number.isSafeInteger(product.invoiceCents)?product.invoiceCents/100:null;row.getCell(6).numFmt='#,##0.00';}
    row.height=Math.max(38,Math.ceil(product.title.length/78)*16+12);
    for(const column of cargo?[1,3,5,6]:[1,3,6]){
     const cell=row.getCell(column);cell.font=workbookFont({bold:column>=quantityColumn});cell.fill=solidFill(workbookColors.white);
     cell.alignment={wrapText:true,vertical:'middle',horizontal:column>=quantityColumn?'right':'left'};
     cell.border=workbookBorders();
    }
   }
   sheet.getRow(start).addPageBreak();start+=2;
  }
  sheet.pageSetup.printArea='A1:F'+(start-2);
 }
 return workbookBlob(workbook);
}

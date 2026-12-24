import {t,currentLocale} from './i18n.js';
import {money} from './ui.js';
import {
 configureWorkbook,configureTableSheet,finishTableSheet,tableHeading,styleHeader,
 styleBody,addWorkbookTable,solidFill,workbookText,workbookBlob,
} from './workbook-theme.js';

// Keep the comparison matrix legible in print and in Excel's high-contrast views.
const cells={
 present:{label:'Var',fill:'FFFFAD55',ink:'FF281706'},
 missing:{label:'Yok',fill:'FFAD283B',ink:'FFFFFFFF'},
 review:{label:'Kontrol',fill:'FFB5D6FF',ink:'FF122A48'},
 unknown:{label:'Veri yok',fill:'FF465469',ink:'FFFFFFFF'},
};
const statuses={
 active:'Satışa açık',closed:'Satışa kapalı',out_of_stock:'Stok yok',not_found:'İlan yok',
 unknown:'Doğrulanamadı',conflict:'Eşleşme belirsiz',unmatched:'Eşleşme bekliyor',
};
const filters={all:'Tüm ürünler',active:'Stoklu ve satışa açık',closed:'Kapalı veya stoksuz'};
const scopes={all:'Tümü',missing:'Eksik',present:'Tam',review:'Kontrol / Veri yok'};

function marketCell(market,showPrices,formatCount){
 const state=Object.hasOwn(cells,market?.presence)?cells[market.presence]:cells.unknown;
 const lines=[t(state.label)];
 if(state===cells.present)lines.push(t(Object.hasOwn(statuses,market.status)?statuses[market.status]:statuses.unknown));
 if(market&&market.status!=='not_found'&&(market.quantity!=null||market.priceCents!=null)){
  lines.push(formatCount(market.quantity)+' '+t('adet'));
  if(showPrices)lines.push(Number.isSafeInteger(market.priceCents)?money(market.priceCents):'—');
 }
 const count=market?.offerCount??market?.offers?.length;
 if(count>1)lines.push(formatCount(count)+' '+t('ilan'));
 return {value:lines.join('\n'),state,lines:lines.length};
}

export async function comparisonWorkbook(data){
 if(!Object.hasOwn(scopes,data.presence)||!Array.isArray(data.items)||!Array.isArray(data.providers)||
    (data.total!=null&&data.total!==data.items.length))throw new Error(t('Pazaryeri verileri okunamadı.'));
 const {Workbook}=await import('./vendor/report-xlsx-070.js');
 const workbook=new Workbook(),brand=data.companyName||t('Mağaza')+' '+data.company;
 const priority=name=>name===data.provider?0:name===data.target?1:2;
 const names=data.providers.map(p=>p.name).filter(n=>n!=='Shopify').sort((a,b)=>priority(a)-priority(b));
 const widths=[50,24,23,...names.map(name=>Math.max(22,name.length+5))];
 const formatter=new Intl.NumberFormat(currentLocale());
 const count=value=>Number.isSafeInteger(value)?formatter.format(value):'—';
 configureWorkbook(workbook,new Date(),brand);
 const sheet=workbook.addWorksheet(t('İlan karşılaştırması'));
 configureTableSheet(sheet,widths,{company:brand,frozenColumns:2});
 const note=[t('Kaynak pazaryeri')+' · '+(data.provider||t('Tüm pazaryerleri')),
  t('Hedef pazaryeri')+' · '+(data.target||t('Tüm diğer pazaryerleri'))].join('     →     ');
 const context=[t(filters[data.filter]??filters.all),t(scopes[data.presence]),count(data.items.length)+' '+t('ürün')];
 if(data.query)context.push(t('Ürün ara')+' · '+data.query);
 tableHeading(sheet,{title:t('İlan karşılaştırması'),brand,columns:widths.length,note,context:context.join('    ·    ')});
 if(data.query)sheet.getRow(5).height=52;
 sheet.getRow(7).values=[t('Ürün'),t('Stok kodu'),t('Barkod'),...names].map(workbookText);
 styleHeader(sheet.getRow(7),widths.length);
 for(const item of data.items){
  const values=names.map(name=>marketCell(item.markets?.[name],data.showPrices!==false,count));
  const row=sheet.addRow([item.name||item.sku||item.barcode||t('Ürün'),item.sku,item.barcode,...values.map(v=>v.value)].map(workbookText));
  styleBody(row,widths,{texts:[2,3]});
  for(const [index,{state,lines}] of values.entries()){
   const cell=row.getCell(index+4);
   cell.fill=solidFill(state.fill);
   cell.font={...cell.font,bold:true,color:{argb:state.ink}};
   cell.alignment={vertical:'middle',horizontal:'center',wrapText:true};
   row.height=Math.max(row.height,lines*16+12);
  }
 }
 addWorkbookTable(sheet,widths.length);
 finishTableSheet(sheet,widths);
 return workbookBlob(workbook);
}

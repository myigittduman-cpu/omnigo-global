import {Workbook} from './vendor/report-xlsx-070.js';
import {configureWorkbook,configureTableSheet,finishTableSheet,tableHeading,styleHeader,styleBody,workbookBlob} from './workbook-theme.js';
import {t} from './i18n.js';

export async function productWorkbook(brand,columns,rows,currency,page){
 const workbook=new Workbook(),sheet=workbook.addWorksheet('Shopify');
 const widths=[58,26,24,15,21,20];
 configureWorkbook(workbook,new Date(),brand);
 configureTableSheet(sheet,widths,{company:brand,rightAligned:[4,5]});
 tableHeading(sheet,{title:'Shopify',context:brand,note:t('Sayfa')+' '+page+' · '+currency,columns:widths.length,brand});
 styleHeader(sheet.addRow(columns),widths.length);
 for(const values of rows){
  const row=sheet.addRow(values);
  styleBody(row,widths,{texts:[1,2,3,6],integers:[4]});
  row.getCell(5).numFmt='#,##0.00';
 }
 finishTableSheet(sheet,widths);
 return workbookBlob(workbook);
}

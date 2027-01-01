import {exportCompanyFilename} from './company-export-brand.js';
import {t} from './i18n.js';
import {reportFile,shareReportFile} from './report-file-action.js';
import {shareFilename} from './share-filename.js';

const pending=new WeakSet();
const prepared=new WeakMap();

// Preview, saved PDF and shared PDF use the report month, never the date of export.
export function monthClosingLayout({month,admin}){
 const combined=month>='2027-01';
 const columns=combined?[
  ['channel','Pazaryeri',admin?48:58],['orders','Sipariş adedi',admin?24:31],
  ['gross','Toplam satış',admin?43:49],['combined','İade / İptal',admin?43:53],
  ...(admin?[['panel','Omnigo iptali',39]]:[]),['revenue','Ciro',admin?45:51],
 ]:[
  ['channel','Pazaryeri',48],['orders','Sipariş adedi',24],
  ['gross','Toplam satış',admin?37:43],['returned','İade',admin?30:39],
  ['customer','İptal',admin?30:39],...(admin?[['panel','Omnigo iptali',32]]:[]),
  ['revenue','Ciro',admin?41:49],
 ];
 const grouped=admin&&!combined;
 const meters=grouped?[columns[1],columns[2],['combined','İade / İptal'],columns[5]]:columns.slice(1,-1);
 meters.push(['revenue','Toplam ciro']);
 return {columns,meters,grouped};
}

// From January 2027 the server includes any missing sale in gross. The panel column is informational.
export function closingDeductions({admin,month}){
 return month>='2027-01'?['combined']:['returned','customer',...(admin?['panel']:[])];
}

export function validClosingAmounts(row,{admin,month}){
 if(!row||Object.hasOwn(row,'panel')!==admin||Object.hasOwn(row,'unclassified')!==admin)return false;
 const nonnegative=value=>Number.isSafeInteger(value)&&value>=0;
 if(![row.orders,row.gross,row.returned,row.customer].every(nonnegative))return false;
 if(admin&&(!nonnegative(row.panel)||row.unclassified!==0))return false;
 const deductions=closingDeductions({admin,month}).map(key=>closingCell(row,key));
 return nonnegative(row.revenue)&&deductions.every(nonnegative)&&
  row.revenue===deductions.reduce((remaining,value)=>remaining-value,row.gross);
}

export function closingCell(row,key){
 if(key!=='combined')return row[key];
 if(!Number.isSafeInteger(row.returned)||!Number.isSafeInteger(row.customer))return null;
 const total=row.returned+row.customer;
 return Number.isSafeInteger(total)?total:null;
}

async function buildFile(snapshot){
 const {monthClosingPdf}=await import('./admin-month-pdf.js');
 const blob=await monthClosingPdf(snapshot);
 const name=exportCompanyFilename({name:snapshot.store});
 const kind=snapshot.admin?'Yönetici':'Mağaza';
 return Object.freeze({blob,filename:shareFilename('Omnigo-'+name+' '+snapshot.month+' Ay Kapanışı '+kind+'.pdf')});
}

// Reuse only the exact preview snapshot. A changed projection gets its own PDF.
export async function createMonthClosingFile(report){
 const key=JSON.stringify(report);
 const cached=prepared.get(report);
 if(cached?.key===key)return cached.file;
 const file=buildFile(structuredClone(report));
 prepared.set(report,{key,file});
 try{return await file;}
 catch(error){
  if(prepared.get(report)?.file===file)prepared.delete(report);
  throw error;
 }
}

export async function shareMonthClosing(report,button,stillCurrent,environment=globalThis){
 if(!stillCurrent()||pending.has(button))return 'stale';
 const disabled=button.disabled;
 pending.add(button);
 button.disabled=true;
 try{
  const {blob,filename}=await createMonthClosingFile(report);
  if(!stillCurrent())return 'stale';
  const file=reportFile(blob,filename,environment);
  return await shareReportFile(file,stillCurrent,environment);
 }catch(error){
  if(!stillCurrent())return 'stale';
  if(error?.name==='AbortError')return 'cancelled';
  throw error instanceof Error?error:new Error(t('Rapor paylaşıma hazırlanamadı.'));
 }finally{
  pending.delete(button);
  if(stillCurrent())button.disabled=disabled;
 }
}

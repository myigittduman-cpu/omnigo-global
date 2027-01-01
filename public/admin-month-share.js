import {exportCompanyFilename} from './company-export-brand.js';
import {t} from './i18n.js';
import {reportFile,shareReportFile} from './report-file-action.js';
import {shareFilename} from './share-filename.js';

const pending=new WeakSet();
const prepared=new WeakMap();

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

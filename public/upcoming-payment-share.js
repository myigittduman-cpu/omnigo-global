import {html,t} from './i18n.js';
import {bindDocumentShare} from './document-share.js';
import {downloadStatus,saveReportFile} from './report-download.js';
import {esc,openDialog} from './ui.js';

export function openUpcomingPaymentShare({model,company,current,onFileReady}){
 if(!model.dates.length||!current())return null;
 return openPreparedPdfShare({title:t('Hakediş paylaşımı'),description:t('Seçili ödemelerin PDF belgesi hazırlanıyor.'),current,onFileReady,manualFallback:true,createFile:async alive=>{
  const {createUpcomingPaymentFile}=await import('./upcoming-payment-export.js');
  if(alive())return createUpcomingPaymentFile(model,company,{fitToContent:true});
 }});
}

export function openPreparedPdfShare({title,description,current,onFileReady,createFile,manualFallback=false}){
 if(!current())return null;
 const dialog=openDialog(title,html`<div class="shipment-document-options" data-upcoming-pdf-share>
  <p data-upcoming-share-help>${esc(description)}</p>
  <div data-upcoming-share-actions>
   <button type="button" class="btn primary" data-prepare-share="pdf" disabled>PDF hazırlanıyor…</button>
   ${manualFallback?html`<button type="button" class="btn" data-upcoming-share-download hidden>PDF indir</button>
   <a class="btn" data-upcoming-share-whatsapp href="https://web.whatsapp.com/" target="_blank" rel="noopener noreferrer" hidden>WhatsApp Web</a>`:''}
  </div>
  <p data-file-share-message role="status" aria-live="polite"></p>
 </div>`,{className:'upcoming-payments-share-dialog'});
 const content=dialog.querySelector('[data-upcoming-pdf-share]');
 const alive=()=>current()&&dialog.open&&content.isConnected;
 bindDocumentShare(content,{
  current:alive,sharePdfOnOpen:true,
  sharePdfAutomatically:!manualFallback||typeof globalThis.__OMNIGO_SHARE_REPORT__==='function',
  shareOptions:manualFallback?{retryInDialog:false}:undefined,
  createFile:()=>createFile(alive),
  onFileReady:file=>{content.querySelector('[data-upcoming-share-help]').hidden=true;onFileReady?.(file);},
  onShareError:manualFallback?file=>{
   const download=content.querySelector('[data-upcoming-share-download]');
   const status=content.querySelector('[data-file-share-message]');
   download.hidden=false;
   content.querySelector('[data-upcoming-share-whatsapp]').hidden=false;
   download.onclick=async()=>{
    if(!alive()||download.disabled)return;
    download.disabled=true;
    try{
     const result=await saveReportFile(file,file.name,alive,globalThis,null,{browserDownload:true});
     if(alive())status.textContent=downloadStatus(result);
    }catch(error){if(alive())status.textContent=error.message;}
    finally{download.disabled=false;}
   };
   return t('Cihaz paylaşımı açılamadı. PDF’yi indirip WhatsApp Web’de konuşmaya ekleyin.');
  }:undefined
 });
 return dialog;
}

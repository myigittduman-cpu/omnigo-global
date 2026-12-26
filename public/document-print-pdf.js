import {LocalPdfResources} from './shipment-document-preview.js';
import {t} from './i18n.js';

let printStyles;
function loadPrintStyles(){
 if(!printStyles)printStyles=new Promise((resolve,reject)=>{
  const style=document.createElement('link');style.rel='stylesheet';style.href='/document-print.css';
  style.onload=resolve;
  style.onerror=()=>{style.remove();printStyles=undefined;reject(new Error(t('Baskı önizlemesi hazırlanamadı. Yeniden deneyebilirsiniz.')));};
  document.head.append(style);
 });
 return printStyles;
}

export async function preparePrintResources(){
 const [lib]=await Promise.all([import('./vendor/document-pdf-6.4.299.js'),loadPrintStyles()]);
 lib.GlobalWorkerOptions.workerSrc='/vendor/document-pdf-worker-6.4.299.js';
 return lib;
}

export async function openPdfPrintJob(blob,current){
 const [lib,bytes]=await Promise.all([preparePrintResources(),blob.arrayBuffer()]);
 if(!current())throw new Error(t('Rapor kapatıldı.'));
 const task=lib.getDocument({data:new Uint8Array(bytes),BinaryDataFactory:LocalPdfResources,useWorkerFetch:false,useWasm:false,disableFontFace:true,enableXfa:false,disableWorkerRendering:true,isEvalSupported:false});
 const root=document.createElement('section');root.className='document-print-pages';root.setAttribute('aria-hidden','true');document.body.append(root);
 let renderTask,disposed=false;
 const dispose=()=>{
  if(disposed)return;
  disposed=true;
  renderTask?.cancel();
  root.remove();
  void task.destroy().catch(()=>{});
  document.body.classList.remove('document-printing');
 };
 const active=()=>!disposed&&current();
 try{
  const pdf=await task.promise;
  const render=async()=>{
   document.body.classList.remove('document-printing');
   root.replaceChildren();
   const pixels=Math.min(3000000,75000000/pdf.numPages);
   try{
    for(let number=1;number<=pdf.numPages;number++){
     if(!active())return false;
     const page=await pdf.getPage(number);
     if(!active())return false;
     const base=page.getViewport({scale:1});
     const viewport=page.getViewport({scale:Math.min(2,Math.sqrt(pixels/(base.width*base.height)))});
     const canvas=document.createElement('canvas');canvas.width=Math.ceil(viewport.width);canvas.height=Math.ceil(viewport.height);
     renderTask=page.render({canvasContext:canvas.getContext('2d'),viewport});
     try{await renderTask.promise;}finally{renderTask=null;page.cleanup();}
     if(!active())return false;
     root.append(canvas);
    }
    if(!active())return false;
    document.body.classList.add('document-printing');
    return true;
   }finally{
    if(!active())dispose();
   }
  };
  return {render,dispose};
 }catch(error){dispose();throw error;}
}

import {beginContentLoad,contentError} from './content-state.js';
import {preserveTablePosition} from './table-page-scroll.js';
import {t} from './i18n.js';

// A report may be a standalone page or the selected tab in the overview.
export function visibleClosing(root){
 const panel=root.querySelector('[data-admin-closing],[data-closing-form]');
 return panel?.closingRefresh&&!panel.closest('[role=tabpanel]')?.hidden?panel:null;
}

// Compare generated markup, not the live DOM with its extra table controls.
function updateReport(result,previous,markup){
 if(previous===markup)return;
 if(!previous){result.innerHTML=markup;return;}
 const doc=result.ownerDocument;
 const values='.close-meters strong,tbody td:not([data-manual]),tbody td[data-manual] [data-close-history],tfoot td,tfoot th:not(:first-child)';
 const skeleton=html=>{
  const template=doc.createElement('template');
  template.innerHTML=html;
  const text=Array.from(template.content.querySelectorAll(values),cell=>{
   const value=cell.textContent;
   cell.textContent='';
   return value;
  });
  return {shape:template.innerHTML,text};
 };
 const before=skeleton(previous),after=skeleton(markup);
 const cells=result.querySelectorAll(values);
 if(before.shape===after.shape&&cells.length===after.text.length){
  for(const [i,cell] of cells.entries())if(before.text[i]!==after.text[i])cell.textContent=after.text[i];
  return;
 }
 // Capture at commit time so scrolling while the request is in flight wins.
 const restore=preserveTablePosition(result);
 const focused=result.querySelector('.table-scroll')===doc.activeElement;
 result.innerHTML=markup;
 if(focused)result.querySelector('.table-scroll')?.focus({preventScroll:true});
 restore();
}

export function bindClosingRefresh({panel,form,input,result,valid,select,read,render,disable}){
 let selected='',displayed='',previous='',pending=null;
 const dialogOpen=()=>panel.ownerDocument.querySelector('dialog[open]');
 async function load(passive=false,force=false){
  if(!valid())return false;
  const month=input.value;
  if(passive&&(pending||dialogOpen()||form.querySelector('input:focus')||!selected||month!==selected))return false;
  if(!passive&&!form.reportValidity())return false;
  if(!force&&pending?.month===month)return false;
  pending?.controller.abort();
  const request={month,controller:new AbortController()};
  pending=request;
  const current=()=>valid()&&input.value===month&&!request.controller.signal.aborted;
  if(!passive){
   selected=month;
   if(month!==displayed)disable?.();
   select(month);
  }
  const finish=displayed?null:beginContentLoad(result,'Ay kapanışı hazırlanıyor…');
  try{
   const data=await read(month,request.controller.signal);
   if(!current()||(passive&&dialogOpen()))return false;
   const {markup,commit}=render(data,month,current);
   result.querySelector('[data-closing-warning]')?.remove();
   updateReport(result,previous,markup);
   previous=markup;
   displayed=month;
   commit?.();
   return true;
  }catch(error){
   if(!current())return false;
   disable?.();
   const restricted=[401,403,404,423].includes(error.status);
   if(restricted)panel.ownerDocument.querySelector('#dialog:is(.close-dialog,.close-entry-dialog,.close-history-dialog)[open]')?.close();
   if(displayed===month&&!restricted){
    if(!result.querySelector('[data-closing-warning]')){
     const warning=result.ownerDocument.createElement('p');
     warning.className='sales-warning';
     warning.dataset.closingWarning='';
     warning.setAttribute('role','status');
     warning.textContent=t('Rapor yenilenemedi. Son alınan bilgiler gösteriliyor.');
     result.append(warning);
    }
   }else{
    displayed=previous='';
    result.innerHTML=contentError(error.message);
   }
   return false;
  }finally{
   if(pending===request)pending=null;
   finish?.();
  }
 }
 panel.closingRefresh=()=>load(true);
 form.onsubmit=event=>{event.preventDefault();void load();};
 return {open:()=>{if(!displayed)void load();},load,reload:()=>load(false,true)};
}

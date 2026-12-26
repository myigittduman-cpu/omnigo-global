import {date,openDialog} from './ui.js';
import {validCalendarDate} from './calendar-date.js';
import {manualPaymentForm} from './payment-form.js';
import {paymentReceiptForm} from './payment-receipt-form.js';
import {openPaymentDetail} from './payment-details.js';
import {addDialogBack,closeDialogThen} from './dialog-return.js';
import {paymentDayItems,paymentDayPage,paymentDayView} from './payment-day-view.js';
import {createPaymentSelection,editablePayment} from './payment-selection.js';
import {openCalendarPaymentRemoval} from './upcoming-payment-adjustment.js';
import {paintContent} from './content-paint.js';

export function openPaymentDay({day,report,getReport=()=>report,state,onSave,onPaymentNotice,current=()=>true}){
 if(!current()||!validCalendarDate(day)||day<report.from||day>report.to)return;
 let rows=paymentDayItems(report,day),page=1,pageSize=3,dialog,panel;
 const canManage=state.user.role==='admin';
 const view=()=>paymentDayView(rows,canManage,selection,page,Boolean(onPaymentNotice),pageSize);
 const active=()=>dialog?.open&&dialog.classList.contains('payment-day-dialog')&&current();
 async function reload(){
  await onSave();
  const latest=getReport();
  if(current()&&latest)rows=paymentDayItems(latest,day);
 }
 const afterSave=async()=>{await reload();selection?.reset();if(current())open();};
 const selection=canManage?createPaymentSelection({
  state,rows:()=>rows,current:active,render,
  onDeleted:async ids=>{
   rows=rows.filter(row=>!ids.includes(row.id));
   render();await reload();render();
  },
 }):null;
 function render(){
  if(!active())return;
  selection?.sync();
  page=paymentDayPage(rows,page,pageSize).page;
  const left=panel.querySelector('.payment-day-table-wrap')?.scrollLeft||0;
  paintContent(panel,view());
  const table=panel.querySelector('.payment-day-table-wrap');if(table)table.scrollLeft=left;
 }
 function showChild(create){
  if(!active())return;
  void closeDialogThen(dialog,()=>{
   if(!current())return;
   const child=create();
   if(child)addDialogBack(child,open,'Günün hakedişlerine dön');else open();
  });
 }
 function open(){
  if(!current())return;
  const latest=getReport();if(latest)rows=paymentDayItems(latest,day);
  page=paymentDayPage(rows,page,pageSize).page;
  dialog=openDialog(date(day)+' · Hakediş detayları',view(),{className:'payment-day-dialog'});
  panel=dialog.querySelector('.dialog-body');
  selection?.bind(panel);
  panel.addEventListener('change',event=>{
   if(!event.target.matches('select[data-table-size]'))return;
   if(!active()||selection?.busy){event.target.value=String(pageSize);return;}
   pageSize=Number(event.target.value);page=1;render();
   panel.querySelector('[data-table-size]')?.focus({preventScroll:true});
  });
  panel.addEventListener('click',event=>{
   const button=event.target.closest('button');if(!button||!active()||selection?.busy)return;
   if(button.hasAttribute('data-day-payment-page')){
    page=paymentDayPage(rows,button.dataset.dayPaymentPage,pageSize).page;render();
    panel.querySelector('[aria-current=page]')?.focus({preventScroll:true});return;
   }
   if(canManage&&button.hasAttribute('data-day-payment-add')){
    const latest=getReport();
    const upcoming=latest?.upcoming;
    showChild(()=>manualPaymentForm(null,state,afterSave,{expectedDate:day,preferredChannel:latest?.channel,warnings:upcoming?.sourceWarnings,
     availableChannels:upcoming?.recordChannels??upcoming?.manualChannels,forecastChannels:upcoming?.manualChannels}));return;
   }
   if(canManage&&onPaymentNotice&&button.hasAttribute('data-payment-notice')){
    void closeDialogThen(dialog,()=>{if(current())onPaymentNotice(open);});return;
   }
   if(canManage&&button.hasAttribute('data-day-payment-remove')){
    const row=rows.find(item=>String(item.id)===button.dataset.dayPaymentRemove);
    if(row)showChild(()=>openCalendarPaymentRemoval(row,{state,current,onSave:afterSave}));
    return;
   }
   const record=rows.find(item=>item.id===Number(button.dataset.dayPaymentDetail||button.dataset.dayPaymentEdit||button.dataset.dayPaymentReceipt));
   if(!record)return;
   if(button.hasAttribute('data-day-payment-detail')){showChild(()=>openPaymentDetail(record,{state,onSave:afterSave,current}));return;}
   if(!canManage||!editablePayment(record))return;
   if(button.hasAttribute('data-day-payment-edit'))showChild(()=>manualPaymentForm(record,state,afterSave,{warnings:getReport()?.upcoming?.sourceWarnings}));
   if(button.hasAttribute('data-day-payment-receipt'))showChild(()=>paymentReceiptForm(record,state,afterSave));
  });
 }
 open();
 return {refresh(){
  if(!active()||selection?.busy)return;
  const latest=getReport();
  if(latest)rows=paymentDayItems(latest,day);
  render();
 }};
}

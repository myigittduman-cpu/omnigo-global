import {t} from './i18n.js';
import {openDialog,toast} from './ui.js';
import {api} from './api.js';
import {confirmMutation} from './action-confirmation.js';
import {canApprovePayment} from './payment-approval.js';
import {workspaceToken,sameWorkspace} from './workspace-context.js';
import {addDialogBack,bindManagementBack,closeDialogThen} from './dialog-return.js';
import {scrollTableStart} from './table-page-scroll.js';
import {paintContent} from './content-paint.js';
import {openPaymentDetail} from './payment-details.js';
import {manualPaymentForm} from './payment-form.js';
import {paymentReceiptForm} from './payment-receipt-form.js';
import {applyPaymentApproval,awaitingForecast,paymentListItems,receivedPaymentPage,receivedPaymentsPerPage} from './received-payments-data.js';
import {openUpcomingPaymentReceipt} from './upcoming-payment-receipt.js';
import {paymentListTabs,receivedPaymentsView} from './received-payments-view.js';
import {createPaymentSelection,editablePayment} from './payment-selection.js';
import {openCalendarPaymentRemoval} from './upcoming-payment-adjustment.js';

export function receivedPaymentsDialog({getReport,state,onSave,onReportChanged,onMarketplaceChange,current=()=>true}){
 let tab='received',panel=null,dialog=null,approving=false,filtering=false,reportScope='';
 let notice=false,back=null,pageSize=receivedPaymentsPerPage;
 const pages={pending:1,reported:1,received:1,calendar:1,awaiting:1};
 const token=workspaceToken(state);
 const canManage=state.user.role==='admin';
 const valid=()=>sameWorkspace(state,token)&&current()&&getReport();
 const allowed=key=>notice&&key==='awaiting'||paymentListTabs(canManage,notice).some(([id])=>id===key);
 const rows=()=>valid()?paymentListItems(getReport(),tab):[];
 const selection=canManage?createPaymentSelection({
  state,rows,current:()=>!filtering&&valid()&&dialog?.open&&dialog.classList.contains('received-payments-dialog'),
  render:()=>refresh(),
  onDeleted:async ids=>{
   const deleted=new Set(ids),report=getReport();
   report.items=report.items.filter(item=>!deleted.has(item.id));
   for(const field of ['items','periodItems']){
    if(report.upcoming?.[field])report.upcoming[field]=report.upcoming[field].filter(item=>item.source!=='manual'||!deleted.has(item.id));
   }
   refresh();
   await onSave();
  },
 }):null;
 const syncScope=()=>{
  const {from,to,channel='all'}=getReport();
  const scope=JSON.stringify([from,to,channel]);
  if(scope===reportScope)return;
  reportScope=scope;selection?.reset();
  for(const key of Object.keys(pages))pages[key]=1;
 };
 const refresh=()=>{
  if(!valid()||!dialog?.open||!dialog.classList.contains('received-payments-dialog'))return;
  syncScope();
  selection?.sync();
  pages[tab]=receivedPaymentPage(getReport(),pages[tab],tab,pageSize).page;
  paintContent(panel,render());
 };
 const render=()=>receivedPaymentsView(getReport(),pages[tab],canManage,tab,selection,{notice,back:!!back,pageSize});
 const afterSave=async()=>{await onSave();if(valid())open();};
 function open(){
  if(!valid())return;
  syncScope();
  pages[tab]=receivedPaymentPage(getReport(),pages[tab],tab,pageSize).page;
  dialog=openDialog(t(tab==='awaiting'?'Teyit bekliyor':notice?'Ödendi Bildirimi':'Ödeme detayları'),render(),{className:'received-payments-dialog'});
  panel=dialog.querySelector('.dialog-body');
  if(back)bindManagementBack(dialog,()=>panel.querySelector('[data-received-back]')?.click());
  selection?.bind(panel);
  panel.addEventListener('change',async event=>{
   const filter=event.target;
   if(filter.matches('select[data-table-size]')){
    if(!valid()||filtering||approving||selection?.busy){filter.value=String(pageSize);return;}
    pageSize=Number(filter.value);
    for(const key of Object.keys(pages))pages[key]=1;
    refresh();scrollTableStart(panel,'table');
    panel.querySelector('[data-table-size]')?.focus({preventScroll:true});return;
   }
   if(!filter.matches('[data-payment-marketplace]')||!valid()||filtering||approving||selection?.busy)return;
   filter.disabled=true;filtering=true;
   try{await onMarketplaceChange?.(filter.value);}
   finally{filtering=false;if(filter.isConnected){filter.value=getReport()?.channel||'all';filter.disabled=false;}}
  });
  panel.addEventListener('click',async event=>{
   const button=event.target.closest('button');if(!button||!valid()||approving||filtering||selection?.busy)return;
   if(button.hasAttribute('data-received-back')&&back){await closeDialogThen(dialog,back);return;}
   if(button.hasAttribute('data-payment-list-tab')){
    if(!allowed(button.dataset.paymentListTab)||tab===button.dataset.paymentListTab)return;
    selection?.reset();tab=button.dataset.paymentListTab;refresh();
    panel.querySelector(`[data-payment-list-tab="${tab}"]`)?.focus({preventScroll:true});scrollTableStart(panel,'table');return;
   }
   if(button.hasAttribute('data-received-page')){
    pages[tab]=receivedPaymentPage(getReport(),button.dataset.receivedPage,tab,pageSize).page;refresh();
    panel.querySelector('[aria-current="page"]')?.focus({preventScroll:true});scrollTableStart(panel,'table');return;
   }
   if(canManage&&tab==='awaiting'&&button.hasAttribute('data-awaiting-forecast')){
    const report=getReport(),forecast=report.upcoming?.periodItems?.find(item=>String(item.id)===button.dataset.awaitingForecast);
    const row=forecast&&rows().find(item=>item.id==null&&item.channel===forecast.channel&&item.date===forecast.date
     &&item.amountCents===forecast.amountCents);
    if(row&&awaitingForecast(report,row)===forecast){
     await closeDialogThen(dialog,()=>openUpcomingPaymentReceipt(forecast,{state,current:valid,onSave:afterSave}));
    }
    return;
   }
   if(canManage&&button.hasAttribute('data-received-remove')){
    const row=rows().find(item=>String(item.id)===button.dataset.receivedRemove);
    if(row)await closeDialogThen(dialog,()=>{
     const child=openCalendarPaymentRemoval(row,{state,current:valid,onSave:afterSave});
     if(child)addDialogBack(child,open,'Ödeme detaylarına dön');else open();
    });
    return;
   }
   const id=Number(button.dataset.receivedDetail||button.dataset.receivedReceipt||button.dataset.receivedEdit||button.dataset.receivedApprove);
   const record=rows().find(item=>Number(item.id)===id);if(!record)return;
   if(button.hasAttribute('data-received-approve')){await approve(record,button);return;}
   if(button.hasAttribute('data-received-edit')){await closeDialogThen(dialog,()=>openEditor(record));return;}
   await closeDialogThen(dialog,()=>{
    if(!valid())return;
    if(button.hasAttribute('data-received-detail'))return openDetail(id);
    if(canManage){
     const child=paymentReceiptForm(record,state,afterSave);
     if(child)addDialogBack(child,open,'Ödeme detaylarına dön');
    }
   });
  });
  return dialog;
 }
 function show(selectedTab,isNotice=false,returnToDay=null){
  if(!valid()||approving)return;
  notice=isNotice;back=returnToDay;
  tab=allowed(selectedTab)?selectedTab:notice?'reported':'received';
  selection?.reset();
  return open();
 }
 async function approve(record,button){
  if(!canApprovePayment(record,state)||approving)return;
  approving=true;button.disabled=true;
  const path=`/records/payments/${record.id}/approve?company=${token.company}`;
  try{
   await confirmMutation(path,'POST',{version:record.version});
   if(!valid()||!dialog?.open)return;
   const updated=await api(path,'POST',{version:record.version},{confirmed:true});
   if(!valid())return;
   if(applyPaymentApproval(getReport(),updated)){
    onReportChanged?.();
    refresh();
   }
   try{await onSave();if(valid())refresh();}
   catch{toast(t('Ödeme onaylandı. Listeyi yeniden açın; onay işlemini tekrar etmeyin.'));}
  }catch(error){if(!error.cancelled&&valid())toast(error.message);}
  finally{approving=false;if(button.isConnected)button.disabled=false;}
 }
 function openDetail(id){
  if(!valid())return;
  const record=rows().find(item=>Number(item.id)===id);
  if(!record)return open();
  const child=openPaymentDetail(record,{state,onSave:afterSave,current:valid});
  if(canManage&&editablePayment(record)){
   const edit=document.createElement('button');
   edit.type='button';edit.className='btn';edit.textContent=t('Düzenle');
   edit.onclick=()=>closeDialogThen(child,()=>openEditor(record,()=>openDetail(id)));
   child.querySelector('.dialog-body').append(edit);
  }
  addDialogBack(child,open,'Ödeme detaylarına dön');
 }
 function openEditor(record,returnToDetail){
  if(!valid()||!canManage||!editablePayment(record))return;
  const child=manualPaymentForm(record,state,afterSave);
  if(child)addDialogBack(child,returnToDetail||open,returnToDetail?'Hakediş detayına dön':'Ödeme detaylarına dön');
 }
 return {open:tab=>show(tab),openNotice:(tab='reported',back=null)=>show(tab,true,back),refresh};
}

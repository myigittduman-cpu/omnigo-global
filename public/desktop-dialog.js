import {t} from './i18n.js';
import {prepareDialogHeading} from './workspace-heading.js';

const workspacePages=new Map();
// Only page-sized surfaces opt in. Confirmations and compact input dialogs stay modal.
const widePageSelector=[
 '.gmail-workspace-dialog','.settings-dialog','.settings-page-dialog','.customer-settings-dialog','.parasut-invoices-dialog',
 '.fiesta-history-dialog',
 '.account-directory-editor','.customer-permissions-dialog','.customer-setup-dialog','.store-creation-dialog',
 '.marketplace-editor-dialog','.listing-detail-dialog','.marketplace-listing-dialog','.inventory-dialog',
 '.count-list-screen','.notification-detail-dialog','.connection-control-dialog','.operation-dossier-dialog',
 '.order-detail-dialog','.shipment-notification-dialog','.shipment-document-dialog',
 '.delivery-additions-dialog','.payment-day-dialog','.received-payments-dialog','.profitability-rates-dialog',
 '.sales-map-dialog','.storefront-dialog','.transfer-status-dialog','.inbox-detail-panel','.event-notification-dialog',
 '.navigation-order-dialog','.system-health-detail','.new-product-publication-dialog','.purchase-price-import-dialog'
].join(',');

function labelBack(dialog){
 // A multi-step editor has separate back and exit actions.
 const button=dialog.querySelector(':scope > .marketplace-editor-heading > [data-prev]')||
  dialog.querySelector(':scope > .dialog-head > .close,:scope > header :is([data-transfer-close],[data-close-listing-window],[data-health-close],[data-close]),:scope > .listing-screen-header > button,:scope > [data-close-inbox-dialog]');
 if(!button)return;
 prepareDialogHeading(dialog,button);
 if(button.hasAttribute('data-workspace-page-back'))return;
 button.dataset.workspacePageBack='';
 button.textContent=t('Geri');
 button.setAttribute('aria-label',t('Geri'));
}

export function closeWorkspacePages({restorePosition=false}={}){
 for(const dialog of [...workspacePages.keys()].reverse()){
  workspacePages.get(dialog).returnToOrigin=restorePosition;
  dialog.dispatchEvent(new Event('omnigo-dialog-navigation'));
  dialog.close();
 }
}

// Detach only the desktop page shell. Form handlers and draft guards need
// to remain bound to the same open dialog until the tab actually closes.
export function suspendWorkspacePage(dialog){
 const record=workspacePages.get(dialog);
 if(!record)return false;
 record.returnToOrigin=false;
 record.cleanup();
 return true;
}

export function showWorkspacePage(dialog,{resuming=false}={}){
 const mounted=workspacePages.get(dialog);
 if(mounted&&dialog.open){labelBack(dialog);return true;}
 mounted?.cleanup();
 const doc=dialog.ownerDocument,win=doc.defaultView,app=doc.getElementById('app');
 const workspace=app?.querySelector('.workspace');
 if(!workspace||dialog.matches('.cargo-label-dialog')||(!resuming&&(dialog.open||!dialog.matches(widePageSelector))))return false;

 const previous=activeDesktopDialog();
 const active=doc.activeElement;
 const position={app:app.scrollTop,page:win.scrollY};
 const record={returnToOrigin:true,cleanup};
 const hidden=new Map();
 const conceal=element=>{
  if(!element||element.contains(dialog)||hidden.has(element))return;
  hidden.set(element,element.inert);
  element.inert=true;
 };
 const protectContent=()=>{
  const main=workspace.querySelector('.main');
  if(!main?.contains(dialog)){conceal(main);return;}
  for(let branch=dialog;branch!==main;branch=branch.parentElement){
   for(const sibling of branch.parentElement.children)if(sibling!==branch)conceal(sibling);
  }
 };
 const changed=records=>{
  if(!dialog.isConnected||!workspace.isConnected){record.returnToOrigin=false;if(dialog.open)dialog.close();cleanup();return;}
  if(activeDesktopDialog()!==dialog)return;
  // Text-only clock and counter updates do not change the workspace structure.
  if(!records.some(record=>[...record.addedNodes,...record.removedNodes].some(node=>node.nodeType===1)))return;
  protectContent();labelBack(dialog);
 };
 const escape=event=>{
  if(event.key!=='Escape'||event.defaultPrevented||activeDesktopDialog()!==dialog||doc.querySelector('dialog:modal'))return;
  event.preventDefault();
  if(dialog.dispatchEvent(new Event('cancel',{cancelable:true})))dialog.close();
 };
 const structure=new MutationObserver(changed);
 function cleanup(event){
  if((event?.type==='close'&&dialog.open)||workspacePages.get(dialog)!==record)return;
  workspacePages.delete(dialog);
  dialogs.delete(dialog);
  structure.disconnect();
  doc.removeEventListener('keydown',escape);
  dialog.removeEventListener('close',cleanup,true);
  delete dialog.dataset.workspacePage;
  delete dialog.dataset.workspaceFullscreen;
  dialog.style.removeProperty('--workspace-page-top');
  dialog.style.removeProperty('--workspace-page-bottom');
  dialog.style.removeProperty('--workspace-page-left');
  dialog.style.removeProperty('--workspace-page-width');
  for(const [element,wasInert] of hidden)if(element.isConnected)element.inert=wasInert;
  if(record.returnToOrigin&&workspace.isConnected){
   app.scrollTop=position.app;win.scrollTo({top:position.page,behavior:'instant'});
   if(active?.isConnected)active.focus({preventScroll:true});
  }
 }

 workspacePages.set(dialog,record);
 dialogs.add(dialog);
 if(previous&&workspacePages.has(previous)){
  conceal(previous);
  dialog.dataset.workspacePage='child';
 }else dialog.dataset.workspacePage='root';
 app.scrollTop=0;win.scrollTo({top:0,behavior:'instant'});
 // The native toolbar and dynamic viewport resize through CSS, independent of the hidden menu.
 dialog.dataset.workspaceFullscreen='';
 dialog.style.setProperty('--workspace-page-top','var(--desktop-bar-height, 0px)');
 dialog.style.setProperty('--workspace-page-bottom','0px');
 dialog.style.setProperty('--workspace-page-left','0px');
 dialog.style.setProperty('--workspace-page-width','100%');
 protectContent();labelBack(dialog);
 structure.observe(app,{childList:true,subtree:true});
 structure.observe(dialog,{childList:true});
 doc.addEventListener('keydown',escape);
 dialog.addEventListener('close',cleanup,true);
 if(!resuming){
  dialog.show();
  if(dialog.dataset.workspacePage==='root'&&win.CustomEvent){
   doc.dispatchEvent(new win.CustomEvent('omnigo-workspace-page-open',{detail:dialog}));
  }
 }
 return true;
}

const dialogs=new Set();

export function activeDesktopDialog(){
 return [...dialogs].reverse().find(dialog=>dialog.open);
}

export function openWorkspacePages(){
 return [...workspacePages.keys()].reverse().filter(dialog=>dialog.open);
}

export function showDesktopDialog(dialog,parent=null){
 if(showWorkspacePage(dialog))return;
 const doc=dialog.ownerDocument;
 if(!doc.documentElement.classList.contains('omnigo-desktop-shell')||
    !doc.getElementById('omnigo-desktop-toolbar')){
  dialog.showModal();
  return;
 }
 if(dialog.open)return;
 const background=parent||doc.getElementById('app');
 const wasInert=background?.inert;
 const prior=doc.activeElement;
 const overlay=doc.createElement('div');
 overlay.className='desktop-dialog-overlay';
 overlay.setAttribute('aria-hidden','true');
 overlay.toggleAttribute('data-nested',Boolean(parent));
 dialog.before(overlay);
 dialog.dataset.desktopDialog=parent?'nested':'page';
 dialogs.add(dialog);
 if(background)background.inert=true;

 const cancel=()=>{
  if(dialog.open&&dialog.dispatchEvent(new Event('cancel',{cancelable:true})))dialog.close();
 };
 const escape=event=>{
  if(event.key!=='Escape'||event.defaultPrevented||activeDesktopDialog()!==dialog||
     doc.querySelector('dialog:modal'))return;
  event.preventDefault();
  cancel();
 };
 overlay.addEventListener('click',cancel);
 doc.addEventListener('keydown',escape);
 function cleanup(){
  if(dialog.open)return;
  dialog.removeEventListener('close',cleanup,true);
  dialogs.delete(dialog);
  doc.removeEventListener('keydown',escape);
  delete dialog.dataset.desktopDialog;
  overlay.remove();
  if(background)background.inert=wasInert;
  if(prior?.isConnected&&doc.activeElement===doc.body)prior.focus({preventScroll:true});
 }
 dialog.addEventListener('close',cleanup,true);
 dialog.show();
}

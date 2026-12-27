import {api} from './api.js';
import {openManagementScreen} from './management-screen.js';
import {canLeaveDialogDrafts} from './dialog-drafts.js';
import {contentError} from './content-state.js';
import {productWorkspaceShell,productInformation,productPriceSummary,productReadOnlyPrices,productWorkspaceTabs,stockCardWorkspaceTabs,stockCardListings} from './product-workspace-view.js';
import {bindIdentifierCopy,productIdentity,watchProductReads} from './product-identifiers.js';
import {mountStockProductContent} from './stock-product-content.js';
import {mountStockChannelPreview} from './stock-channel-templates.js';
import {mountStockParasutPreview} from './stock-parasut-preview.js';
import {mountListingEditor} from './marketplace-listing-editor.js';
import {mountProductHistory} from './product-history-panel.js';
import {mountTransferStatus,transferContents} from './transfer-status.js';
import {mountProductStockField} from './product-stock-field.js';
import {mountProductPurchaseField} from './product-price-fields.js';
import {mountInventoryProductConfiguration} from './inventory-product-configuration.js';
import {mountStockCategoryAssignment} from './stock-category-editor.js';

/** A direct entry has no synthetic parent. Only record screens the user actually visited. */
export function productTrail(){
 const previous=[];
 let screen=null;
 return {
  enter(next){if(screen&&screen!==next)previous.push(screen);screen=next;},
  hasPrevious(available){return previous.some(available);},
  back(available){while(previous.length){const key=previous.pop();if(available(key))return screen=key;}return null;},
  current:()=>screen
 };
}

export function openProductWorkspace(item,{company,current,onClose=()=>{},onReturn,initialTab='prices',stockCard=false,provider='',newProduct=false,showConfiguration=true,listingPrefill=null}){
 const tabs=stockCard?{...stockCardWorkspaceTabs}:productWorkspaceTabs;
 if(stockCard&&!showConfiguration)delete tabs.configuration;
 const targeted=stockCard&&showConfiguration&&listingPrefill!==null;
 const listingEntry=targeted||stockCard&&showConfiguration&&initialTab==='configuration';
 if(listingEntry){initialTab='configuration';tabs.configuration='Yeni pazaryeri ilanı';}
 const first=Object.hasOwn(tabs,initialTab)?initialTab:'prices';
 const className='inventory-dialog listing-transfer-dialog product-workspace-dialog'+(listingEntry?' listing-workspace':'');
 const dialog=openManagementScreen({onReturn},listingEntry?tabs.configuration:'Ürün kartı',productWorkspaceShell(item,{tabs,initialTab:first}),{className});
 const panels=dialog.querySelector('.product-workspace-panels'),controller=new AbortController();
 const alive=()=>current()&&dialog.open&&dialog.contains(panels)&&!controller.signal.aborted;
 bindIdentifierCopy(dialog,alive);
 const buttons=[...dialog.querySelectorAll('[data-product-tab]')],views=new Map([...panels.children].map(panel=>[panel.dataset.productPanel,panel]));
 function listingStockChanged(){views.get('configuration')?.dispatchEvent(new Event('stock-listing-source'));}
 function stockSaved(stock){Object.assign(data.item,stock);listingStockChanged();changed=true;const total=panels.querySelector('[data-product-total]');if(total)total.textContent=(stock.totalQuantity==null?'—':stock.totalQuantity.toLocaleString('tr-TR'))+' adet';paintInformation();historyDirty=true;}
 let data,active=first,editor,history,transfers,changed=false,priceFields=[];
 const trail=productTrail();
 let historyDirty=false,editorDirty=false;
 const menu=dialog.querySelector('.product-workspace-tabs');
 const heading=dialog.querySelector('#dialogTitle');
 let identifiers=null,identityMarkup=productIdentity(item),infoMarkup='',listingMarkup='';
 function paintInformation(){
  const identity=productIdentity(data.item);
  if(identity!==identityMarkup){
   dialog.querySelector('.product-workspace-identity').outerHTML=identityMarkup=identity;
  }
  const markup=productInformation(data);
  if(infoMarkup===markup&&identifiers?.isConnected!==false)return;
  const left=identifiers?.querySelector('.product-workspace-table')?.scrollLeft||0;
  identifiers?.remove();
  const information=views.get('information');
  information.innerHTML=infoMarkup=markup;
  identifiers=information.querySelector('.product-identifiers');
  if(identifiers){
   if(trail.current()==='menu')menu.after(identifiers);
   if(trail.current()==='listings')views.get('listings').append(identifiers);
   identifiers.querySelector('.product-workspace-table').scrollLeft=left;
  }
 }
 function stockMenu(focus=false){
  trail.enter('menu');
  dialog.classList.remove('listing-workspace');
  dialog.dataset.stockPage='menu';
  if(identifiers)menu.after(identifiers);
  heading.textContent='Ürün kartı';
  transfers?.close();
  for(const button of buttons)button.tabIndex=0;
  if(focus)buttons.find(button=>button.dataset.productTab===active)?.focus();
 }
 if(stockCard){
  menu.setAttribute('role','navigation');
  for(const button of buttons){button.removeAttribute('role');button.removeAttribute('aria-selected');}
  for(const panel of views.values()){panel.setAttribute('role','region');panel.setAttribute('aria-label',tabs[panel.dataset.productPanel]);panel.removeAttribute('aria-labelledby');}
 }
 let leaving=false;
 async function back(event){
  if(!alive()||event.type==='cancel'&&event.target!==dialog)return;
  if(leaving||submitting()){event.preventDefault();event.stopImmediatePropagation();return;}
  const available=key=>key==='menu'||buttons.some(button=>button.dataset.productTab===key&&!button.hidden&&!button.disabled);
  if(!trail.hasPrevious(available))return;
  event.preventDefault();event.stopImmediatePropagation();
  leaving=true;
  try{
   if(!await canLeaveDialogDrafts({withinDialog:true})||!alive()||submitting())return;
  }finally{leaving=false;}
  const previous=trail.back(available);
  if(!previous)return;
  if(previous==='menu'){
   views.get(active).dataset.scroll=String(panels.scrollTop);
   stockMenu(true);
  }else select(previous,true);
 }
 dialog.querySelector('.management-screen-back').addEventListener('click',back,{capture:true,signal:controller.signal});
 dialog.addEventListener('cancel',back,{capture:true,signal:controller.signal});
 if(listingEntry)dialog.dataset.stockPage='detail';
 else dialog.removeAttribute('data-stock-page');
 if(stockCard&&first==='information')stockMenu();
 dialog.addEventListener('close',()=>dialog.removeAttribute('data-stock-page'),{once:true});
 function updateProductContentVersion(section,version,images){
  changed=true;
  views.get(section)?.dispatchEvent(new CustomEvent('stock-content-version',{detail:version}));
  if(images)views.get(section)?.dispatchEvent(new CustomEvent('stock-gallery-appended',{detail:images}));
 }
 function select(key,focus=false){
  const button=buttons.find(el=>el.dataset.productTab===key);
  if(!data||!button||button.disabled||button.hidden)return;
  const position=panels.scrollTop;
  if(views.has(active)&&dialog.dataset.stockPage!=='menu')views.get(active).dataset.scroll=String(position);
  trail.enter(key);
  active=key;
  if(stockCard){
   dialog.classList.toggle('listing-workspace',listingEntry||key==='configuration');
   dialog.dataset.stockPage='detail';
   if(identifiers&&key==='information')views.get(key).querySelector('.product-information-table').after(identifiers);
   if(identifiers&&key==='listings')views.get(key).append(identifiers);
   heading.textContent=tabs[key];
   heading.tabIndex=-1;
   heading.focus({preventScroll:true});
  }else for(const el of buttons){const selected=el===button;el.setAttribute('aria-selected',String(selected));el.tabIndex=selected?0:-1;}
  for(const [name,panel] of views)panel.hidden=name!==key;
  panels.scrollTop=Number(views.get(key).dataset.scroll||0);
  if(key==='prices'&&!views.get(key).dataset.ready)mountPrices();
  else if(key==='prices'&&editorDirty){editorDirty=false;void editor?.refresh();}
  if(key==='history'){
   if(!history)history=mountProductHistory(views.get(key),{company,key:data.item.key,current:alive});
   else if(historyDirty)void history.refresh();
   historyDirty=false;
  }
  if(key==='media'&&!views.get(key).dataset.ready){
   const panel=views.get(key);panel.dataset.ready='true';
   void mountStockProductContent(panel,data.item,{company,current:alive,signal:controller.signal,
    onChanged:version=>updateProductContentVersion('configuration',version),
    continueListing:newProduct?()=>select('configuration',true):null});
  }
  if(key==='configuration'&&!views.get(key).dataset.ready){
   const panel=views.get(key);
   panel.dataset.ready='true';
   void mountInventoryProductConfiguration(panel,data.item,{company,current:alive,signal:controller.signal,stockSource:()=>data.item,
    onSaved:(version,images)=>updateProductContentVersion('media',version,images),newProduct,openContent:()=>select('media',true),listingPrefill:targeted?listingPrefill:null});
  }
  if(key==='channelPreview')void mountStockChannelPreview(views.get(key),data.item,{company,current:alive,signal:controller.signal});
  if(key==='erp'&&!views.get(key).dataset.ready){
   const panel=views.get(key);panel.dataset.ready='true';
   void mountStockParasutPreview(panel,data.item,{company,current:alive,signal:controller.signal});
  }
  if(key==='category'){
   const panel=views.get(key);
   if(!panel.dataset.ready){
    panel.dataset.ready='true';
    void mountStockCategoryAssignment(panel,{company,productKey:data.item.key,current:alive,signal:controller.signal,onSaved:()=>{changed=true;}});
   }
  }
  if(key==='transfers')transfers?.open();
  else transfers?.close();
  if(focus&&!stockCard){
   button.focus({preventScroll:true});
   button.scrollIntoView({block:'nearest',inline:'nearest'});
  }
 }
 for(const button of buttons){
  button.onclick=()=>select(button.dataset.productTab);
  button.onkeydown=event=>{
   if(stockCard)return;
   if(!['ArrowLeft','ArrowRight','Home','End'].includes(event.key))return;
   event.preventDefault();const available=buttons.filter(el=>!el.hidden&&!el.disabled),index=available.indexOf(button);
   const next=event.key==='Home'?0:event.key==='End'?available.length-1:(index+(event.key==='ArrowRight'?1:-1)+available.length)%available.length;
   if(available[next])select(available[next].dataset.productTab,true);
  };
 }
 function mountPrices(){
  const panel=views.get('prices');
  panel.dataset.ready='true';
  editorDirty=false;
  if(data.marketplaceEditing){
   editor=mountListingEditor(panel,data.item,{company,current:alive,settings:data.settings,capabilities:data.capabilities,onStockSaved:stockSaved});
   return;
  }
  const left=panel.querySelector('.product-workspace-table')?.scrollLeft||0;
  panel.innerHTML=productReadOnlyPrices(data);
  const table=panel.querySelector('.product-workspace-table');
  if(table)table.scrollLeft=left;
  const purchase=panel.querySelector('[data-product-purchase]');
  const stock=panel.querySelector('[data-product-stock]');
  if(stock)priceFields.push(mountProductStockField(stock,data.item,{company,current:alive,settings:data.settings,onSaved:stockSaved}));
  if(purchase)priceFields.push(mountProductPurchaseField(purchase,data.item,{company,current:alive,onSaved:()=>{changed=true;}}));
 }
 function disposePrices(){
  if(editor?.hasChanges())changed=true;
  editor?.dispose();editor=null;
  for(const field of priceFields)field.dispose?.();
  priceFields=[];
 }
 function paintListings(){
  const listings=views.get('listings');
  if(!listings)return;
  const filter=listings.querySelector('[data-card-listings-provider]')?.value??provider;
  const markup=data.capabilities.viewMarketplaceStocks?
   stockCardListings(data.item.marketplaceStocks||[],data.item.relatedMarketplaceStocks||[],filter,data.item.removed):'';
  if(markup===listingMarkup)return;
  const table=listings.querySelector('.product-workspace-table');
  const left=table?.scrollLeft||0,top=table?.scrollTop||0;
  const listingDetails=()=>[...listings.querySelectorAll('details.marketplace-listing-content')];
  const detailKey=detail=>JSON.stringify([detail.closest('tr').dataset.cardListingProvider,detail.closest('td').firstChild.textContent]);
  const expanded=new Set(listingDetails().filter(detail=>detail.open).map(detailKey));
  listings.innerHTML=listingMarkup=markup;
  for(const detail of listingDetails())if(expanded.has(detailKey(detail)))detail.open=true;
  const next=listings.querySelector('.product-workspace-table');
  if(next){next.scrollLeft=left;next.scrollTop=top;}
  const select=listings.querySelector('[data-card-listings-provider]');
  select?.addEventListener('change',()=>{
   for(const row of listings.querySelectorAll('[data-card-listing-provider]')){
    row.hidden=select.value!==''&&row.dataset.cardListingProvider!==select.value;
   }
  });
 }
 function mountTransfers(){
  const panel=views.get('transfers');
  transfers?.dispose();transfers=null;
  if(!data.marketplaceResults){panel.replaceChildren();return;}
  const update=data.marketplaceEditing?'<button type="button" class="btn primary" data-transfer-update>İlan stok ve fiyatlarını güncelle</button>':'';
  panel.innerHTML='<div class="stock-cards-sections">'+update+'<button type="button" class="btn" data-transfer-refresh>Yenile</button></div>'+transferContents;
  const edit=panel.querySelector('[data-transfer-update]');if(edit)edit.onclick=()=>select('prices',true);
  transfers=mountTransferStatus(buttons.find(button=>button.dataset.productTab==='transfers'),{
   company,card:data.item.key,current:alive,content:panel,onReview:()=>select('prices',true),
   visible:()=>trail.current()==='transfers'
  });
  if(trail.current()==='transfers')transfers.open();
 }
 const submitting=()=>editor?.submitting()||priceFields.some(field=>field.busy());
 const ready=()=>!data||(!submitting()&&!editor?.editing()&&!priceFields.some(field=>field.dirty())
  &&!dialog.querySelector('dialog[open],input:focus,select:focus,textarea:focus,[contenteditable="true"]:focus,[data-enabled-before-busy]'));
 function apply(response){
  const previous=data,screen=trail.current(),rebound=previous&&previous.item.key!==response.item.key;
  const reconfigure=rebound||previous?.marketplaceEditing!==response.marketplaceEditing
   ||JSON.stringify(previous?.capabilities)!==JSON.stringify(response.capabilities)||previous?.settings.mode!==response.settings.mode
   ||previous?.item.pending!==response.item.pending||previous?.item.removed!==response.item.removed;
  const top=panels.scrollTop,dialogTop=dialog.scrollTop;
  data=response;
  if(previous)listingStockChanged();
  paintListings();paintInformation();
  for(const button of buttons){
   const key=button.dataset.productTab;
   button.hidden=key==='history'&&!data.capabilities.viewMovements||key==='transfers'&&!data.marketplaceResults||key==='listings'&&!data.capabilities.viewMarketplaceStocks||key==='category'&&data.item.removed;
   button.disabled=false;
  }
  if(!previous||reconfigure||previous.marketplaceResults!==data.marketplaceResults)mountTransfers();
  else if(screen==='transfers')void transfers?.refresh();
  if(!previous){
   if(stockCard&&first==='information')stockMenu();
   else select(buttons.find(button=>button.dataset.productTab===first)?.hidden?'prices':first);
   return;
  }
  if(rebound||!data.capabilities.viewMovements){
   history?.dispose();history=null;
   views.get('history').replaceChildren();
  }
  if(screen==='history'&&data.capabilities.viewMovements){
   if(history)void history.refresh();
   else history=mountProductHistory(views.get('history'),{company,key:data.item.key,current:alive});
  }else historyDirty=true;
  const prices=views.get('prices');
  if(prices.dataset.ready){
   if(reconfigure||!editor){
    disposePrices();mountPrices();
   }else{
    // Update display values only. Editable controls keep their own versions and validation state.
    const summary=document.createElement('template');
    summary.innerHTML=productPriceSummary({...data,sharedSale:!data.item.removed});
    const values=summary.content.querySelectorAll('dd');
    prices.querySelectorAll('.listing-price-summary dd').forEach((cell,index)=>{
     if(values[index]&&!cell.querySelector('input,form'))cell.textContent=values[index].textContent;
    });
    editorDirty=screen!=='prices';
    if(!editorDirty)void editor.refresh();
   }
  }
  if(buttons.some(button=>button.dataset.productTab===screen&&button.hidden)){
   if(stockCard)stockMenu();else select('prices');
   return;
  }
  panels.scrollTop=top;dialog.scrollTop=dialogTop;
 }
 function fail(error){
  if(data){
   if([401,403,404].includes(error.status)){
    controller.abort();watcher.dispose();history?.dispose();transfers?.dispose();disposePrices();
    panels.inert=true;
    menu.hidden=true;
    identifiers?.remove();
    dialog.querySelector('.product-workspace-identity').innerHTML=contentError(error.message);
    panels.hidden=true;
   }
   return;
  }
  if(!listingEntry)dialog.removeAttribute('data-stock-page');
  const panel=views.get(first);panel.innerHTML=contentError(error.message);
  const retry=document.createElement('button');retry.type='button';retry.className='btn';retry.textContent='Yeniden dene';retry.onclick=()=>void watcher.refresh();panel.append(retry);
 }
 const watcher=watchProductReads({company,current:alive,ready,apply,fail,
  read:signal=>api('/inventory/product?'+new URLSearchParams({company,productKey:item.cardKey??item.key}),'GET',undefined,{signal})
 });
 dialog.addEventListener('omnigo-dialog-dismiss',back,{signal:controller.signal});
 dialog.addEventListener('close',()=>{
  controller.abort();watcher.dispose();history?.dispose();transfers?.dispose();disposePrices();onClose(changed);
 },{once:true});
 void watcher.refresh();return dialog;
}

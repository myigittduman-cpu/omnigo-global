import {api} from './api.js';
import {openManagementScreen} from './management-screen.js';
import {contentError} from './content-state.js';
import {productWorkspaceShell,productInformation,productReadOnlyPrices,productWorkspaceTabs,stockCardWorkspaceTabs,stockCardListings} from './product-workspace-view.js';
import {bindIdentifierCopy} from './product-identifiers.js';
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
 function stockSaved(stock){Object.assign(data.item,stock);changed=true;const total=panels.querySelector('[data-product-total]');if(total)total.textContent=(stock.totalQuantity==null?'—':stock.totalQuantity.toLocaleString('tr-TR'))+' adet';paintInformation();history?.dispose();history=null;}
 let data,active=first,editor,history,transfers,changed=false,priceFields=[];
 const menu=dialog.querySelector('.product-workspace-tabs');
 const heading=dialog.querySelector('#dialogTitle');
 let identifiers=null;
 function paintInformation(){
  identifiers?.remove();
  const information=views.get('information');
  information.innerHTML=productInformation(data);
  identifiers=information.querySelector('.product-identifiers');
 }
 function stockMenu(focus=false){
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
  dialog.querySelector('.management-screen-back').addEventListener('click',event=>{
   if(dialog.dataset.stockPage!=='detail')return;
   if(listingEntry&&active!=='media')return;
   event.preventDefault();event.stopImmediatePropagation();
   if(listingEntry)select('configuration',true);
   else stockMenu(true);
  },true);
 }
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
  if(views.has(active))views.get(active).dataset.scroll=String(position);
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
  if(key==='prices'&&!views.get(key).dataset.ready){
   const panel=views.get(key);panel.dataset.ready='true';
   if(data.marketplaceEditing)editor=mountListingEditor(panel,data.item,{company,current:alive,settings:data.settings,capabilities:data.capabilities,onStockSaved:stockSaved});
   else{
    panel.innerHTML=productReadOnlyPrices(data);
    const purchase=panel.querySelector('[data-product-purchase]');
    const options={company,current:alive,onSaved:()=>{changed=true;}};
    const stock=panel.querySelector('[data-product-stock]');
    if(stock)priceFields.push(mountProductStockField(stock,data.item,{company,current:alive,settings:data.settings,onSaved:stockSaved}));
    if(purchase)priceFields.push(mountProductPurchaseField(purchase,data.item,options));

   }
  }
  if(key==='history'&&!history)history=mountProductHistory(views.get(key),{company,key:data.item.key,current:alive});
  if(key==='media'&&!views.get(key).dataset.ready){
   const panel=views.get(key);panel.dataset.ready='true';
   void mountStockProductContent(panel,data.item,{company,current:alive,signal:controller.signal,
    onChanged:version=>updateProductContentVersion('configuration',version),
    continueListing:newProduct?()=>select('configuration',true):null});
  }
  if(key==='configuration'&&!views.get(key).dataset.ready){
   const panel=views.get(key);
   panel.dataset.ready='true';
   void mountInventoryProductConfiguration(panel,data.item,{company,current:alive,signal:controller.signal,onSaved:(version,images)=>updateProductContentVersion('media',version,images),newProduct,openContent:()=>select('media',true),listingPrefill:targeted?listingPrefill:null});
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
 dialog.addEventListener('omnigo-dialog-dismiss',event=>{
  if(editor?.submitting()||priceFields.some(field=>field.busy()))event.preventDefault();
 });
 dialog.addEventListener('close',()=>{controller.abort();history?.dispose();transfers?.dispose();editor?.dispose();priceFields.forEach(field=>field.dispose?.());onClose(changed||editor?.hasChanges?.()===true);},{once:true});
 async function load(){
  try{
   const response=await api('/inventory/product?'+new URLSearchParams({company,productKey:item.cardKey??item.key}),'GET',undefined,{signal:controller.signal});
   if(!alive())return;
   data=response;paintInformation();
   if(stockCard&&data.capabilities.viewMarketplaceStocks){
    const listings=views.get('listings');
    listings.innerHTML=stockCardListings(data.item.marketplaceStocks||[],data.item.relatedMarketplaceStocks||[],provider,data.item.removed);
    const filter=listings.querySelector('[data-card-listings-provider]');
    filter?.addEventListener('change',()=>{
     for(const row of listings.querySelectorAll('[data-card-listing-provider]')){
      row.hidden=filter.value!==''&&row.dataset.cardListingProvider!==filter.value;
     }
    });
   }
   for(const button of buttons){
    const key=button.dataset.productTab;
    button.hidden=key==='history'&&!data.capabilities.viewMovements||key==='transfers'&&!data.marketplaceResults||key==='listings'&&!data.capabilities.viewMarketplaceStocks||key==='category'&&data.item.removed;
    button.disabled=false;
   }
   if(data.marketplaceResults){
    const panel=views.get('transfers');
    const update=data.marketplaceEditing?'<button type="button" class="btn primary" data-transfer-update>İlan stok ve fiyatlarını güncelle</button>':'';
    panel.innerHTML='<div class="stock-cards-sections">'+update+'<button type="button" class="btn" data-transfer-refresh>Yenile</button></div>'+transferContents;
    const edit=panel.querySelector('[data-transfer-update]');if(edit)edit.onclick=()=>select('prices',true);
    transfers=mountTransferStatus(buttons.find(button=>button.dataset.productTab==='transfers'),{
     company,card:data.item.key,current:alive,content:panel,onReview:()=>select('prices',true),
     visible:()=>active==='transfers'&&(!stockCard||dialog.dataset.stockPage==='detail')
    });
   }
   if(stockCard&&first==='information')stockMenu();
   else select(buttons.find(button=>button.dataset.productTab===first)?.hidden?'prices':first);
  }catch(error){
   if(!alive())return;
   if(!listingEntry)dialog.removeAttribute('data-stock-page');
   const panel=views.get(first);panel.innerHTML=contentError(error.message);
   const retry=document.createElement('button');retry.type='button';retry.className='btn';retry.textContent='Yeniden dene';retry.onclick=()=>void load();panel.append(retry);
  }
 }
 void load();return dialog;
}

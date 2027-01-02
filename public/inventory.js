import {usesVizyonaInventory} from './customer-workspace-standard.js';
import {inventoryCapabilities,inventoryProductWorkflow} from './inventory-capabilities.js';
import {openProductWorkspace} from './product-workspace.js';
import {openProductIdentifiers} from './product-identifiers.js';
import {openMarketplaceStock} from './inventory-marketplace-stock.js';
import {defaultInventorySort,inventorySortName} from './inventory-sorting.js';
import {defaultInventoryFilter} from './inventory-list-defaults.js';
import {takeNavigationRead} from './navigation-prefetch.js';
import {latestPageRead} from './latest-page-read.js';
import {paintContent} from './content-paint.js';
import {loadingState,contentError} from './content-state.js';
import {pageSnapshot,watchStockTable} from './workspace-page-cache.js';
import {inventoryPageSize} from './inventory-pagination.js';
import {scrollInventoryTable} from './inventory-page-scroll.js';
import {inventoryStockForm,stockPreview,parseStockAmount} from './inventory-stock-form.js';
import {storeSaleCommand,waitForStockRead} from './stock-request-recovery.js';
import {openInventoryHistory} from './inventory-history.js';
import {bindLiveSearch} from './live-search.js';
import {openInventorySalesDetails} from './inventory-sales-details.js';
import {inventoryRetryVisible,inventoryErrorSources} from './inventory-retry-state.js';
import {api} from './api.js';
import {esc,openDialog,toast} from './ui.js';
import {displayMoneyAmount,parseMoneyAmount} from './money-value.js';
import {showFeedback} from './save-feedback.js';
import {t} from './i18n.js';
import {workspaceToken,sameWorkspace} from './workspace-context.js';
import {markPageUpdated} from './page-refresh.js';
import {openMarketplaceStockDetails} from './inventory-stock-details.js';
import {usesStoreOverview} from './customer-workspace-standard.js';
import {stockCardsView,stockSectionTitles} from './stock-cards-view.js';
import {openStockCategory} from './stock-category-editor.js';
import {openStockChannelTemplates} from './stock-channel-templates.js';
import {openSupplierXmlPreview} from './stock-supplier-xml.js';
import {depotEditLabel,inventoryView} from './inventory-view.js';
import {openManualProduct,openProductMatching} from './inventory-manual.js';
import {openListingSale} from './listing-sale.js';
import {openMarketplaceStatus} from './marketplace-status.js';
import {openStockListingProductPicker} from './stock-listing-product-picker.js';
import {openInventoryImage} from './inventory-images.js';
import {openInventoryPurchasePrice} from './inventory-purchase-price.js';
import {openInventoryChannelPrice} from './inventory-channel-price.js';
import {canRefreshInventory,inventoryRefreshDelay} from './inventory-refresh-policy.js';
import {openInventoryImportReport} from './inventory-import-report.js';
import {mountInventoryImportHeading,openInventoryImportDashboard} from './inventory-import-dashboard.js';
for(const file of ['inventory.css','inventory-mobile.css','marketplace-status.css']){const style=document.createElement('link');style.rel='stylesheet';style.href=new URL(file,import.meta.url).href;document.head.append(style);}
let depotSheet;
function loadDepotSheet(){
 if(!depotSheet)depotSheet=new Promise(resolve=>{
  const style=document.createElement('link');
  style.rel='stylesheet';style.href=new URL('fiesta-stock.css',import.meta.url).href;
  style.onload=()=>resolve(true);
  style.onerror=()=>{depotSheet=null;resolve(false);};
  document.head.append(style);
 });
 return depotSheet;
}
export const inventoryContent=(view='inventory')=>view==='stockCards'
 ?'<section data-inventory data-stock-cards-workspace aria-label="Stok Yönetimi"></section>'
 :'<section data-inventory aria-label="Stok Kartları"></section>';
export function bindInventory(app,state,{openSection}={}){
 const root=app.querySelector('[data-inventory]');if(!root)return;
 const view=state.view,storeOverview=view==='inventory'&&usesStoreOverview(state),direct=view==='inventory'&&usesVizyonaInventory(state),stockCards=view==='stockCards'||storeOverview||direct;
 const token=workspaceToken(state),current=()=>root.isConnected&&app.contains(root)&&sameWorkspace(state,token)&&state.view===view;
 const storeOperator=storeOverview&&state.data.workspaceAccess.storeOperator===true;
 const model={storeOverview,storeOperator,admin:state.user.role==='admin'||storeOperator,layout:state.data?.inventoryLayout,query:'',section:stockCards?'menu':'cards',filter:defaultInventoryFilter,provider:'',category:'',sort:defaultInventorySort,page:0,pageSize:10,data:null,error:'',busy:false,selected:new Set()};
 const reads=latestPageRead(model,current);
 const fiestaEditor=()=>Number(token.company)===4&&state.user?.role==='admin'&&!state.demo;
 model.fiestaEditor=fiestaEditor();
 let depotStyleReady;
 if(Number(token.company)===4)void loadDepotSheet().then(loaded=>{
  depotStyleReady=loaded;
  if(current()&&model.data?.parasut?.stats?.depotCount)paint();
 });
 model.desktopCategories=[1,4].includes(Number(token.company));
 root.addEventListener('input',event=>{
  if(!event.target.matches('[data-category-search]'))return;
  model.categorySearch=event.target.value;
  const query=model.categorySearch.trim().toLocaleLowerCase('tr');
  for(const row of root.querySelectorAll('[data-category-path]')){
   row.hidden=!row.dataset.categoryPath.toLocaleLowerCase('tr').includes(query);
  }
 });
 let importDashboard=null;
 const snapshot=pageSnapshot(state,view,["data","section","query","filter","provider","category","stockCategory","stockCategoryLabel","sort","page","pageSize"]);snapshot.restore(model);
 if(direct&&!['cards','categories'].includes(model.section))model.section='cards';
 if(stockCards&&model.section!=='menu'&&!Object.hasOwn(stockSectionTitles,model.section))model.section='menu';
 if(model.filter!==defaultInventoryFilter){model.filter=defaultInventoryFilter;model.data=null;model.page=0;}
 const endpoint=path=>'/inventory'+path+(path.includes('?')?'&':'?')+new URLSearchParams({company:token.company});
 const categoryState={};
 const categoryRead=stockCards?latestPageRead(categoryState,current):null;
 const categorySnapshot=stockCards?pageSnapshot(state,view,[]):null;
 async function readWarehouseReference(){
  if(!stockCards||!model.admin||model.storeOperator||!model.desktopCategories||model.warehouseReference!==undefined||model.warehouseLoading)return;
  model.warehouseLoading=true;
  try{const data=await api(endpoint('/warehouse-reference'));if(current()){model.warehouseReference=data.reference;model.warehouseError='';}}
  catch(error){if(current())model.warehouseError=error.message;}
  finally{model.warehouseLoading=false;if(current()&&model.section==='settings')paint();}
 }
 const listParams=()=>new URLSearchParams({query:model.query,page:model.page,pageSize:model.pageSize,filter:model.filter,provider:model.provider,category:model.category,sort:inventorySortName(model.sort),...(stockCards&&model.stockCategory?{stockCategory:model.stockCategory}:{})});
 const search=bindLiveSearch(root,{formSelector:'[data-inventory-search]',fieldName:'query',current,isBusy:()=>model.busy});
 const importHeading=mountInventoryImportHeading(root,{admin:model.admin&&!storeOperator,onOpen:()=>{if(!model.admin||!current())return;void openInventoryImportDashboard({state,token,current,getData:()=>model.data,read:signal=>api(endpoint('?'+listParams()),'GET',undefined,{signal}),onData:data=>{if(current()&&model.data){model.data.connectionImports=data?.connectionImports||[];model.data.metadata=data?.metadata;for(const key of ['progress','initialImport'])if(data?.[key]!==undefined)model.data[key]=data[key];snapshot.save(model);paint();}}}).then(controller=>{importDashboard?.dispose();importDashboard=controller;});}});
 const permissions=()=>inventoryCapabilities(state,model.data?.capabilities);
 let productDialog=null;
 function openEnteredProduct(item,{initialTab,newProduct=false,onReturn}){
  productDialog=openProductWorkspace(item,{company:token.company,current,stockCard:true,newProduct,initialTab,onReturn,
   onClose:changed=>{productDialog=null;if(changed&&current())void refresh({quiet:true});}});
 }
 function openProduct(target){
  if(!current()||model.busy||productDialog?.open)return;
  const item=model.data?.items.find(row=>row.key===target.dataset.productOpen);if(!item)return;
  if(!model.admin&&(!permissions().viewMarketplaceStocks||!Array.isArray(item.marketplaceIdentifiers)||!item.marketplaceIdentifiers.length))return;
  const draft=priceForm();if(draft?.canLeaveInlineEdit?.()===false)return;draft?.closeInlineEdit?.();
  if(!model.admin){
   productDialog=openProductIdentifiers(item,{company:token.company,current:()=>current()&&permissions().viewMarketplaceStocks,onClose:()=>{productDialog=null;}});
   return;
  }
  productDialog=openProductWorkspace(item,{company:token.company,current,stockCard:stockCards,provider:model.provider,
   showConfiguration:!inventoryProductWorkflow(model),initialTab:stockCards?(model.provider?'listings':'information'):'prices',
   onClose:changed=>{productDialog=null;if(changed&&current())void refresh({quiet:true});}});
 }
 root.addEventListener('click',event=>{
  if(event.target.closest('button,a,input,select,textarea,[contenteditable="true"]')||window.getSelection()?.isCollapsed===false)return;
  const cell=event.target.closest('.inventory-product-cell[data-product-open]');
  if(cell)openProduct(cell);
 });
 root.addEventListener('keydown',event=>{
  const actions=event.target.closest('[data-stock-card-actions][open]');
  if(event.key==='Escape'&&actions){
   event.preventDefault();event.stopPropagation();
   actions.open=false;actions.querySelector('summary').focus({preventScroll:true});
  }
 });
 const priceForm=()=>root.querySelector('[data-purchase-price-form]');
 function protectPriceDraft(event){
  const form=priceForm();
  if(!form||form.contains(event.target)||!event.target.closest('button,input,select,[data-inventory-search]'))return;
  if(form.canLeaveInlineEdit())form.closeInlineEdit();
  else{event.preventDefault();event.stopImmediatePropagation();}
 }
 for(const type of ['click','submit','change'])root.addEventListener(type,protectPriceDraft,true);
 const paint=()=>{
  if(!current())return;
  model.layout=state.data?.inventoryLayout;
  model.capabilities=permissions();
  setHeading();
  if(Number(token.company)===4&&model.section==='cards'&&model.data?.parasut?.stats?.depotCount&&!depotStyleReady){
   paintContent(root,depotStyleReady===false?contentError('Stok görünümü yüklenemedi. Sayfayı yenileyin.'):loadingState('Stok görünümü hazırlanıyor…'));
   return;
  }
  const restoreImportFocus=document.activeElement?.hasAttribute('data-inventory-import-dashboard');
  if(!priceForm())search.paint(()=>{paintContent(root,stockCards?stockCardsView(model):inventoryView(model,{actionMenu:true}));});
  importHeading.paint(model.data,restoreImportFocus);
 };
 const titles=root.closest('main')?.querySelector('.page-heading h1');
 const homeTitle=titles?.innerHTML;
 const backStack=[];
 const remember=(resume=null)=>{
  backStack.push({section:model.section,app:app.scrollTop,page:window.scrollY,resume});
 };
 const setHeading=()=>{
  if(!stockCards||!titles||titles.dataset.stockSection===model.section)return;
  titles.dataset.stockSection=model.section;
  if(model.section==='menu')titles.innerHTML=homeTitle;
  else titles.textContent=t(stockSectionTitles[model.section]);
 };
 function showSection(section,{resume=null,filters=null}={}){
  if(!current()||(direct&&!['cards','categories'].includes(section))||!Object.hasOwn(stockSectionTitles,section))return;
  remember(resume);
  model.section=section;
  if(filters){
   Object.assign(model,{query:'',page:0,filter:defaultInventoryFilter,provider:'',category:'',stockCategory:'',stockCategoryLabel:''},filters);
   model.data=null;
  }
  snapshot.save(model);paint();
  app.scrollTop=0;window.scrollTo({top:0,behavior:'instant'});
  if(section==='categories')void refreshCategories();
  if(section==='settings')void readWarehouseReference();
  if(section!=='categories'&&(filters||!model.loading))void refresh({quiet:Boolean(model.data)});
 }
 if(stockCards)root.stockSectionBack=()=>{
  if(!current()||model.section==='menu')return false;
  const edit=priceForm();
  if(edit&&!edit.canLeaveInlineEdit())return true;
  edit?.closeInlineEdit();
  // Direct home links have no intermediate stock menu to return to.
  const parent=backStack.pop();
  if(!parent)return false;
  const origin=model.section;
  model.section=parent.section;
  model.selected.clear();
  snapshot.save(model);paint();
  if(model.section==='categories')void refreshCategories();
  const restore=()=>{
   if(!current()||model.section!==parent.section)return;
   app.scrollTop=parent.app;window.scrollTo({top:parent.page,behavior:'instant'});
   root.querySelector('[data-stock-cards-section="'+origin+'"]')?.focus({preventScroll:true});
   parent.resume?.();
  };
  requestAnimationFrame(restore);
  return true;
 };
 async function refreshCategories(){
  const request=categoryRead.begin();
  model.categoryError='';
  try{
   const result=await categorySnapshot.readCurrent(()=>Promise.all([
    api(endpoint('?filter=all&pageSize=10'),'GET',undefined,{signal:request.signal}),
    api(endpoint('/categories'),'GET',undefined,{signal:request.signal})
   ]),request.active);
   if(request.active()&&!categorySnapshot.stale()){
    const [automatic,managed]=result;
    model.categoryOptions=automatic.categories;model.managedCategories=managed.items;
    model.categoryChannels=managed.channels||[];
   }
  }catch(error){if(request.active()&&error.name!=='AbortError')model.categoryError=error.message;}
  finally{if(request.finish()&&model.section==='categories')paint();}
 }
 function applyStockCategory(category){
  showSection('cards',{filters:{stockCategory:category.id,stockCategoryLabel:category.path}});
 }
 function editStockCategory(category,categories){
  openStockCategory(category,categories,{endpoint,current,desktop:model.desktopCategories,channels:model.categoryChannels,onSaved:()=>void refreshCategories()});
 }
 async function refresh({scrollToTable=false,quiet=false}={}){
  if(!current()||model.busy)return false;
  let loaded=false;
  model.selected.clear();
  const request=reads.begin();model.error='';
  if(!quiet&&!scrollToTable)paint();
  if(scrollToTable)for(const region of root.querySelectorAll('.inventory-table-wrap,.inventory-pagination'))region.setAttribute('aria-busy','true');
  try{
   const path=endpoint('?'+listParams());
   const result=await snapshot.readCurrent(first=>(first&&!model.data&&takeNavigationRead(state,state.view,path))||api(path,'GET',undefined,{signal:request.signal}),request.active);
   if(request.active()&&!snapshot.stale()){
    model.data={...result,persistentError:inventoryRetryVisible(token.company,inventoryErrorSources(result))};
    model.page=result.page;model.pageSize=inventoryPageSize(result.pageSize);
    markPageUpdated();snapshot.save(model);loaded=true;
   }
  }catch(error){
   if(request.active()&&error.name!=='AbortError'){
    model.error=error.message;
    if(scrollToTable&&model.data){model.page=model.data.page;model.pageSize=inventoryPageSize(model.data.pageSize);}
   }
  }finally{
   if(request.finish()){
    paint();
    for(const region of root.querySelectorAll('.inventory-table-wrap,.inventory-pagination'))region.setAttribute('aria-busy','false');
    if(loaded&&scrollToTable)scrollInventoryTable(root);
   }
  }
  return loaded;
 }
 root.addEventListener('submit',event=>{if(!event.target.matches('[data-inventory-search]'))return;event.preventDefault();model.query=event.target.elements.query.value;model.filter=event.target.elements.filter.value;model.provider=event.target.elements.provider.value;model.category=event.target.elements.category.value;model.sort=inventorySortName(event.target.elements.sort.value);model.page=0;void refresh();});
 root.addEventListener('change',event=>{
  const input=event.target;
  if(input.matches('[data-stock-select],[data-stock-select-page]')){
   if(!model.admin||model.busy)return;
   const keys=input.hasAttribute('data-stock-select-page')?model.data.items.filter(x=>!x.pending).map(x=>x.key):[input.dataset.stockSelect];
   for(const key of keys)input.checked?model.selected.add(key):model.selected.delete(key);
   paint();return;
  }
  if(input.matches('[data-inventory-page-size]')){
   if(model.busy)return;
   model.pageSize=inventoryPageSize(input.value);model.page=0;
   void refresh({scrollToTable:true});return;
  }
  if(!input.form?.matches('[data-inventory-search]')||!['filter','provider','category','sort'].includes(input.name))return;model[input.name]=input.value;model.page=0;void refresh();
 });
 root.addEventListener('click',event=>{const button=event.target.closest('button');if(!button)return;
  const actions=button.closest('[data-stock-card-actions][open]');
  if(actions){
   actions.open=false;actions.querySelector('summary').focus({preventScroll:true});
  }
  const popover=button.closest('[data-stock-card-actions-popover]');
  if(popover){
   popover.hidePopover();
   popover.previousElementSibling.focus({preventScroll:true});
  }
  if(stockCards&&button.dataset.stockCardsSection){
   const section=button.dataset.stockCardsSection;
   if(openSection&&Object.hasOwn(stockSectionTitles,section)&&(!direct||['cards','categories'].includes(section))){
    void openSection({section,stockCategory:'',stockCategoryLabel:''});return;
   }
   showSection(section,{filters:section==='cards'&&model.stockCategory?{}:null});
   return;
  }
  if(stockCards&&model.admin&&model.data?.countListEnabled&&button.hasAttribute('data-count-list')){
   void import('./inventory-count-list.js').then(({openCountList})=>{
    if(current())openCountList({endpoint,current});
   }).catch(error=>{if(current())toast(error.message);});return;
  }
  if(stockCards&&model.admin&&button.hasAttribute('data-purchase-price-import')){
   void import('./purchase-price-import.js').then(({openPurchasePriceImport})=>{
    if(current())return openPurchasePriceImport({company:token.company,current,onApplied:()=>{void refresh({quiet:true});}});
   }).catch(error=>toast(error.message));return;
  }
  if(stockCards&&button.hasAttribute('data-stock-cards-category')){
   showSection('cards',{filters:{category:button.dataset.stockCardsCategory}});return;
  }
  if(stockCards&&model.admin&&button.hasAttribute('data-stock-category-edit')){
   const id=button.dataset.stockCategoryEdit;
   void (async()=>{
    if(!model.managedCategories){
     button.disabled=true;
     await refreshCategories();
     button.disabled=false;
     if(!current())return;
     if(model.categoryError){toast(model.categoryError);return;}
     if(!model.managedCategories)return;
    }
    const categories=model.managedCategories,category=id?categories.find(item=>item.id===id):{};
    if(category&&current())editStockCategory(category,categories);
   })();
   return;
  }
  if(stockCards&&model.admin&&button.hasAttribute('data-stock-channel-template')){
   const category=model.managedCategories?.find(item=>item.id===button.dataset.stockChannelTemplate);
   if(category&&current())openStockChannelTemplates(category,{endpoint,current});
   return;
  }
  if(stockCards&&model.admin&&button.hasAttribute('data-supplier-xml-preview')&&current()){
   openSupplierXmlPreview({endpoint,current});return;
  }
  if(stockCards&&button.hasAttribute('data-stock-category-filter')){
   const category=model.managedCategories?.find(item=>item.id===button.dataset.stockCategoryFilter);
   if(category)applyStockCategory(category);
   return;
  }
  if(stockCards&&button.hasAttribute('data-stock-category-clear')){
   model.stockCategory='';model.page=0;void refresh();return;
  }
  if(button.hasAttribute('data-product-open')){openProduct(button);return;}
  if(button.hasAttribute('data-inventory-import-report')){if(!model.admin||!current())return;const run=model.data?.connectionImports?.find(item=>String(item.runId)===button.dataset.inventoryImportReport);if(run)void openInventoryImportReport(run,state,token);return;}
  if(button.hasAttribute('data-stock-history-all')){if(!permissions().viewMovements)return;openInventoryHistory({company:token.company,endpoint,current});return;}
  if(button.hasAttribute('data-stock-bulk')){void visibility(model.data.items.filter(x=>model.selected.has(x.key)),model.filter==='removed'?'restore':'remove');return;}
  if(button.hasAttribute('data-inventory-start')){void start();return;}
  if(stockCards&&button.hasAttribute('data-marketplace-status')){
   const allowed=()=>current()&&(model.admin||storeOverview)&&permissions().viewMarketplaceStocks;
   if(!model.busy&&allowed()){
    const create=(item,listingPrefill,done)=>{
     productDialog=openProductWorkspace({...item,title:item.name},{company:token.company,current:allowed,
      stockCard:true,initialTab:'configuration',listingPrefill,onClose:changed=>{
       productDialog=null;
       done(changed);
       if(changed&&current())void refresh({quiet:true});
      }});
    };
    openMarketplaceStatus({endpoint,company:token.company,current:allowed,onCreate:inventoryProductWorkflow(model)?create:null});
   }
   return;
  }
  if(stockCards&&button.hasAttribute('data-listing-sale')){
   if(inventoryProductWorkflow(model)&&!model.busy&&current())openListingSale({company:token.company,endpoint,current,refresh});
   return;
  }
  if(stockCards&&button.hasAttribute('data-stock-listing-create')){
   if(inventoryProductWorkflow(model)&&!model.busy&&current()){
    openStockListingProductPicker({company:token.company,endpoint,current,onSelect:(item,restore)=>openEnteredProduct(item,{
     initialTab:'configuration',onReturn:()=>{if(current()&&inventoryProductWorkflow(model))restore();}
    })});
   }
   return;
  }
  if(button.hasAttribute('data-manual-add')){
   const detailed=inventoryProductWorkflow(model);
   const settings=model.data?.settings??model.layout?.settings;
   if(!model.admin||!settings||(!detailed&&!model.data)||model.busy||!current())return;
   const quickCard=button.dataset.manualAdd==='card',newProductWorkflow=!quickCard&&detailed;
   openManualProduct({endpoint,current,refresh,quickCard,newProductWorkflow,
    marketplaceStockOnly:settings.marketplaceStockReadOnly===true,
    onOpen:(item,{newProduct})=>openEnteredProduct(item,{newProduct,initialTab:newProduct?'media':'information'}),
    providers:model.data?.providers,online:settings.mode!=='store',horoz:settings.mode==='horoz'});
   return;
  }
  if(button.hasAttribute('data-pending-product')){const pending=model.data?.pendingProducts?.find(x=>x.key===button.dataset.pendingProduct);if(pending){model.query=pending.sku||pending.title;model.filter='all';model.provider='';model.category='';model.page=0;void refresh();}return;}
  if(button.hasAttribute('data-inventory-page')){if(model.busy||button.disabled)return;model.page=Number(button.dataset.inventoryPage);void refresh({scrollToTable:true});return;}
  if(button.hasAttribute('data-depot-edit')){
   const item=model.data?.items.find(row=>row.key===button.dataset.depotKey);
   const field=button.dataset.depotEdit;
   const channel=field==='channel'?item?.channelPrices?.find(row=>row.provider===button.dataset.depotProvider):null;
   const label=depotEditLabel(model,item,field,channel);
   if(label&&current()&&fiestaEditor()&&!model.busy&&!model.loading)editDepotField(item,field,label,channel);
   return;
  }
  const key=button.dataset.channelPrice||button.dataset.marketplaceStock||button.dataset.purchasePrice||button.dataset.stockSales||button.dataset.stockSources||button.dataset.stockImage||button.dataset.stockRemove||button.dataset.stockRestore||button.dataset.storeSale||button.dataset.stockHistory||button.dataset.stockMatching,item=model.data?.items.find(x=>x.key===key);if(!item)return;
  if(button.hasAttribute('data-channel-price')){if(current()&&model.data?.channelPricePreview&&permissions().editPurchasePrice&&!item.removed)void openInventoryChannelPrice(item,{endpoint,current});return;}
  if(button.hasAttribute('data-marketplace-stock')){if(model.admin&&model.data?.marketplaceManagement)openMarketplaceStock(item,{endpoint,current,refresh});return;}
  if(button.hasAttribute('data-purchase-price')){
   const canEdit=()=>current()&&permissions().editPurchasePrice&&permissions().viewPurchasePrice&&!item.removed;
   if(!canEdit()||model.busy||priceForm())return;
   reads.cancel();
   openInventoryPurchasePrice(item,{button,endpoint,current,refresh,canEdit,
    onSaved:result=>{
     Object.assign(item,result);
     snapshot.save(model);paint();void refresh({quiet:true});
    },
    onClose:()=>{paint();void refresh({quiet:true});}
   });
   return;
  }
  if(button.hasAttribute('data-stock-sales')){if(!permissions().viewSales)return;openInventorySalesDetails(item);return;}
  if(button.hasAttribute('data-stock-sources')){if(!permissions().viewMarketplaceStocks)return;openMarketplaceStockDetails(item);return;}
  if(button.hasAttribute('data-stock-image')){openInventoryImage(item,{admin:model.admin,endpoint,current,refresh});return;}
  if(button.hasAttribute('data-stock-remove')||button.hasAttribute('data-stock-restore')){void visibility(item,button.hasAttribute('data-stock-restore')?'restore':'remove');return;}
  if(button.hasAttribute('data-store-sale'))recordSale(item);
  else if(button.hasAttribute('data-stock-matching')){
   const canSuggest=provider=>current()&&item.manual&&!item.removed&&!direct&&!state.demo&&
    (state.user.role==='admin'||(usesStoreOverview(state)&&state.data.workspaceAccess.storeOperator===true))&&
    permissions().viewMarketplaceStocks&&state.data?.inventoryLayout?.marketplaceChannels?.includes(provider)===true;
   openProductMatching(item,{endpoint,current,refresh,providers:model.data.providers,canSuggest});
  }else if(permissions().viewMovements)openInventoryHistory({company:token.company,item,endpoint,current});
 });
 function editDepotField(item,field,label,channel){
  const web=field==='web',stock=field==='quantity';
  const price=web?item.webPrice:channel;
  const initial=price?displayMoneyAmount(price.priceCents):String(item[field]??'').replace(/\.(\d{2})0+$/,',$1').replace('.',',');
  const help=channel?'Fiyat isteği yalnızca seçtiğiniz pazaryeri için kuyruğa alınır. Genel satış fiyatı değişmez.':
   web?'Otomatik web fiyatı, KDV dâhil alış fiyatının 2,5 katıdır. Özel fiyat girerseniz yalnızca Fiesta Web’de geçerli olur.':
   stock?'Ana Depo’daki yeni toplam adedi girin. Rezervasyonlar ayrı izlenir.':
   field==='sale'?'Paraşüt’teki genel satış fiyatı değişir. Satış kanallarının özel fiyatları korunur.':'Paraşüt alış fiyatı değişir. Özel fiyatı olmayan web ürününde KDV dâhil alışın 2,5 katı uygulanır.';
  const dialog=openDialog(label,`<form class="form-grid" data-depot-form>
   <strong>${esc(item.sku)} · ${esc(item.title)}</strong>
   <label>${esc(label)}${stock?'':' (₺)'}<input name="amount" type="text" inputmode="${stock?'numeric':'decimal'}" autocomplete="off" value="${esc(initial)}" aria-describedby="depotHelp depotError" required></label>
   <div class="form-help" id="depotHelp">${help}</div>
   <div class="form-error" id="depotError" role="alert"></div>
   <button class="btn primary" type="submit">${channel?'Fiyatı kuyruğa al':'Kaydet'}</button>
   ${price?.override===true?'<button class="btn secondary" type="submit" data-reset-price formnovalidate>'+(web?'Otomatik web fiyatını kullan':'Genel satış fiyatını kullan')+'</button>':''}
  </form>`);
  const form=dialog.querySelector('[data-depot-form]'),input=form.elements.amount,error=form.querySelector('.form-error');
  const active=()=>current()&&dialog.open&&dialog.contains(form);
  input.focus({preventScroll:true});input.select();
  form.onsubmit=async event=>{
   event.preventDefault();
   if(model.busy||!active())return false;
   if(!fiestaEditor()||!model.data?.items.includes(item)||!depotEditLabel(model,item,field,channel)){
    error.textContent='Kart veya yetki değişti. Listeyi yenileyin.';return false;
   }
   const reset=price?.override===true&&event.submitter?.hasAttribute('data-reset-price');
   model.busy=true;
   try{
    const amount=reset?null:stock?parseStockAmount(input.value):parseMoneyAmount(input.value);
    if(stock&&(amount<0||amount>9999999))throw new Error('Adet 0 ile 9.999.999 arasında olmalı.');
    if(!stock&&!reset&&(amount<=0||amount>(price?999999999:999999900)))throw new Error('Fiyat izin verilen aralığın dışında.');
    if(channel?.provider==='pttavm'&&!reset&&amount<=100)throw new Error('PTT AVM satış fiyatı 1 TL’den büyük olmalı.');
    const payload=channel?{key:item.key,provider:channel.provider,revision:channel.revision,priceCents:amount}:
     web?{key:item.key,version:item.webPrice.version,priceCents:amount}:
     {key:item.key,revision:item.mainEdit.revision,field,value:stock?amount:amount/100};
    for(const control of form.elements)control.disabled=true;
    form.setAttribute('aria-busy','true');
    const result=await api(endpoint('/website-price'),'POST',payload);
    if(!active())return false;
    if(channel){
     if(result?.queued!==true)throw new Error('Fiyat isteğinin kuyruğa alındığı doğrulanamadı. Kanal durumunu kontrol edin.');
     channel.editable=false;channel.status='Kuyrukta';
    }else if(result?.verified!==true)throw new Error('Kayıt doğrulanamadı. Güncel bilgileri kontrol edin.');
    dialog.close();
   }catch(failure){
    if(active())error.textContent=failure.message;
    return false;
   }finally{
    model.busy=false;
    form.removeAttribute('aria-busy');
    for(const control of form.elements)control.disabled=false;
   }
   const loaded=await refresh({quiet:true});
   if(current()){
    if(channel)showFeedback(channel.label+' fiyat isteği kuyruğa alındı.'+(loaded?'':' Liste yenilenemedi.'),{kind:'pending'});
    else if(!loaded)showFeedback('Kayıt doğrulandı. Liste yenilenemedi. Güncel bilgileri kontrol edin.',{kind:'pending'});
    else if(web)showFeedback('Fiesta Web fiyatı doğrulandı.',{kind:'success',force:true});
    else showFeedback('Paraşüt kaydı doğrulandı. Eşitleme bekleniyor.',{kind:'pending'});
   }
   return true;
  };
 }
 async function visibility(selection,action){
  const items=Array.isArray(selection)?selection:[selection];
  if(model.busy||!current()||!model.admin||!items.length)return;reads.cancel();model.busy=true;model.error='';paint();
  try{await api(endpoint('/visibility'),'POST',{products:items.map(x=>({productKey:x.key,version:x.version})),action});}catch(error){model.error=error.message;}finally{model.busy=false;paint();}
  if(!model.error)await refresh();
 }
 async function start(){
  if(!current()||model.busy||!model.data?.activation?.canStart)return;
  const activation=model.data.activation;
  reads.cancel();model.busy=true;model.error='';paint();
  try{
   const result=await api(endpoint('/start'),'POST',{profileVersion:activation.profileVersion});
   if(!current())return;
   if(!result.marketplaceActive)throw new Error(t('Canlı stok aktarımı başlatılamadı.'));
   showFeedback(t(activation.marketplaceActive?'Stok aktarımı için yeniden kontrol istendi.':'Canlı stok aktarımı başlatıldı.'),{kind:'pending'});
  }catch(error){if(current()&&!error.cancelled){model.error=error.message;showFeedback(error.message,{kind:'error'});}}
  finally{model.busy=false;paint();}
  if(!model.error)await refresh();
 }
 // A form is bound to the tenant captured when it was opened; navigation cannot reassign its writes.
 function recordSale(item){
  const storeSale=true;
  if(!permissions().recordStoreSale)return;
  const horoz=model.data.settings.mode==='horoz';
  const title='Mağaza satışı kaydet';
  const dialog=openDialog(title,inventoryStockForm(item,storeSale,{horoz,canReturn:model.admin}),{className:'inventory-dialog'});
  const form=dialog.querySelector('[data-stock-form]'),message=form.querySelector('[data-stock-result]');
  const button=form.querySelector('[type=submit]'),error=form.querySelector('.form-error');
  const controller=new AbortController(),requestId=crypto.randomUUID(),{signal}=controller;
  const alive=()=>current()&&dialog.open&&dialog.contains(form)&&!signal.aborted;
  const command=storeSaleCommand({endpoint,requestId,alive,signal,
   checking:()=>{message.textContent='Stok hareketi aynı işlem numarasıyla kontrol ediliyor…';}
  });
  let busy=false,failed=false;
  dialog.addEventListener('close',()=>controller.abort(),{once:true});
  form.noValidate=true;
  const preview=()=>{form.querySelector('[data-stock-preview]').textContent=stockPreview(item,form.elements.amount.value,storeSale,{horoz,mode:form.elements.mode.value});};
  form.elements.amount.oninput=preview;form.elements.mode.onchange=preview;
  form.onsubmit=async event=>{
   event.preventDefault();if(busy||failed||!alive())return false;
   busy=true;button.disabled=true;error.textContent='';message.textContent='';
   try{
    const amount=parseStockAmount(form.elements.amount.value,storeSale);
    form.elements.amount.disabled=form.elements.mode.disabled=true;
    let result=await command.send({productKey:item.key,requestId,version:item.version,mode:form.elements.mode.value,amount,...(horoz?{sourceVersion:item.sourceVersion}:{})});
    if(!alive())return false;
    for(let attempt=0;result.state==='pending'&&attempt<36;attempt++){
     message.textContent='Stok kaydı sıraya alındı. Sunucu kaydı tamamlayacak.';
     await waitForStockRead(750,signal);if(!alive())return false;
     result=await command.send();if(!alive())return false;
    }
    if(result.state==='done'){form.reset();dialog.close();toast('Bilgileriniz kaydedildi.');await refresh();return true;}
    failed=result.state==='failed';
    message.textContent=failed?(result.result?.error||'Stok kaydı tamamlanamadı. Güncel bilgileri kontrol edin.'):'İşlem sunucuda sürüyor. Tamamlandığında stok tablosuna yansıyacak.';
    await refresh();
   }catch(failure){
    if(alive()){message.textContent='';error.textContent=failure.message;}
   }finally{
    busy=false;
    if(alive()){
     button.disabled=failed;
     form.elements.amount.disabled=form.elements.mode.disabled=command.readOnly();
     if(command.readOnly()&&!failed)button.textContent='Kontrol et';
    }
   }
   return false;
  };
 }
 // Automatic refresh does not discard a search draft or an open count form.
 const readyToRefresh=()=>{
  if(model.section==='categories'&&categoryState.loading)return false;
  const actionsOpen=root.querySelector('[data-stock-card-actions][open],[data-product-info][open],[data-channel-prices][open]')||
    (globalThis.HTMLElement?.prototype.showPopover&&root.querySelector('[data-stock-card-actions-popover]:popover-open'));
  return !actionsOpen&&!priceForm()&&canRefreshInventory(model,{dialogOpen:!!document.querySelector('dialog[open]'),focusedTag:root.contains(document.activeElement)?document.activeElement.tagName:'',draftQuery:root.querySelector('[name=query]')?.value});
 };
 root.inventoryRefresh=()=>{
  if(!readyToRefresh())return;
  if(model.section==='categories')return categorySnapshot.stale()?refreshCategories():undefined;
  return refresh({quiet:true});
 };
 root.pageRefresh=async()=>{
  if(priceForm())throw new Error(t('Alış fiyatını kaydedin veya Vazgeç seçeneğini kullanın.'));
  if(model.busy)throw new Error(t('Devam eden stok işleminin tamamlanmasını bekleyin.'));
  if(stockCards&&model.section==='categories'){
   await refreshCategories();
   if(model.categoryError)throw new Error(model.categoryError);
   return true;
  }
  const loaded=await refresh();
  if(model.error)throw new Error(model.error);
  return loaded;
 };
 let timer;
 const schedule=()=>{timer=setTimeout(async()=>{if(!current())return;await root.inventoryRefresh();schedule();},inventoryRefreshDelay(model.data));};
 root.inventoryDispose=watchStockTable(root,token.company,{
  pending:()=>current()&&(model.section==='categories'?categorySnapshot:snapshot).stale(),ready:readyToRefresh,refresh:root.inventoryRefresh,
  dispose:()=>{clearTimeout(timer);reads.cancel();categoryRead?.cancel();search.dispose();importDashboard?.dispose();importHeading.dispose();}
 });
 schedule();
 if(model.section==='settings')void readWarehouseReference();
 if(stockCards&&model.section==='categories'){
  paint();
  void refreshCategories();
 }else if(model.section==='cards'||model.section==='menu'||!model.data){
  if(model.data)paint();
  void refresh({quiet:Boolean(model.data)});
 }else{
  paint();
 }
}

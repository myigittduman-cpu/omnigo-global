import {api} from './api.js';
import {readSearchFilters} from './search-input.js';
import {customerCan} from './customer-access.js';
import {html,t,text} from './i18n.js';
import {workspaceToken,sameWorkspace} from './workspace-context.js';
import {loadingState,contentError} from './content-state.js';
import {latestPageRead} from './latest-page-read.js';
import {takeNavigationRead} from './navigation-prefetch.js';
import {paintContent} from './content-paint.js';
import {pageSnapshot,watchStockTable} from './workspace-page-cache.js';
import {scrollTableStart} from './table-page-scroll.js';
import {markPageUpdated} from './page-refresh.js';
import {downloadStatus,prepareReportSave,saveReportFile} from './report-download.js';
import {fileCenterRecorder,archiveUpdateEvent,downloadArchivedFile,readArchivedFile} from './file-center-archive.js';
import {fileCenterProducts,fileCenterArchive} from './file-center-view.js';
import {bindFileCenterSelection} from './file-center-selection.js';
import {confirmAction} from './action-confirmation.js';
import {shareFileCenterProducts} from './file-center-share.js';
import {documentOutputActions} from './document-output-actions.js';
import {openPreparedPdfShare} from './upcoming-payment-share.js';
import {openDocumentPrint} from './document-print.js';
import {now} from './ui.js';
import {inventorySortOptions} from './inventory-sorting.js';
import {fileCenterPdfFilename,fileCenterStockFilename} from './file-center-export-name.js';
import {workspaceExportCompany} from './workspace-export-company.js';
import {copyTableText} from './table-copy-button.js';
import {openProductIdentifiers} from './product-identifiers.js';
import {mountFileCenterTransfer,transferBadge} from './transfer-status.js';

if(typeof document!=='undefined'){
 const style=document.createElement('link');
 style.rel='stylesheet';style.href='/file-center.css';
 document.head.append(style);
}

const availabilityOptions={stocked:'Stoklu ve satışa açık',other:'Diğer ürünler',all:'Tüm ürünler'};
const availabilityValue=value=>Object.hasOwn(availabilityOptions,value)?value:'stocked';

export function fileCenterListPath(company,{fileCenterTab,page,pageSize,query,brand,sort,filter}){
 const filters=fileCenterTab==='products'?{query,brand,sort,availability:availabilityValue(filter)}:{};
 return '/file-center/'+fileCenterTab+'?'+new URLSearchParams({company,page,...(pageSize&&pageSize!==10?{pageSize}:{}),...filters});
}

/** Keep the visible pager usable during reads without allowing actions on the previous rows. */
export function fileCenterPageReads(model,current,company,shopify=false){
 const reads=latestPageRead(model,current);
 let displayed=model.data,pendingPath;
 return {
  begin(){
   const path=fileCenterListPath(company,model)+(shopify?'&scope=shopify':'');
   if(model.loading&&pendingPath===path)return null;
   pendingPath=path;
   return {...reads.begin(),path};
  },
  move(page){
   if(!displayed||model.busy||!Number.isSafeInteger(page)||page<0||page===model.page)return false;
   model.page=page;
   model.data=null;
   return true;
  },
  reset(){displayed=model.data=null;},
  show(data){
   displayed=model.data=data;
   model.page=data.page;
  },
  restore(){
   if(!displayed)return;
   model.data=displayed;
   model.page=displayed.page;
   model.pageSize=displayed.pageSize??10;
  },
  cancel:reads.cancel,
 };
}

export function bindFileCenter(app,state){
 const root=app.querySelector('[data-file-center]');
 if(!root||state.demo||!customerCan(state,'fileCenter'))return;
 const token=workspaceToken(state);
 const shopify=state.view==='shopify';
 const current=()=>root.isConnected&&sameWorkspace(state,token)&&state.view===(shopify?'shopify':'fileCenter')&&customerCan(state,'fileCenter')&&(!shopify||customerCan(state,'shopify'));
 if(!current())return;
 const selectionScope=state.data?.workspaceAccess?.setupOptions;
 const productsEnabled=!shopify&&(!selectionScope||selectionScope.live.includes('fileCenter'));
 const views=productsEnabled?['products','archive']:['archive'];
 const model={fileCenterTab:views[0],page:0,pageSize:10,query:'',brand:'',sort:'stable',filter:'stocked',data:null,loading:false,busy:false};
 const snapshot=pageSnapshot(state,shopify?'shopify-archive':'fileCenter',['fileCenterTab','page','pageSize','query','brand','sort','filter','data']);
 snapshot.restore(model);
 model.filter=availabilityValue(model.filter);
 if(!views.includes(model.fileCenterTab))Object.assign(model,{fileCenterTab:views[0],page:0,pageSize:10,query:'',data:null});
 const read=fileCenterPageReads(model,current,token.company,shopify);
 const isArchive=()=>model.fileCenterTab==='archive';
 const canViewCodes=()=>current()&&!isArchive()&&customerCan(state,'inventory','viewMarketplaceStocks');
 const company=()=>workspaceExportCompany(state,token.company);
 root.innerHTML=html`
  <div class="file-center-header">
    <nav class="file-center-tabs" aria-label="Dosya Merkezi">
     ${productsEnabled?html`<button type="button" class="btn" data-file-center-view="products" aria-pressed="${!isArchive()}">Pazaryeri Ürünleri</button>`:''}
     <button type="button" class="btn" data-file-center-view="archive" aria-pressed="${isArchive()}">Hazırlanan Dosyalar</button>
     ${!shopify&&state.user?.role==='admin'?'<button type="button" class="btn transfer-trigger" data-file-transfer aria-haspopup="dialog">Aktarım Durumu'+transferBadge+'</button>':''}
    </nav>
    <div class="file-center-outputs" ${customerCan(state,'fileCenter','export')?'':'hidden'}>${documentOutputActions({excel:{attr:'data-file-center-export',disabled:true},pdf:{attr:'data-file-center-pdf',disabled:true},share:{attr:'data-file-center-share',disabled:true},print:{attr:'data-file-center-print',disabled:true}})}</div>
  </div>
  <div class="file-center-toolbar">
   <form data-file-center-search role="search" ${isArchive()?'inert':''}>
    <input type="search" name="query" aria-label="Ürün ara" placeholder="Ürün adı, stok kodu veya barkod" autocomplete="off" results="0" maxlength="120">
    <button type="submit" class="btn">Ara</button>
    <div class="file-center-filters">
     <select name="brand" aria-label="Marka filtresi"><option value="">Tüm markalar</option></select>
     <select name="sort" aria-label="Ürün sıralaması">
      ${['stable','sku','name_asc','name_desc'].map(value=>html`<option value="${value}">${t(inventorySortOptions[value])}</option>`).join('')}
     </select>
     <select name="availability" aria-label="Ürün görünümü">
      ${Object.entries(availabilityOptions).map(([value,label])=>html`<option value="${value}">${t(label)}</option>`).join('')}
     </select>
    </div>
   </form>
   <div class="file-center-actions">
    <button type="button" class="btn" data-file-center-remove disabled>Listeden sil</button>
    <span data-file-center-selection-count role="status"></span>
   </div>
  </div>
  <p class="file-center-feedback" data-file-center-message role="status"></p>
  <div data-file-center-result>${loadingState('Ürünler yükleniyor…',{compact:true})}</div>`;
 const transferButton=root.querySelector('[data-file-transfer]');
 const transfers=transferButton?mountFileCenterTransfer(transferButton,{company:token.company,current}):null;
 const table=root.querySelector('[data-file-center-result]');
 const search=root.querySelector('form');
 const {brand,sort,availability}=search.elements;
 const exportButton=root.querySelector('[data-file-center-export]');
 const shareButton=root.querySelector('[data-file-center-share]');
 const pdfButton=root.querySelector('[data-file-center-pdf]');
 const printButton=root.querySelector('[data-file-center-print]');
 const removeButton=root.querySelector('[data-file-center-remove]');
 const notice=root.querySelector('[data-file-center-message]');
 const recordStock=fileCenterRecorder(state,token,'stock');
 const selection=bindFileCenterSelection(root,current);
 const selectionState=()=>{
  const ready=!model.busy&&Boolean(model.data?.items.length);
  brand.disabled=sort.disabled=availability.disabled=model.busy;
  return {ready,onChange:count=>{
   removeButton.hidden=!customerCan(state,'fileCenter','delete');
   removeButton.disabled=!ready||!count||!customerCan(state,'fileCenter','delete');
   exportButton.disabled=shareButton.disabled=pdfButton.disabled=!ready||isArchive()||!customerCan(state,'fileCenter','export');
   printButton.disabled=pdfButton.disabled||!count;
  }};
 };
 const updateSelection=()=>selection.update(selectionState());
 selection.bind(selectionState);

 function applyTab(){
  for(const element of root.querySelectorAll('[data-file-center-view]')){
   element.setAttribute('aria-pressed',String(element.dataset.fileCenterView===model.fileCenterTab));
  }
  root.dataset.fileCenterTab=model.fileCenterTab;
  search.inert=isArchive();
  search.hidden=!productsEnabled;
  const productsOutput=exportButton.closest('.document-output-actions');
  productsOutput.toggleAttribute('data-file-output-inactive',isArchive());
  productsOutput.inert=isArchive();
 }
 function renderTable(){
  if(!isArchive()){
   const warehouse=model.data.parasut===true;
   const stocked=availability.querySelector('option[value="stocked"]');
   stocked.textContent=t(warehouse?'Ana Depo’da stoklu':availabilityOptions.stocked);
   brand.hidden=warehouse&&!model.data.brands?.length;
   const options=[{value:'',label:t('Tüm markalar')},...(model.data.brands??[])];
   if(model.brand&&!options.some(option=>option.value===model.brand)){
    options.push({value:model.brand,label:brand.selectedOptions[0]?.value===model.brand
     ?brand.selectedOptions[0].text:t('Seçili marka')});
   }
   if(options.length!==brand.options.length||options.some((option,index)=>
    option.value!==brand.options[index].value||t(option.label)!==brand.options[index].text)){
    brand.replaceChildren(...options.map(option=>new Option(t(option.label),option.value)));
   }
   brand.value=model.brand;
  }
  paintContent(table,isArchive()?fileCenterArchive(model.data,{canExport:customerCan(state,'fileCenter','export')}):fileCenterProducts(model.data,{allowIdentifiers:canViewCodes()}));
 }
 applyTab();
 search.elements.query.value=model.query;
 sort.value=model.sort;
 availability.value=model.filter;
 if(model.data)renderTable();
 updateSelection();

 async function refresh({quiet=false,scroll=false,afterRemoval=false,manual=false,initial=false}={}){
  if(!current()||(quiet&&model.loading))return false;
  if(model.busy&&!afterRemoval){
   if(manual)throw new Error(t('Devam eden dosya işleminin tamamlanmasını bekleyin.'));
   return false;
  }
  const archive=isArchive(),request=read.begin();
  if(!request)return false;
  if(!quiet){
   notice.textContent=t(archive?'Dosyalar yükleniyor…':'Ürünler yükleniyor…');
   table.setAttribute('aria-busy','true');
  }
  try{
   const data=await snapshot.readCurrent(first=>{
    const preview=first&&initial&&!shopify?takeNavigationRead(state,'fileCenter',request.path):null;
    return preview??api(request.path,'GET',undefined,{signal:request.signal});
   },request.active);
   if(!request.active()||snapshot.stale())return false;
   const unchanged=quiet&&model.data&&JSON.stringify(model.data)===JSON.stringify(data);
   read.show(data);
   if(!unchanged)renderTable();
   snapshot.save(model);
   markPageUpdated();
   if(!quiet)notice.textContent='';
   if(scroll)scrollTableStart(root,'.file-center-table');
   return true;
  }catch(error){
   if(!request.active())return false;
   if([401,403,404].includes(error.status)){
    resetForRead();
    snapshot.save(model);
   }else{
    read.restore();
    const size=table.querySelector('select[data-table-size]');
    if(size)size.value=String(model.pageSize);
   }
   notice.textContent=error.message;
   if(!model.data)paintContent(table,contentError(error.message));
   if(manual)throw error;
   return false;
  }finally{
   if(request.finish()){
    table.removeAttribute('aria-busy');
    updateSelection();
   }
  }
 }

 async function fileAction(action){
  model.busy=true;
  updateSelection();
  notice.textContent=t('Dosya hazırlanıyor…');
  try{
   const result=await action();
   if(current())notice.textContent=downloadStatus(result);
  }catch(error){if(current())notice.textContent=error.message;}
  finally{model.busy=false;if(current())updateSelection();}
 }

 async function removeRows(){
  if(!customerCan(state,'fileCenter','delete'))return;
  const selected=selection.selected(model.data.items);
  if(!selected.length)return;
  const archive=isArchive(),target=model.fileCenterTab;
  const message=archive
   ?text`${selected.length} dosya arşiv listesinden kaldırılacak.`
   :text`${selected.length} ürün Dosya Merkezi’nden kaldırılacak. Stok Yönetimi’ndeki ürünler korunacak.`;
  read.cancel();
  model.busy=true;
  updateSelection();
  let reload=false;
  try{
   const confirmed=await confirmAction(message,{
    heading:t('Listeden sil'),approveLabel:t('Listeden sil'),scope:company()?.name||'',
   });
   if(!confirmed||!current())return;
   const {removed}=await api('/file-center/'+target+'/selection?'+new URLSearchParams({company:token.company,...(shopify?{scope:'shopify'}:{})}),
    'DELETE',{items:selected.map(item=>item.key??item.id)},{confirmed:true});
   if(!current())return;
   selection.clear();
   notice.textContent=removed===0
    ?t('Seçili kayıtlar zaten listeden kaldırılmış.')
    :archive?text`${removed} dosya arşiv listesinden kaldırıldı.`:text`${removed} ürün listeden kaldırıldı.`;
   reload=true;
  }catch(error){
   if(!current())return;
   notice.textContent=error.message;
   reload=error.status===409;
   if(reload)selection.clear();
  }
  finally{
   if(reload){
    read.reset();
    await refresh({quiet:true,afterRemoval:true});
   }
   model.busy=false;
   if(current()){
    table.removeAttribute('aria-busy');
    updateSelection();
   }
  }
 }

 function resetForRead({paging=false}={}){
  selection.clear();
  if(!paging)read.reset();
  updateSelection();
 }
 function applyFilters({scroll=false,commitSearch=false}={}){
  if(!current()||model.busy||isArchive())return;
  model.query=readSearchFilters(search,model,{commitSearch}).query.trim();
  model.brand=brand.value;
  model.sort=sort.value;
  model.filter=availabilityValue(availability.value);
  model.page=0;
  resetForRead();
  void refresh({scroll});
 }
 table.addEventListener('change',event=>{
  if(!current()||!event.target.matches('select[data-table-size]'))return;
  if(model.busy){event.target.value=String(model.pageSize);return;}
  model.pageSize=Number(event.target.value);model.page=0;model.data=null;
  resetForRead({paging:true});void refresh({scroll:true});
 });
 brand.onchange=sort.onchange=availability.onchange=()=>applyFilters();
 search.addEventListener('submit',event=>{
  event.preventDefault();
  applyFilters({scroll:true,commitSearch:true});
 });
 root.addEventListener('click',async event=>{
  const button=event.target.closest('button');
  if(!button||!current()||model.busy||button.disabled)return;
  if(button.hasAttribute('data-file-center-codes')&&canViewCodes()){
   const item=model.data?.items.find(row=>row.key===button.dataset.fileCenterCodes);
   if(item)openProductIdentifiers({...item,title:item.name},{company:token.company,source:'fileCenter',current:canViewCodes});
   return;
  }
  if(button.hasAttribute('data-file-center-copy-order')&&!isArchive()&&model.data){
   const feedback=message=>{if(current()&&!isArchive())notice.textContent=t(message);};
   try{await copyTableText(button.dataset.fileCenterCopyOrder);feedback('Sipariş numarası kopyalandı.');}
   catch{feedback('Kopyalama yapılamadı. Tarayıcının pano iznini kontrol edin.');}
   return;
  }
  const view=button.dataset.fileCenterView;
  if(views.includes(view)&&view!==model.fileCenterTab){
   Object.assign(model,{fileCenterTab:view,page:0});
   resetForRead();
   applyTab();
   void refresh();
  }else if(button.hasAttribute('data-file-center-page')){
   if(!read.move(Number(button.dataset.fileCenterPage)))return;
   resetForRead({paging:true});
   void refresh({scroll:true});
  }else if(isArchive()&&!model.loading&&customerCan(state,'fileCenter','export')&&button.matches('[data-file-center-download],[data-archive-share],[data-archive-print]')){
   const id=Number(button.dataset.fileCenterDownload||button.dataset.archiveShare||button.dataset.archivePrint);
   const file=model.data?.items.find(item=>item.id===id);
   if(!file)return;
   const active=()=>current()&&isArchive();
   if(button.hasAttribute('data-file-center-download'))void fileAction(()=>downloadArchivedFile(file,token.company,active));
   else if(file.type==='pdf'){
    const createFile=()=>readArchivedFile(file,token.company);
    if(button.hasAttribute('data-archive-print'))openDocumentPrint({current:active,createFile});
    else openPreparedPdfShare({title:t('WhatsApp ile PDF paylaş'),description:file.name,current:active,createFile});
   }
  }else if(button===removeButton){
   void removeRows();
  }else if([pdfButton,shareButton,printButton].includes(button)&&!isArchive()&&model.data?.items.length){
   const selected=selection.selected(model.data.items);
   if(button===printButton&&!selected.length)return;
   const data=selected.length?{...model.data,items:selected}:model.data;
   const brand=company(),date=now(),active=()=>current()&&!isArchive();
   if(button===shareButton){shareFileCenterProducts(data,brand,active,recordStock);return;}
   const createFile=async()=>{
    const {createFileCenterPdf}=await import('./file-center-pdf.js');
    const file=await createFileCenterPdf(data,brand,date);
    if(active())recordStock?.(file);
    return file;
   };
   if(button===printButton)openDocumentPrint({current:active,createFile});
   else void fileAction(async()=>{
    const destination=await prepareReportSave(fileCenterPdfFilename(brand,date));
    if(destination==='cancelled'||!active())return destination||'stale';
    const file=await createFile();
    return saveReportFile(file.blob,file.filename,active,globalThis,destination,{browserDownload:true});
   });
  }else if(button===exportButton&&model.data?.items.length){
   const selected=selection.selected(model.data.items);
   const data=selected.length?{...model.data,items:selected}:model.data;
   void fileAction(async()=>{
    const brand=company(),createdAt=new Date();
    const filename=fileCenterStockFilename(data,brand,createdAt);
    const destination=await prepareReportSave(filename);
    if(destination==='cancelled'||!current())return destination||'stale';
    const {createFileCenterStockFile}=await import('./file-center-stock-export.js');
    const file=await createFileCenterStockFile(data,brand,createdAt);
    if(!current())return 'stale';
    recordStock?.(file);
    return saveReportFile(file.blob,file.filename,current,globalThis,destination,{browserDownload:true});
   });
  }
 });
 root.pageRefresh=()=>refresh({manual:true});
 root.fileCenterRefresh=()=>refresh({quiet:true});
 watchStockTable(root,token.company,{
  pending:()=>current()&&!isArchive()&&snapshot.stale(),ready:()=>!model.loading&&!model.busy,
  refresh:root.fileCenterRefresh,dispose:()=>{scope.abort();read.cancel();transfers?.dispose();}
 });
 const scope=new AbortController();
 window.addEventListener(archiveUpdateEvent,event=>{
  if(current()&&isArchive()&&event.detail.user===token.user&&event.detail.company===token.company){
   void refresh({quiet:true});
  }
 },{signal:scope.signal});
 void refresh({initial:true});
}

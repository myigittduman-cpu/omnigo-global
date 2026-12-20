import {adminWorkspaceMenuAvailable} from './admin-hidden-menus.js';
import {api} from './api.js';
import {customerPageVisible} from './customer-access.js';
import {inventoryCapabilities,inventoryProductWorkflow} from './inventory-capabilities.js';
import {openInventoryHistory} from './inventory-history.js';
import {openInventoryImportDashboard} from './inventory-import-dashboard.js';
import {defaultInventoryFilter} from './inventory-list-defaults.js';
import {openManualProduct} from './inventory-manual.js';
import {inventoryModel} from './inventory-model.js';
import {openListingSale} from './listing-sale.js';
import {openMarketplaceStatus} from './marketplace-status.js';
import {openProductWorkspace} from './product-workspace.js';
import {openStockCategory} from './stock-category-editor.js';
import {openStockCategoryPicker} from './stock-category-picker.js';
import {openStockChannelTemplates} from './stock-channel-templates.js';
import {openStockListingProductPicker} from './stock-listing-product-picker.js';
import {openSupplierXmlPreview} from './stock-supplier-xml.js';
import {hasWorkspace,sameWorkspace,workspaceToken} from './workspace-context.js';
import {invalidateStockPages} from './workspace-page-cache.js';

function stockAccess(state){
 const company=Number(state.company),admin=state.user?.role==='admin';
 if(!hasWorkspace(state)||!Number.isSafeInteger(company)||company<1)return null;
 if(state.data.company?.id!=null&&Number(state.data.company.id)!==company)return null;
 if(admin){
  if(!adminWorkspaceMenuAvailable(state,'stockCards'))return null;
 }else if(state.user.role!=='client'||!customerPageVisible(state,'inventory')||
  state.user.companyId!=null&&Number(state.user.companyId)!==company)return null;
 const layout=state.data.inventoryLayout,settings=layout?.settings;
 const detailed=inventoryProductWorkflow({admin,layout});
 const grants=inventoryCapabilities(state,layout?.capabilities);
 const canAdd=admin&&Boolean(settings)&&(detailed||inventoryModel(settings.mode,settings).store);
 return {
  cards:admin,card:canAdd,product:canAdd&&detailed,legacy:canAdd&&!detailed,xml:admin,
  status:admin&&grants.viewMarketplaceStocks,listing:detailed,sale:detailed,templates:admin,
  categories:admin,'category-add':admin,'category-products':admin,'category-edit':admin,
  settings:admin,history:grants.viewMovements,reports:admin
 };
}

const actions=[
 {id:'cards',label:'Ürün Kartları',icon:'inventory',group:'products'},
 {id:'card',label:'Stok Kartı Ekle',icon:'plus',group:'products'},
 {id:'product',label:'Yeni Ürün Aç',icon:'tasks',group:'products'},
 {id:'legacy',label:'Ayrıntılı Stok Kartı Ekle',icon:'tasks',group:'products'},
 {id:'xml',label:'Tedarikçi XML önizlemesi',icon:'reports',group:'products'},
 {id:'status',label:'Pazaryeri Durumları',icon:'overview',group:'markets'},
 {id:'listing',label:'Yeni Pazaryeri İlanı',icon:'store',group:'markets'},
 {id:'sale',label:'Pazaryerinde Ürün Aç/Kapat',icon:'channels',group:'markets'},
 {id:'templates',label:'Kanal şablonları',icon:'tasks',group:'markets'},
 {id:'categories',label:'Kategoriler',icon:'overview',group:'categories'},
 {id:'category-add',label:'Kategori oluştur',icon:'plus',group:'categories'},
 {id:'category-products',label:'Kategoriye göre ürünler',icon:'search',group:'categories'},
 {id:'category-edit',label:'Kategori düzenle',icon:'more',group:'categories'},
 {id:'settings',label:'Stok Ayarları',icon:'store',group:'stock'},
 {id:'history',label:'Stok hareketleri',icon:'analytics',group:'stock'},
 {id:'reports',label:'Aktarım raporları',icon:'reports',group:'stock'}
];
export function homeStockActions(state){
 const access=stockAccess(state);
 return actions.filter(({id})=>access?.[id]);
}

const requests=new WeakMap();
// Only the most recent request in the active store may launch a dialog.
async function loadForHome(state,current,read,open){
 const request=new AbortController();
 requests.set(state,request);
 const active=()=>!request.signal.aborted&&current();
 try{
  const data=await read(request.signal);
  if(!active()||globalThis.document?.querySelector('dialog[open]'))return false;
  return Boolean(await open(data,active));
 }catch(error){
  if(!active())return false;
  throw error;
 }finally{
  if(requests.get(state)===request)requests.delete(state);
 }
}

function launchCategory(id,{company,current,endpoint},data,refresh,navigateSection,selectedId){
 const items=data.items??[];
 const edit=category=>openStockCategory(category,items,{
  endpoint,current,desktop:company===1,channels:data.channels??[],onSaved:refresh
 });
 if(id==='category-add'){edit({});return true;}
 const title=actions.find(action=>action.id===id).label;
 const choose=selectedId=>openStockCategoryPicker({
  title,items,selectedId,current,
  onSelect(category,dialog){
   if(id==='category-products'){
    dialog.close();
    return navigateSection('cards',category);
   }else if(id==='category-edit')edit(category);
   else openStockChannelTemplates(category,{current,endpoint});
  },
  onResume:category=>choose(category.id)
 });
 return choose(selectedId);
}

// Open the existing dialogs directly, without pushing a stock menu into the back stack.
export async function openHomeStockAction(id,state,isHome=()=>true,navigateSection,selectedCategoryId){
 const token=workspaceToken(state),view=state.view,role=state.user?.role;
 const company=Number(token.company);
 const current=()=>sameWorkspace(state,token)&&state.view===view&&state.user?.role===role&&isHome()&&stockAccess(state)?.[id]===true;
 if(!current())return false;
 requests.get(state)?.abort();
 const endpoint=path=>'/inventory'+path+(path.includes('?')?'&':'?')+new URLSearchParams({company});
 const refresh=()=>{if(current())invalidateStockPages(company);};
 const context={company,endpoint,current};
 const product=(item,options)=>openProductWorkspace(item,{company,current,stockCard:true,onClose:changed=>{if(changed)refresh();},...options});
 const params=new URLSearchParams({page:0,pageSize:10,filter:defaultInventoryFilter});
 const read=signal=>api(endpoint('?'+params),'GET',undefined,{signal});
 switch(id){
  case 'cards':
  case 'categories':
  case 'settings':return typeof navigateSection==='function'&&await navigateSection(id);
  case 'category-products':
  case 'category-edit':
  case 'templates':
  case 'category-add':{
   if(id==='category-products'&&typeof navigateSection!=='function')return false;
   const categories=signal=>api(endpoint('/categories'),'GET',undefined,{signal});
   return loadForHome(state,current,categories,data=>launchCategory(id,context,data,refresh,navigateSection,selectedCategoryId));
  }
  case 'xml':openSupplierXmlPreview(context);break;
  case 'status':{
   const create=(item,listingPrefill,done)=>{
    if(!current()||!stockAccess(state).listing){done(false);return;}
    product({...item,title:item.name},{initialTab:'configuration',listingPrefill,onClose:changed=>{
     done(changed);
     if(changed)refresh();
    }});
   };
   openMarketplaceStatus({...context,onCreate:stockAccess(state).listing?create:null});
   break;
  }
  case 'card':
  case 'product':
  case 'legacy':{
   const launch=({settings=state.data.inventoryLayout.settings,providers})=>{
    openManualProduct({...context,quickCard:id==='card',newProductWorkflow:id==='product',refresh,
     marketplaceStockOnly:settings.marketplaceStockReadOnly===true,providers,online:settings.mode!=='store',horoz:settings.mode==='horoz',
     onOpen:(item,{newProduct})=>{if(current())product(item,{newProduct,initialTab:newProduct?'configuration':'information'});}
    });
    return true;
   };
   if(id==='legacy')return loadForHome(state,current,read,launch);
   return launch(state.data.inventoryLayout);
  }
  case 'listing':
   openStockListingProductPicker({...context,onSelect:(item,restore)=>{
    if(current())product(item,{initialTab:'configuration',onReturn:()=>{if(current())restore();}});
   }});
   break;
  case 'sale':openListingSale({...context,refresh});break;
  case 'history':openInventoryHistory(context);break;
  case 'reports':return loadForHome(state,current,read,(data,active)=>
   openInventoryImportDashboard({state,token,current:active,getData:()=>data,read}));
  default:return false;
 }
 return true;
}

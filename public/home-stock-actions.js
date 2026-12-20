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
import {openStockListingProductPicker} from './stock-listing-product-picker.js';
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
 return {
  status:admin&&grants.viewMarketplaceStocks,
  card:admin&&Boolean(settings)&&(detailed||inventoryModel(settings.mode,settings).store),
  listing:detailed,sale:detailed,reports:admin,history:grants.viewMovements
 };
}

const actions=[
 {id:'status',label:'Pazaryeri Durumları',icon:'overview'},
 {id:'card',label:'Stok Kartı Ekle',icon:'plus'},
 {id:'listing',label:'Yeni Pazaryeri İlanı',icon:'store'},
 {id:'sale',label:'Ürün Aç/Kapat',icon:'channels'},
 {id:'reports',label:'Aktarım Raporları',icon:'reports'},
 {id:'history',label:'Stok Hareketleri',icon:'analytics'}
];
export function homeStockActions(state){
 const access=stockAccess(state);
 return actions.filter(({id})=>access?.[id]);
}

const requests=new WeakMap();
// Open the existing dialogs directly, without pushing a stock menu into the back stack.
export async function openHomeStockAction(id,state,isHome=()=>true){
 const token=workspaceToken(state),view=state.view,role=state.user?.role;
 const company=Number(token.company);
 const current=()=>sameWorkspace(state,token)&&state.view===view&&state.user?.role===role&&isHome()&&stockAccess(state)?.[id]===true;
 if(!current())return false;
 requests.get(state)?.abort();
 const endpoint=path=>'/inventory'+path+(path.includes('?')?'&':'?')+new URLSearchParams({company});
 const refresh=()=>{if(current())invalidateStockPages(company);};
 const context={company,endpoint,current};
 const product=(item,options)=>openProductWorkspace(item,{company,current,stockCard:true,onClose:changed=>{if(changed)refresh();},...options});
 switch(id){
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
   openManualProduct({...context,quickCard:true,refresh,
    marketplaceStockOnly:state.data.inventoryLayout.settings.marketplaceStockReadOnly===true,
    onOpen:item=>{if(current())product(item,{initialTab:'information'});}
   });
   break;
  case 'listing':
   openStockListingProductPicker({...context,onSelect:(item,restore)=>{
    if(current())product(item,{initialTab:'configuration',onReturn:()=>{if(current())restore();}});
   }});
   break;
  case 'sale':openListingSale({...context,refresh});break;
  case 'history':openInventoryHistory(context);break;
  case 'reports':{
   const request=new AbortController();
   requests.set(state,request);
   const params=new URLSearchParams({page:0,pageSize:10,filter:defaultInventoryFilter});
   const read=signal=>api(endpoint('?'+params),'GET',undefined,{signal});
   try{
    const data=await read(request.signal);
    if(request.signal.aborted||!current()||globalThis.document?.querySelector('dialog[open]'))return false;
    return Boolean(await openInventoryImportDashboard({state,token,current:()=>!request.signal.aborted&&current(),getData:()=>data,read}));
   }catch(error){
    if(request.signal.aborted||!current())return false;
    throw error;
   }finally{
    if(requests.get(state)===request)requests.delete(state);
   }
  }
  default:return false;
 }
 return true;
}

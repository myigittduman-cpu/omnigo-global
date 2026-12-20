import {canUseMarketplaceStockPilot,marketplaceStockPage} from './marketplace-stock-pilot.js';
/** Administrative links from notifications retain access to enabled modules. */
import {customerPageVisible,workspacePageRetired} from './customer-access.js';

export function adminWorkspaceMenuAvailable(state,page){
 if(page==='orders'&&state.user?.role==='admin'&&Number(state.company)>0)return true;
 const access=state.data?.workspaceAccess;
 const policyPage=page==='stockCards'?'inventory':page;
 const visibility=access?.pages?.[policyPage];
 return (visibility==null||visibility==='shown')&&access?.grants?.[policyPage]?.view!==false
  &&!(state.demo&&page==='fileCenter')&&customerPageVisible(state,page);
}

export function adminCanOpenHiddenPage(state,page){
 if(workspacePageRetired(page))return false;
 if(page==='shopify')return state.user?.role==='admin'&&adminWorkspaceMenuAvailable(state,page);
 if(page===marketplaceStockPage)return canUseMarketplaceStockPilot(state);
 return state.user?.role==='admin'&&(!['shipments','deliveries'].includes(page)||state.data?.modules?.[page]!==false);
}

import {canUseMarketplaceStockPilot,marketplaceStockPage} from './marketplace-stock-pilot.js';
/** Administrative links from notifications retain access to enabled modules. */
import {workspacePageRetired} from './customer-access.js';

export function adminCanOpenHiddenPage(state,page){
 if(workspacePageRetired(page))return false;
 if(page===marketplaceStockPage)return canUseMarketplaceStockPilot(state);
 return state.user?.role==='admin'&&(!['shipments','deliveries'].includes(page)||state.data?.modules?.[page]!==false);
}

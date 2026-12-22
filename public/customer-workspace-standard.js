import {fixedAdminWorkspaceGroups} from './workspace-focus-model.js';

export const usesCustomerWorkspaceStandard=state=>state.user?.role==='client'&&state.data?.workspaceAccess?.interfacePreset==='customer-standard';

export function usesStoreOverview(state){
 const company=Number(state.company);
 return !state.demo&&state.user?.role==='client'&&state.data?.workspaceAccess?.storeOverview===true&&
  company>0&&company===Number(state.user.companyId)&&company===Number(state.data.company?.id);
}

/** Presentation only; existing customer grants decide which entries are actually visible. */
export const customerWorkspaceGroups=Object.freeze(fixedAdminWorkspaceGroups.map(group=>Object.freeze({
 ...group,pages:Object.freeze(group.pages.map(page=>page==='stockCards'?'inventory':page))
})));

export function usesVizyonaInventory(state){
 const company=Number(state.company);
 return !state.demo&&state.user?.role==='client'&&state.data?.workspaceAccess?.vizyonaClient===true&&
  company>0&&company===Number(state.user.companyId)&&company===Number(state.data.company?.id);
}

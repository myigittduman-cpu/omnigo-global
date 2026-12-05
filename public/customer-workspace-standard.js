import {fixedAdminWorkspaceGroups} from './workspace-focus-model.js';

export const usesCustomerWorkspaceStandard=state=>state.user?.role==='client'&&state.data?.workspaceAccess?.interfacePreset==='customer-standard';

/** Presentation only; existing customer grants decide which entries are actually visible. */
export const customerWorkspaceGroups=Object.freeze(fixedAdminWorkspaceGroups.map(group=>Object.freeze({
 ...group,pages:Object.freeze(group.pages.map(page=>page==='stockCards'?'inventory':page))
})));

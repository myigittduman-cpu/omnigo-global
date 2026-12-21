import {customerOverviewKeys} from './customer-overview-menu.js';
import {financeReportKeys} from './finance-report-pages.js';
import {customPageGroup} from './custom-page-navigation.js';

/** Presentation groups only. The existing role and customer policy chooses the pages. */
const overviewPages=[...customerOverviewKeys,'tasks'];
const storePages=['fileCenter','storefront'];
const orderPages=['orders','inbox'];
const logisticsPages=['stockCards','deliveries','shipments','cityProducts'];
const financePages=['analytics','payments'];

const withPages=(group,pages)=>Object.freeze({...group,pages:Object.freeze(pages)});
export const workspaceFocusGroups=Object.freeze([
 withPages({id:'management',label:'Yönetim',icon:'overview'},['overview',...overviewPages,...storePages,'shopify']),
 withPages({id:'operations',label:'Operasyon',icon:'inventory'},[...orderPages,'returns','inventory',...logisticsPages]),
 withPages({id:'finance',label:'Finans ve analiz',icon:'analytics'},[...financeReportKeys,...financePages,'channels','reports']),
 withPages({id:'system',label:'Destek ve sistem',icon:'connections'},['support','connections'])
]);

export const adminWorkspaceFocusGroups=Object.freeze(workspaceFocusGroups.map(group=>{
 if(group.id==='management')return withPages(group,['overview',...storePages,...overviewPages]);
 if(group.id==='operations')return withPages(group,group.pages.filter(page=>page!=='inventory'));
 return group;
}));

// Fixed menus move order links to management and opt in to individual reports.
export const fixedAdminWorkspaceGroups=Object.freeze(adminWorkspaceFocusGroups.map(group=>{
 if(group.id==='management')return withPages(group,['overview','fileCenter',...orderPages,'shopify']);
 if(group.id==='operations')return withPages(group,['returns',...logisticsPages]);
 if(group.id==='finance')return withPages(group,['financeProfitability',...financePages]);
 return group;
}));
export const fixedAdminWorkspacePages=Object.freeze(fixedAdminWorkspaceGroups.flatMap(group=>group.pages));

export function workspaceFocusCategory(page){
 if(customPageGroup(page))return customPageGroup(page);
 if(page==='marketplaceStocks')return 'operations';
 return workspaceFocusGroups.find(group=>group.pages.includes(page))?.id||'management';
}

export function workspaceFocusModel(pages,{view,selectedCategory}={}){
 const available=new Set(pages.map(workspaceFocusCategory));
 const groups=workspaceFocusGroups.filter(group=>available.has(group.id));
 const activeCategory=workspaceFocusCategory(view);
 const selected=groups.find(group=>group.id===selectedCategory)?.id||groups.find(group=>group.id===activeCategory)?.id||groups[0]?.id||'';
 return {groups,selected};
}

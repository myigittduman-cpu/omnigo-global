import {t as i18nT,text as i18nText,html as i18nHtml} from './i18n.js';
import {customerPageVisible} from './customer-access.js';
import {consolidateSalesNavigation} from './sales-navigation.js';
import {customPageLabels} from './custom-page-navigation.js';
import {customerOverviewTarget} from './customer-overview-layout.js';
import {workspaceExportCompany} from './workspace-export-company.js';
export const customerModuleEnabled=(state,page)=>customerPageVisible(state,page);
export function workspaceMenuHidden(state,page){
 if(page==='shopify')return !customerPageVisible(state,page);
 if(page==='cityProducts'){
  const company=Number(state.company);
  return !Number.isSafeInteger(company)||company<=0||Number(state.data?.company?.id)!==company||
   (state.user?.role==='client'&&state.user.companyId!=null&&Number(state.user.companyId)!==company)||
   state.data.workspaceAccess?.cityProductsAvailable!==true||!customerPageVisible(state,page);
 }
 if(page!=='deliveries')return false;
 const company=workspaceExportCompany(state,state.company);
 return String(company?.name??'').trim().replace(/\s+/g,' ').toLocaleLowerCase('tr-TR').replaceAll('ı','i')==='fiesta ankastre';
}
export function stockCardViewForRole(state,view){
 if(!['inventory','stockCards','marketplaceStocks'].includes(view))return view;
 return state.user?.role==='admin'?'stockCards':'inventory';
}
export const customerPageNames=(names,state)=>Object.fromEntries(Object.entries(consolidateSalesNavigation(Object.fromEntries(Object.entries({...names,...customPageLabels(state)}).filter(([page])=>page!=='customPages'&&!workspaceMenuHidden(state,page)&&page===stockCardViewForRole(state,page)&&customerModuleEnabled(state,page)&&!customerOverviewTarget(state,page))),state)).map(([page,label])=>[page,i18nT(page==='inventory'||page==='stockCards'?'Stok Kartları':label)]));
export function customerModuleChoices(){
 return i18nHtml('<fieldset class="customer-module-choices full-width"><legend>Bu müşteride hangi bölümler bulunsun?</legend><label><input type="checkbox" name="shipmentsEnabled"><span>Sevkiyatlar</span></label><label><input type="checkbox" name="deliveriesEnabled"><span>Teslimatlar</span></label><small>Kurulumdan sonra menüyü gizlemek çalışan veri aktarımını durdurmaz. Tablolar boş başlar; bağlantılar bu müşterinin kendi API bilgileriyle kurulur.</small></fieldset>');
}
